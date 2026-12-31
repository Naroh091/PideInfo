<?php

declare(strict_types=1);

namespace App\Service\Document;

use App\Entity\AccessRequest;
use App\Entity\Document;
use App\Entity\PublicBody;
use App\Entity\User;
use App\Repository\AccessRequestRepository;
use App\Repository\ApplicableLawRepository;
use App\Repository\AutonomousCommunityRepository;
use App\Repository\PublicBodyRepository;
use App\Enum\DocumentType;
use App\Service\AccessRequest\AccessRequestManager;
use App\Service\Document\Matching\MatchCandidate;
use App\Service\Document\Matching\MatchDecision;
use App\Service\Document\Matching\NormalizedReference;
use App\Service\Document\Matching\ReferenceExtractor;
use App\Service\Document\Matching\ReferenceNormalizer;
use App\Service\Document\Matching\ReferenceResolver;
use App\Service\Document\Matching\RequestMatchScorer;
use App\Service\Submission\ApplicableLawResolver;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;

/**
 * Matching de documentos con solicitudes y creación automática, unificado
 * para los handlers single y batch (antes cada uno llevaba su propia copia,
 * con la del batch desactualizada). La resolución de la ley aplicable sigue
 * el camino canónico del single: CCAA vía ApplicableLawResolver → nombre de
 * ley extraído por la IA → ley estatal.
 *
 * Jerarquía de match (docs/document-processing.md, «Match»), idéntica en
 * single y batch porque ambos pasan por decide()/matchStrict()/matchSemantic():
 *   1. referencia normalizada única (solicitud, alternativas o reclamación);
 *      varias → ambiguous (nunca elección ciega)
 *   2. matchedRequestId del agente, propio y de fase compatible
 *   3. contenido ≥ SEMANTIC_HIGH con margen → semantic (sin modal)
 *   4. [SEMANTIC_LOW, SEMANTIC_HIGH) → suggested (enlace provisional + modal);
 *      empate → ambiguous (sin enlace, modal con candidatos)
 *   5. nada → none (huérfano / creación Request-Receipt)
 */
final class AccessRequestMatcher
{
    /** Content score that links without modal (with SEMANTIC_MARGIN over the runner-up). */
    public const SEMANTIC_HIGH = 0.70;
    /** Below this a content candidate is not a "duda razonable": orphan. */
    public const SEMANTIC_LOW = 0.35;
    /** Minimum lead of the best candidate over the second; less = tie → ambiguous. */
    public const SEMANTIC_MARGIN = 0.15;
    /** Pool scored per document (same bound as search_user_requests). */
    public const SEMANTIC_POOL = 500;

    public function __construct(
        private readonly AccessRequestRepository $accessRequestRepository,
        private readonly PublicBodyRepository $publicBodyRepository,
        private readonly ApplicableLawRepository $applicableLawRepository,
        private readonly AutonomousCommunityRepository $autonomousCommunityRepository,
        private readonly AccessRequestManager $accessRequestManager,
        private readonly ApplicableLawResolver $applicableLawResolver,
        private readonly EntityManagerInterface $entityManager,
        private readonly LoggerInterface $logger,
        private readonly ReferenceResolver $referenceResolver,
        private readonly ReferenceNormalizer $referenceNormalizer = new ReferenceNormalizer(),
        private readonly ReferenceExtractor $referenceExtractor = new ReferenceExtractor(),
        private readonly RequestMatchScorer $scorer = new RequestMatchScorer(),
    ) {
    }

    /**
     * Unique request matching one of the given references after
     * normalization (externalId, alternativeReferences, complaint.externalId
     * and its history). Ambiguous → null: callers that need the candidates use
     * resolveReferences()/decide().
     *
     * @param list<string|null> $references
     */
    public function matchByReferences(User $user, array $references): ?AccessRequest
    {
        $resolution = $this->resolveReferences($user, $references);
        if (\count($resolution['ids']) !== 1) {
            return null;
        }
        $existing = $this->accessRequestRepository->find($resolution['ids'][0]);
        if ($existing) {
            $this->logger->info('Matched request by reference number', [
                'referenceNumber' => $resolution['reference'],
                'field' => $resolution['field'],
                'accessRequestId' => (string) $existing->getId(),
            ]);
        }

        return $existing;
    }

