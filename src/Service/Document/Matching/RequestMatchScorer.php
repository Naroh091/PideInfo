<?php

declare(strict_types=1);

namespace App\Service\Document\Matching;

use App\Entity\AccessRequest;
use App\Enum\DocumentType;

/**
 * Deterministic, auditable content score between an analysed document and
 * one of the user's requests (match levels 3–4). No embeddings, no extra LLM
 * calls: it reads the analysis already produced by the document agent.
 *
 * Signals and weights (sum clamped to 1.0):
 *
 *   organism    W_ORGANISM_FULL 0.30 — distinctive tokens of publicBodyName
 *                                     contained in the request's body name
 *               W_ORGANISM_PARTIAL 0.15 — at least half of them shared
 *   topic       W_TOPIC 0.35 × overlap — overlap = shared content
 *               tokens / smaller token set (title+description+summary+keyPoints
 *               vs. request title+description), ≥ TOPIC_MIN_SHARED tokens
 *   date        W_DATE 0.10 — documentDate on/after sentAt
 *   phase       W_PHASE 0.10 — complaint-phase document and request with a
 *               complaint registered
 *   identifiers W_KEYWORDS 0.20 — legacy keyword (contract id, NIF, route
 *               code) found in the request's title/description
 *   partial ref W_PARTIAL_REF 0.05 each (same year / same garante as the
 *               request's references) — only as reinforcement: counted only
 *               when organism+topic ≥ PARTIAL_REF_MIN_BASE
 *   agent       W_AGENT 0.10 — the agent proposed this request but it was not
 *               accepted as a direct link (demoted matchedRequestId)
 *
 * Hard incompatibilities (score 0, never linked):
 *   - draft request (pending, never sent) for any document but Request/Receipt
 *   - complaint-phase document (other than COMPLAINT_OPENING_TYPES: the
 *     complaint, its receipt or its processing start) for a request without a complaint
 *   - document dated more than DATE_TOLERANCE_DAYS before the request was sent
 *     (except Request/Receipt)
 *
 * Decision thresholds live in AccessRequestMatcher (HIGH / LOW / MARGIN).
 */
final class RequestMatchScorer
{
    public const W_ORGANISM_FULL = 0.30;
    public const W_ORGANISM_PARTIAL = 0.15;
    public const W_TOPIC = 0.35;
    public const W_DATE = 0.10;
    public const W_PHASE = 0.10;
    public const W_KEYWORDS = 0.20;
    public const W_PARTIAL_REF = 0.05;
    public const W_AGENT = 0.10;

    /**
     * Documents that open the complaint: they may arrive before the
     * AccessRequestComplaint row exists (complaint filed outside the app), so
     * they do not require one. Every other complaint-phase document does.
     */
    public const COMPLAINT_OPENING_TYPES = [DocumentType::Complaint, DocumentType::ComplaintReceipt, DocumentType::ComplaintProcessingStart];

    public const TOPIC_MIN_SHARED = 2;
    public const PARTIAL_REF_MIN_BASE = 0.15;
    public const DATE_TOLERANCE_DAYS = 1;

    private const STOPWORDS = [
        'para', 'sobre', 'desde', 'hasta', 'entre', 'como', 'este', 'esta', 'estos', 'estas', 'dicho', 'dicha',
        'todos', 'todas', 'cada', 'cual', 'cuales', 'donde', 'cuando', 'mediante', 'respecto', 'segun', 'tambien',
        'otro', 'otra', 'otros', 'otras', 'mismo', 'misma', 'sido', 'tiene', 'tienen', 'haber', 'sera', 'parte',
        'solicitud', 'solicitudes', 'solicita', 'solicitante', 'informacion', 'acceso', 'publica', 'publico',
        'publicas', 'publicos', 'transparencia', 'documento', 'documentos', 'documentacion', 'copia', 'copias',
        'relativa', 'relativo', 'relativas', 'relativos', 'resolucion', 'reclamacion', 'expediente', 'presente',
        'articulo', 'ley', 'anos', 'fecha', 'datos', 'relacion', 'respuesta', 'interesado', 'derecho',
        'administracion', 'buen', 'gobierno', 'consejo', 'garantia',
    ];

    /** Generic organism words: "Ayuntamiento de X" vs "Ayuntamiento de Y" must not match on "ayuntamiento". */
    private const ORGANISM_STOPWORDS = [
        'ayuntamiento', 'concello', 'ajuntament', 'consejeria', 'conselleria', 'ministerio', 'diputacion',
        'gobierno', 'junta', 'general', 'generalitat', 'direccion', 'secretaria', 'departamento', 'servicio',
        'servicios', 'oficina', 'consejo', 'comunidad', 'autonoma', 'region', 'provincial', 'nacional', 'estado',
        'instituto', 'agencia', 'organismo', 'universidad', 'cabildo', 'insular', 'municipal', 'publica', 'publico',
    ];