    /**
     * Normalized comparison of references against the user's whole reference
     * index (one scalar query, no entity hydration).
     *
     * @param list<string|null> $references
     * @return array{ids: list<string>, reference: ?string, field: ?string, label: ?string}
     */
    public function resolveReferences(User $user, array $references): array
    {
        return $this->referenceResolver->resolve($user, $references);
    }

    /**
     * Full hierarchy for one analysed document (single handler, rematch
     * command): strict levels first, then content.
     *
     * @param array<string, mixed> $analysis
     */
    public function decide(User $user, ?Document $document, array $analysis): MatchDecision
    {
        $strict = $this->matchStrict($user, $document, $analysis);
        if ($strict->links() || $strict->level === MatchDecision::LEVEL_AMBIGUOUS) {
            return $strict;
        }

        return $this->matchSemantic($user, $analysis, $document, demotedAgentId: $strict->extra('agentDemoted')['requestId'] ?? null);
    }

    /**
     * Levels 1–2: reference (AI fields first, then references extracted from
     * the content) and the agent's matchedRequestId. Never content scoring.
     *
     * @param array<string, mixed> $analysis
     */
    public function matchStrict(User $user, ?Document $document, array $analysis): MatchDecision
    {
        $primary = $this->primaryReferences($document, $analysis);
        $extracted = array_values(array_diff($this->extractedReferences($document, $analysis), $primary));

        foreach (['análisis' => $primary, 'contenido' => $extracted] as $origin => $refs) {
            $resolution = $this->resolveReferences($user, $refs);
            if ($resolution['ids'] === []) {
                continue;
            }
            $reason = sprintf('referencia «%s» (%s) coincide con %s', $resolution['reference'], $origin, self::fieldLabel($resolution['field']));
            if (\count($resolution['ids']) === 1) {
                $request = $this->accessRequestRepository->find($resolution['ids'][0]);
                if ($request) {
                    $this->logger->info('Document matched by normalized reference', [
                        'reference' => $resolution['reference'], 'field' => $resolution['field'], 'accessRequestId' => $resolution['ids'][0],
                    ]);

                    return new MatchDecision(MatchDecision::LEVEL_REFERENCE, $request, 1.0, [$reason], reference: $resolution['reference']);
                }
            }

            // Several requests share the reference: never a blind choice.
            $candidates = $this->scoreCandidates(
                $this->accessRequestRepository->findForDocumentMatching($user, $resolution['ids']),
                $analysis,
                $document,
                prefixReason: sprintf('referencia «%s» coincide', $resolution['reference']),
                keepIncompatible: true,
            );
            $this->logger->info('Ambiguous reference match', ['reference' => $resolution['reference'], 'ids' => $resolution['ids']]);

            return new MatchDecision(MatchDecision::LEVEL_AMBIGUOUS, null, null, [sprintf('referencia «%s» coincide con %d solicitudes', $resolution['reference'], \count($resolution['ids']))], $candidates, $resolution['reference']);
        }

        // Level 2: agentic proposal, validated (owner + phase-compatible).
        $matchedRequestId = $analysis['matchedRequestId'] ?? null;
        if (\is_string($matchedRequestId) && $matchedRequestId !== '') {
            $matched = $this->accessRequestRepository->find($matchedRequestId);
            if ($matched && $matched->getUser() === $user) {
                $incompatible = $this->scorer->incompatibility($analysis, $matched);
                if ($incompatible === null) {
                    $this->logger->info('Matched request agentically', ['accessRequestId' => (string) $matched->getId()]);

                    return new MatchDecision(MatchDecision::LEVEL_AGENTIC, $matched, null, ['propuesta del agente (search_user_requests)']);
                }

                // A doubtful agent proposal goes to the content level, not to a direct link.
                $this->logger->info('Agentic match demoted', ['accessRequestId' => (string) $matched->getId(), 'reason' => $incompatible]);

                return MatchDecision::none()->withExtra('agentDemoted', ['requestId' => (string) $matched->getId(), 'reason' => $incompatible]);
            }
        }

        return MatchDecision::none();
    }