    public function __construct(private readonly ReferenceNormalizer $normalizer = new ReferenceNormalizer())
    {
    }

    /**
     * @param array<string, mixed>     $analysis normalized analysis (documentType as DocumentType)
     * @param list<NormalizedReference> $docRefs references read from the document
     * @param list<string>              $keywords legacy identifiers (AccessRequestMatcher::extractKeywords)
     */
    public function score(
        array $analysis,
        AccessRequest $request,
        array $docRefs = [],
        array $keywords = [],
        bool $proposedByAgent = false,
    ): MatchCandidate {
        $incompatible = $this->incompatibility($analysis, $request);
        if ($incompatible !== null) {
            return new MatchCandidate($request, 0.0, [$incompatible], compatible: false);
        }

        $score = 0.0;
        $reasons = [];

        // Organism
        $docOrg = $this->tokens((string) ($analysis['publicBodyName'] ?? ''), self::ORGANISM_STOPWORDS);
        $reqOrg = $this->tokens($request->getPublicBody()?->getName() ?? '', self::ORGANISM_STOPWORDS);
        if ($docOrg !== [] && $reqOrg !== []) {
            $shared = \count(array_intersect($docOrg, $reqOrg));
            $ratio = $shared / min(\count($docOrg), \count($reqOrg));
            if ($ratio >= 0.999) {
                $score += self::W_ORGANISM_FULL;
                $reasons[] = sprintf('coincide organismo «%s»', $request->getPublicBody()->getName());
            } elseif ($ratio >= 0.5) {
                $score += self::W_ORGANISM_PARTIAL;
                $reasons[] = sprintf('organismo parecido «%s»', $request->getPublicBody()->getName());
            }
        }
        $organismScore = $score;

        // Topic
        $docTopic = $this->tokens(implode(' ', array_filter([
            $analysis['requestTitle'] ?? null,
            $analysis['requestDescription'] ?? null,
            $analysis['summary'] ?? null,
            \is_array($analysis['keyPoints'] ?? null) ? implode(' ', array_filter($analysis['keyPoints'], 'is_string')) : null,
        ], 'is_string')));
        $reqTopic = $this->tokens($request->getTitle() . ' ' . $request->getDescription());
        $topicScore = 0.0;
        if ($docTopic !== [] && $reqTopic !== []) {
            $sharedTokens = array_values(array_intersect($docTopic, $reqTopic));
            if (\count($sharedTokens) >= self::TOPIC_MIN_SHARED) {
                $overlap = \count($sharedTokens) / min(\count($docTopic), \count($reqTopic));
                $topicScore = self::W_TOPIC * min(1.0, $overlap);
                $score += $topicScore;
                $reasons[] = sprintf('tema: %s', implode(', ', \array_slice($sharedTokens, 0, 4)));
            }
        }

        // Date
        $docDate = $this->date($analysis['documentDate'] ?? null);
        if ($docDate !== null && $request->getSentAt() !== null && $docDate >= $request->getSentAt()->setTime(0, 0)) {
            $score += self::W_DATE;
            $reasons[] = sprintf('fecha %s posterior al envío (%s)', $docDate->format('d/m/Y'), $request->getSentAt()->format('d/m/Y'));
        }

        // Phase
        $type = $this->type($analysis);
        if ($type?->isComplaintRelated() && $request->getComplaint() !== null) {
            $score += self::W_PHASE;
            $reasons[] = 'fase de reclamación compatible';
        }

        // Legacy identifiers (contract ids, NIF…)
        $haystack = mb_strtolower($request->getTitle() . ' ' . $request->getDescription());
        foreach ($keywords as $keyword) {
            if ($keyword !== '' && str_contains($haystack, mb_strtolower($keyword))) {
                $score += self::W_KEYWORDS;
                $reasons[] = sprintf('identificador %s en la solicitud', $keyword);
                break;
            }
        }

        // Partial references: reinforcement only
        if ($organismScore + $topicScore >= self::PARTIAL_REF_MIN_BASE && $docRefs !== []) {
            [$yearHit, $garanteHit] = $this->partialReferenceHits($docRefs, $request);
            if ($yearHit !== null) {
                $score += self::W_PARTIAL_REF;
                $reasons[] = sprintf('mismo año de referencia (%d)', $yearHit);
            }
            if ($garanteHit !== null) {
                $score += self::W_PARTIAL_REF;
                $reasons[] = sprintf('mismo garante (%s)', $garanteHit);
            }
        }

        if ($proposedByAgent) {
            $score += self::W_AGENT;
            $reasons[] = 'propuesta del agente';
        }

        return new MatchCandidate($request, min(1.0, $score), $reasons);
    }