    /**
     * Levels 3–5: content score over the user's requests.
     *
     * @param array<string, mixed> $analysis
     */
    public function matchSemantic(User $user, array $analysis, ?Document $document = null, ?string $demotedAgentId = null): MatchDecision
    {
        $pool = $this->accessRequestRepository->findForDocumentMatching($user, null, self::SEMANTIC_POOL);
        $candidates = $this->scoreCandidates($pool, $analysis, $document, demotedAgentId: $demotedAgentId);
        $decision = self::decideFromCandidates($candidates);

        $this->logger->info('Semantic document match', [
            'level' => $decision->level,
            'score' => $decision->score,
            'accessRequestId' => $decision->request ? (string) $decision->request->getId() : null,
            'candidates' => array_map(static fn (MatchCandidate $c) => [(string) $c->request->getId(), round($c->score, 2)], \array_slice($candidates, 0, 3)),
        ]);

        return $demotedAgentId !== null ? $decision->withExtra('agentDemoted', ['requestId' => $demotedAgentId]) : $decision;
    }

    /**
     * Pure threshold logic (unit-tested).
     *
     * @param list<MatchCandidate> $candidates compatible, best first
     */
    public static function decideFromCandidates(array $candidates): MatchDecision
    {
        $eligible = array_values(array_filter($candidates, static fn (MatchCandidate $c) => $c->score >= self::SEMANTIC_LOW));
        if ($eligible === []) {
            return MatchDecision::none();
        }

        $top = $eligible[0];
        $second = $eligible[1] ?? null;
        if ($second !== null && $top->score - $second->score < self::SEMANTIC_MARGIN) {
            return new MatchDecision(
                MatchDecision::LEVEL_AMBIGUOUS,
                null,
                $top->score,
                [sprintf('empate entre candidatos (%.2f vs %.2f)', $top->score, $second->score)],
                $eligible,
            );
        }

        return new MatchDecision(
            $top->score >= self::SEMANTIC_HIGH ? MatchDecision::LEVEL_SEMANTIC : MatchDecision::LEVEL_SUGGESTED,
            $top->request,
            $top->score,
            $top->reasons,
            $eligible,
        );
    }

    /**
     * Feed back the complaint reference read from a complaint-phase document
     * into complaint.externalId when it is missing (case: "888/2026 CTPD"
     * stored nowhere). Never overwrites a different existing reference: a
     * mismatch is only reported ('conflict').
     *
     * @param array<string, mixed> $analysis
     * @return array{status: string, reference: string}|null null = nothing to record
     */
    public function recordComplaintReference(AccessRequest $request, array $analysis, ?Document $document = null): ?array
    {
        $type = $analysis['documentType'] ?? null;
        $type = $type instanceof DocumentType ? $type : (\is_string($type) ? DocumentType::tryFrom($type) : null);
        if (!$type?->isComplaintRelated()) {
            return null;
        }

        $ref = $this->complaintReferenceOf($analysis, $document);
        if ($ref === null) {
            return null;
        }

        // The request's own reference cited by the garante is not the complaint's.
        foreach (array_merge([$request->getExternalId()], $request->getAlternativeReferences()) as $own) {
            $normalizedOwn = $this->referenceNormalizer->normalize($own);
            if ($normalizedOwn !== null && $normalizedOwn->matches($ref)) {
                return null;
            }
        }

        $display = $ref->isNumbered()
            ? trim(($ref->organism ? $ref->organism . ' ' : '') . $ref->key)
            : trim($ref->raw);

        $complaint = $request->getComplaint();
        if ($complaint === null) {
            return ['status' => 'no_complaint', 'reference' => $display];
        }

        foreach (array_merge([$complaint->getExternalId()], $complaint->getExternalIds()) as $known) {
            $normalizedKnown = $this->referenceNormalizer->normalize($known);
            if ($normalizedKnown !== null && $normalizedKnown->matches($ref)) {
                return ['status' => 'already_known', 'reference' => $display];
            }
        }

        if ($complaint->getExternalId() !== null && trim($complaint->getExternalId()) !== '') {
            $this->logger->warning('Complaint reference conflict: not overwriting', [
                'accessRequestId' => (string) $request->getId(),
                'stored' => $complaint->getExternalId(),
                'document' => $display,
            ]);

            return ['status' => 'conflict', 'reference' => $display];
        }

        $complaint->setExternalId($display);
        $this->logger->info('Complaint reference recorded from document', [
            'accessRequestId' => (string) $request->getId(),
            'reference' => $display,
        ]);

        return ['status' => 'recorded', 'reference' => $display];
    }

    /**
     * @param array<string, mixed> $analysis
     * @return list<string>
     */
    public function primaryReferences(?Document $document, array $analysis): array
    {
        return array_values(array_unique(array_filter([
            \is_string($analysis['complaintReference'] ?? null) ? $analysis['complaintReference'] : null,
            \is_string($analysis['referenceNumber'] ?? null) ? $analysis['referenceNumber'] : null,
            $document?->getSourceMetadata()['expedienteRef'] ?? null,
        ], static fn ($r) => \is_string($r) && trim($r) !== '')));
    }

    /**
     * @param array<string, mixed> $analysis
     * @return list<string>
     */
    public function extractedReferences(?Document $document, array $analysis): array
    {
        $type = $analysis['documentType'] ?? null;
        $type = $type instanceof DocumentType ? $type : (\is_string($type) ? DocumentType::tryFrom($type) : null);
        $complaintPhase = ($type?->isComplaintRelated() ?? false) || ($analysis['phase'] ?? null) === 'reclamacion';

        return $this->referenceExtractor->extract(
            ReferenceExtractor::textsFor($analysis, $document?->getOriginalFilename(), $document?->getFullText()),
            $complaintPhase,
        );
    }

    /**
     * @param list<AccessRequest>  $requests
     * @param array<string, mixed> $analysis
     * @return list<MatchCandidate> best first; incompatible dropped unless $keepIncompatible
     */
    private function scoreCandidates(
        array $requests,
        array $analysis,
        ?Document $document,
        ?string $prefixReason = null,
        bool $keepIncompatible = false,
        ?string $demotedAgentId = null,
    ): array {
        $docRefs = $this->referenceNormalizer->normalizeAll(array_merge(
            $this->primaryReferences($document, $analysis),
            $this->extractedReferences($document, $analysis),
        ));
        $keywords = $this->extractKeywords($analysis);

        $scored = [];
        foreach ($requests as $i => $request) {
            $candidate = $this->scorer->score($analysis, $request, $docRefs, $keywords, (string) $request->getId() === $demotedAgentId);
            if (!$candidate->compatible && !$keepIncompatible) {
                continue;
            }
            if ($candidate->compatible && $candidate->score <= 0.0 && $prefixReason === null) {
                continue;
            }
            if ($prefixReason !== null) {
                $candidate = new MatchCandidate($candidate->request, $candidate->score, array_merge([$prefixReason], $candidate->reasons), $candidate->compatible);
            }
            $scored[] = [$candidate, $i];
        }
        // Score desc; ties keep the pool order (most recently sent first).
        usort($scored, static fn (array $a, array $b) => [$b[0]->score, $a[1]] <=> [$a[0]->score, $b[1]]);

        return array_column($scored, 0);
    }