    /**
     * Null when the document may belong to the request; otherwise the reason
     * (Spanish) why it never can.
     *
     * @param array<string, mixed> $analysis
     */
    public function incompatibility(array $analysis, AccessRequest $request): ?string
    {
        $type = $this->type($analysis);
        $isRequestDoc = \in_array($type, [DocumentType::Request, DocumentType::Receipt], true);

        if (!$isRequestDoc && $request->getStatus() === AccessRequest::STATUS_PENDING && $request->getSentAt() === null) {
            return 'la solicitud es un borrador sin enviar';
        }

        if ($type?->isComplaintRelated()
            && !\in_array($type, self::COMPLAINT_OPENING_TYPES, true)
            && $request->getComplaint() === null) {
            return 'documento de reclamación y la solicitud no tiene reclamación';
        }

        $docDate = $this->date($analysis['documentDate'] ?? null);
        if (!$isRequestDoc && $docDate !== null && $request->getSentAt() !== null
            && $docDate < $request->getSentAt()->setTime(0, 0)->modify(sprintf('-%d days', self::DATE_TOLERANCE_DAYS))) {
            return sprintf('documento (%s) anterior al envío de la solicitud (%s)', $docDate->format('d/m/Y'), $request->getSentAt()->format('d/m/Y'));
        }

        return null;
    }

    /**
     * @param list<NormalizedReference> $docRefs
     * @return array{0: ?int, 1: ?string}
     */
    private function partialReferenceHits(array $docRefs, AccessRequest $request): array
    {
        $requestRefs = $this->normalizer->normalizeAll(array_merge(
            [$request->getExternalId()],
            $request->getAlternativeReferences(),
            $request->getComplaint() ? array_merge([$request->getComplaint()->getExternalId()], $request->getComplaint()->getExternalIds()) : [],
        ));
        $garante = ReferenceNormalizer::canonicalOrganism(
            $request->getApplicableLaw()?->getComplaintOrganism()?->getShortName(),
        );

        $yearHit = null;
        $garanteHit = null;
        foreach ($docRefs as $ref) {
            if (!$ref->isNumbered()) {
                continue;
            }
            foreach ($requestRefs as $own) {
                if ($own->isNumbered() && $own->year === $ref->year) {
                    $yearHit = $ref->year;
                }
            }
            if ($ref->organism !== null && $garante !== null && $ref->organism === $garante) {
                $garanteHit = $garante;
            }
        }

        return [$yearHit, $garanteHit];
    }

    /**
     * @param list<string> $extraStopwords
     * @return list<string> distinct lowercase tokens without accents, ≥ 4 chars
     */
    public function tokens(string $text, array $extraStopwords = []): array
    {
        $text = mb_strtolower(strtr($text, [
            'á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u', 'ñ' => 'n',
            'Á' => 'a', 'É' => 'e', 'Í' => 'i', 'Ó' => 'o', 'Ú' => 'u', 'Ü' => 'u', 'Ñ' => 'n',
        ]));
        $words = preg_split('/[^\p{L}\p{N}]+/u', $text) ?: [];
        $stop = array_flip(array_merge(self::STOPWORDS, $extraStopwords));
        $out = [];
        foreach ($words as $word) {
            if (mb_strlen($word) < 4 || ctype_digit($word) || isset($stop[$word])) {
                continue;
            }
            // Light plural folding: "contratos" ≈ "contrato".
            if (mb_strlen($word) > 5 && str_ends_with($word, 's')) {
                $word = mb_substr($word, 0, -1);
            }
            $out[$word] = true;
        }

        return array_keys($out);
    }

    /** @param array<string, mixed> $analysis */
    private function type(array $analysis): ?DocumentType
    {
        $type = $analysis['documentType'] ?? null;
        if ($type instanceof DocumentType) {
            return $type;
        }

        return \is_string($type) ? DocumentType::tryFrom($type) : null;
    }

    private function date(mixed $value): ?\DateTimeImmutable
    {
        if (!\is_string($value) || $value === '') {
            return null;
        }
        try {
            return (new \DateTimeImmutable($value))->setTime(0, 0);
        } catch (\Exception) {
            return null;
        }
    }
}