    /** @param array<string, mixed> $analysis */
    private function complaintReferenceOf(array $analysis, ?Document $document): ?NormalizedReference
    {
        // 1) dedicated field; 2) referenceNumber shaped like a garante number; 3) content.
        $explicit = $this->referenceNormalizer->normalize(\is_string($analysis['complaintReference'] ?? null) ? $analysis['complaintReference'] : null);
        if ($explicit !== null) {
            return $explicit;
        }
        foreach (array_merge(
            [\is_string($analysis['referenceNumber'] ?? null) ? $analysis['referenceNumber'] : null],
            $this->extractedReferences($document, $analysis),
        ) as $raw) {
            $ref = $this->referenceNormalizer->normalize($raw);
            if ($ref !== null && $ref->isNumbered() && $ref->organism !== null) {
                return $ref;
            }
        }

        return null;
    }

    private static function fieldLabel(?string $field): string
    {
        return match ($field) {
            'externalId' => 'el nº de expediente de la solicitud',
            'alternativeReference' => 'una referencia alternativa de la solicitud',
            'complaint' => 'la referencia de la reclamación',
            default => 'la solicitud',
        };
    }

    /**
     * Extract keywords from AI analysis that can be used to match related documents.
     * Looks for contract IDs, platform identifiers, and other unique references.
     * Since the semantic matcher this is ONE signal of RequestMatchScorer
     * (W_KEYWORDS), never a match criterion on its own; complaint references
     * do not go through here (ReferenceNormalizer/ReferenceExtractor).
     *
     * @param array<string, mixed> $analysis
     * @return string[]
     */
    public function extractKeywords(array $analysis): array
    {
        $keywords = [];
        $text = ($analysis['requestDescription'] ?? '') . ' ' . ($analysis['requestTitle'] ?? '');

        // Extract contract/platform identifiers (e.g., "2020/011739", "VCM-036")
        if (preg_match_all('/\b\d{4}\/\d{5,}\b/', $text, $matches)) {
            $keywords = array_merge($keywords, $matches[0]);
        }

        // Extract line/route codes (e.g., "VCM-036", "DIV-123")
        if (preg_match_all('/\b[A-Z]{2,4}-\d{2,4}\b/', $text, $matches)) {
            $keywords = array_merge($keywords, $matches[0]);
        }

        // Extract expedition numbers (e.g., "AYTOZAM-SEIS-4420/2025")
        if (preg_match_all('/\b[A-Z]+-[A-Z]+-\d+\/\d{4}\b/', $text, $matches)) {
            $keywords = array_merge($keywords, $matches[0]);
        }

        // Extract NIF/CIF references
        if (preg_match_all('/\b[A-Z]\d{7,8}[A-Z0-9]?\b/', $text, $matches)) {
            $keywords = array_merge($keywords, $matches[0]);
        }

        return array_unique($keywords);
    }

    /**
     * Map the AI-extracted publicBodyType to a PublicBody level. Falls back to
     * the legacy 'other' marker when the AI couldn't tell — those bodies are
     * reviewed by hand (see PublicBody docblock).
     */
    public static function deriveLevel(?string $publicBodyType): string
    {
        return match ($publicBodyType) {
            'ayuntamiento', 'diputacion' => PublicBody::LEVEL_LOCAL,
            'consejeria_autonomica', 'universidad' => PublicBody::LEVEL_AUTONOMOUS,
            'ministerio', 'organismo_autonomo' => PublicBody::LEVEL_STATE,
            default => 'other',
        };
    }

    /**
     * Create a new AccessRequest from the analysis of a Request/Receipt
     * document. Callers decide *whether* to create (type check); this method
     * owns the how: CCAA → PublicBody (find-or-create with derived level) →
     * ApplicableLaw (resolver → AI hint → state) → AccessRequestManager::create.
     *
     * @param array<string, mixed> $analysis
     */
    public function createFromAnalysis(
        User $user,
        array $analysis,
        Document $document,
        ?string $externalId,
        ?\DateTimeImmutable $sentAt = null,
    ): ?AccessRequest {
        // Find autonomous community from extracted code
        $autonomousCommunity = null;
        $ccaaCode = $analysis['autonomousCommunityCode'] ?? null;
        if ($ccaaCode) {
            $autonomousCommunity = $this->autonomousCommunityRepository->findByCode($ccaaCode);
            $this->logger->info('AI extracted autonomous community', [
                'code' => $ccaaCode,
                'found' => $autonomousCommunity !== null,
            ]);
        }

        // Find or create public body
        $publicBody = null;
        $publicBodyName = $analysis['publicBodyName'] ?? null;
        $this->logger->info('AI extracted public body', ['publicBodyName' => $publicBodyName]);
        if ($publicBodyName) {
            $publicBody = $this->publicBodyRepository->findOneByNameLike($publicBodyName);

            // Auto-create if not found
            if (!$publicBody) {
                $publicBody = new PublicBody();
                $publicBody->setName($publicBodyName);
                $publicBody->setLevel(self::deriveLevel($analysis['publicBodyType'] ?? null));
                if ($autonomousCommunity) {
                    $publicBody->setAutonomousCommunity($autonomousCommunity);
                }
                $this->entityManager->persist($publicBody);
                $this->logger->info('Created new public body from document', [
                    'name' => $publicBodyName,
                    'level' => $publicBody->getLevel(),
                    'autonomousCommunity' => $ccaaCode,
                ]);
            }
        }

        // Find applicable law — preserves the original priority:
        //   1) CCAA-derived law (resolver does findByAutonomousCommunity).
        //   2) AI-extracted law name (acts as a tiebreaker for bodies
        //      whose CCAA-derived law isn't found in the catalogue).
        //   3) State law (resolver default).
        $applicableLaw = null;
        if ($publicBody && $publicBody->getAutonomousCommunity()) {
            $applicableLaw = $this->applicableLawResolver->resolveFor($publicBody);
            if ($applicableLaw && $applicableLaw->getAutonomousCommunity()) {
                $this->logger->info('Found applicable law by autonomous community', [
                    'law' => $applicableLaw->getShortCode(),
                    'ccaa' => $ccaaCode,
                ]);
            } else {
                // Resolver fell straight to state — null it so the AI
                // hint below gets a chance.
                $applicableLaw = null;
            }
        }

        if (!$applicableLaw) {
            $lawName = $analysis['applicableLaw'] ?? null;
            if ($lawName) {
                $applicableLaw = $this->applicableLawRepository->findOneByNameLike($lawName);
            }
        }

        // Use defaults if not found
        if (!$publicBody) {
            // Get first public body as fallback (user can edit later)
            $publicBody = $this->publicBodyRepository->findOneBy([]);
        }
        if (!$applicableLaw) {
            $applicableLaw = $this->applicableLawResolver->resolveFor($publicBody);
        }

        if (!$publicBody || !$applicableLaw) {
            $this->logger->warning('Cannot create access request: missing public body or law');
            return null;
        }

        // Determine sent date
        if ($sentAt === null) {
            if (!empty($analysis['documentDate'])) {
                try {
                    $sentAt = new \DateTimeImmutable($analysis['documentDate']);
                } catch (\Exception) {
                    $sentAt = new \DateTimeImmutable();
                }
            } else {
                $sentAt = new \DateTimeImmutable();
            }
        }

        // Titles like "Solicitud de acceso a información pública" carry no
        // signal — fall back to the filename so the list stays scannable.
        $title = $analysis['requestTitle'] ?? null;
        if (!$title || in_array(mb_strtolower($title), [
            'solicitud de acceso a información pública',
        ], true)) {
            $title = 'Solicitud importada - ' . $document->getOriginalFilename();
        }

        $accessRequest = $this->accessRequestManager->create(
            user: $user,
            title: $title,
            description: $analysis['requestDescription'] ?? $analysis['summary'] ?? '',
            publicBody: $publicBody,
            applicableLaw: $applicableLaw,
            sentAt: $sentAt,
            externalId: $externalId,
        );

        $this->logger->info('Created new access request from document', [
            'accessRequestId' => (string) $accessRequest->getId(),
            'title' => $accessRequest->getTitle(),
        ]);

        return $accessRequest;
    }
}
