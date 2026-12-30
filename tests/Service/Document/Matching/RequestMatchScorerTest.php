<?php

declare(strict_types=1);

namespace App\Tests\Service\Document\Matching;

use App\Entity\AccessRequest;
use App\Entity\AccessRequestComplaint;
use App\Entity\ApplicableLaw;
use App\Entity\ComplaintOrganism;
use App\Entity\PublicBody;
use App\Enum\DocumentType;
use App\Service\Document\AccessRequestMatcher;
use App\Service\Document\Matching\MatchCandidate;
use App\Service\Document\Matching\MatchDecision;
use App\Service\Document\Matching\ReferenceNormalizer;
use App\Service\Document\Matching\RequestMatchScorer;
use PHPUnit\Framework\TestCase;

final class RequestMatchScorerTest extends TestCase
{
    private RequestMatchScorer $scorer;

    protected function setUp(): void
    {
        $this->scorer = new RequestMatchScorer();
    }

    public function testOrganismTopicDateAndPhaseGiveAStrongScore(): void
    {
        $request = $this->request('Ayuntamiento de Cartagena', 'Contratos de alumbrado público en El Algar', 'Copia de los contratos de alumbrado del barrio de El Algar 2024', '2026-03-01', complaint: true);

        $candidate = $this->scorer->score([
            'documentType' => DocumentType::ComplaintResolution,
            'publicBodyName' => 'Ayuntamiento de Cartagena',
            'requestTitle' => 'Contratos alumbrado El Algar',
            'summary' => 'El Consejo estima la reclamación sobre los contratos de alumbrado de El Algar.',
            'documentDate' => '2026-05-10',
        ], $request);

        self::assertTrue($candidate->compatible);
        self::assertGreaterThanOrEqual(AccessRequestMatcher::SEMANTIC_HIGH, $candidate->score);
        self::assertContains('coincide organismo «Ayuntamiento de Cartagena»', $candidate->reasons);
        self::assertContains('fase de reclamación compatible', $candidate->reasons);
        self::assertStringStartsWith('tema: ', $candidate->reasons[1]);
    }

    public function testGenericOrganismWordsDoNotMatch(): void
    {
        $request = $this->request('Ayuntamiento de Madrid', 'Presupuesto de fiestas', 'Gasto en fiestas patronales', '2026-03-01');

        $candidate = $this->scorer->score([
            'documentType' => DocumentType::Response,
            'publicBodyName' => 'Ayuntamiento de Cartagena',
            'summary' => 'Respuesta sobre alumbrado',
            'documentDate' => '2026-05-10',
        ], $request);

        self::assertNotContains('coincide organismo «Ayuntamiento de Madrid»', $candidate->reasons);
        self::assertLessThan(AccessRequestMatcher::SEMANTIC_LOW, $candidate->score);
    }

    public function testComplaintResolutionNeverMatchesARequestWithoutComplaint(): void
    {
        $request = $this->request('Ayuntamiento de Cartagena', 'Contratos de alumbrado', 'Contratos de alumbrado', '2026-03-01', complaint: false);

        $candidate = $this->scorer->score([
            'documentType' => DocumentType::ComplaintResolution,
            'publicBodyName' => 'Ayuntamiento de Cartagena',
            'requestTitle' => 'Contratos de alumbrado',
            'documentDate' => '2026-05-10',
        ], $request);

        self::assertFalse($candidate->compatible);
        self::assertSame(0.0, $candidate->score);
        self::assertSame(['documento de reclamación y la solicitud no tiene reclamación'], $candidate->reasons);
    }

    public function testDraftAndEarlierDocumentAreIncompatible(): void
    {
        $draft = $this->request('Ministerio del Interior', 'Datos de radares', 'Radares', null);
        $draft->setStatus(AccessRequest::STATUS_PENDING);
        self::assertSame('la solicitud es un borrador sin enviar', $this->scorer->incompatibility(['documentType' => DocumentType::Response], $draft));

        $sent = $this->request('Ministerio del Interior', 'Datos de radares', 'Radares', '2026-05-01');
        self::assertStringStartsWith('documento (01/03/2026) anterior al envío', (string) $this->scorer->incompatibility(['documentType' => DocumentType::Response, 'documentDate' => '2026-03-01'], $sent));
        // A Request/Receipt document may predate (it IS the sending).
        self::assertNull($this->scorer->incompatibility(['documentType' => DocumentType::Receipt, 'documentDate' => '2026-03-01'], $sent));
    }

    public function testPartialReferencesOnlyReinforce(): void
    {
        $normalizer = new ReferenceNormalizer();
        $request = $this->request('Xunta de Galicia', 'Expedientes de incendios', 'Expedientes de incendios forestales', '2026-01-10', complaint: true, complaintRef: 'CTG 100/2026', garante: 'CTG');
        $refs = $normalizer->normalizeAll(['CTG 252/2026']);

        // Without organism/topic, a partial reference (same year/garante) adds nothing.
        $bare = $this->scorer->score(['documentType' => DocumentType::ComplaintResolution, 'documentDate' => '2026-05-01'], $request, $refs);
        self::assertNotContains('mismo garante (CTG)', $bare->reasons);

        // With organism, it reinforces.
        $withOrg = $this->scorer->score(['documentType' => DocumentType::ComplaintResolution, 'publicBodyName' => 'Xunta de Galicia', 'documentDate' => '2026-05-01'], $request, $refs);
        self::assertContains('mismo garante (CTG)', $withOrg->reasons);
        self::assertContains('mismo año de referencia (2026)', $withOrg->reasons);
    }

    public function testLegacyKeywordIsASignal(): void
    {
        $request = $this->request('Ayuntamiento de Zamora', 'Contrato AYTOZAM-SEIS-4420/2025', 'Expediente AYTOZAM-SEIS-4420/2025', '2026-01-10');
        $candidate = $this->scorer->score(['documentType' => DocumentType::Response, 'documentDate' => '2026-02-01'], $request, [], ['AYTOZAM-SEIS-4420/2025']);

        self::assertContains('identificador AYTOZAM-SEIS-4420/2025 en la solicitud', $candidate->reasons);
        self::assertEqualsWithDelta(RequestMatchScorer::W_KEYWORDS + RequestMatchScorer::W_DATE, $candidate->score, 0.001);
    }

    // ── thresholds (AccessRequestMatcher::decideFromCandidates) ──

    public function testHighWithMarginIsSemanticLink(): void
    {
        $a = $this->candidate(0.80);
        $decision = AccessRequestMatcher::decideFromCandidates([$a, $this->candidate(0.40)]);

        self::assertSame(MatchDecision::LEVEL_SEMANTIC, $decision->level);
        self::assertSame($a->request, $decision->request);
        self::assertSame('semantic', $decision->matchMethod());
        self::assertTrue($decision->links());
    }

    public function testBetweenLowAndHighIsSuggestedProvisionalLink(): void
    {
        $decision = AccessRequestMatcher::decideFromCandidates([$this->candidate(0.50)]);

        self::assertSame(MatchDecision::LEVEL_SUGGESTED, $decision->level);
        self::assertSame('keywords', $decision->matchMethod(), 'provisional link → verification modal');
    }

    public function testTieIsAmbiguousWithoutLink(): void
    {
        $decision = AccessRequestMatcher::decideFromCandidates([$this->candidate(0.85), $this->candidate(0.78)]);

        self::assertSame(MatchDecision::LEVEL_AMBIGUOUS, $decision->level);
        self::assertNull($decision->request);
        self::assertFalse($decision->links());
        self::assertCount(2, $decision->candidates);
    }

    public function testBelowLowIsNone(): void
    {
        $decision = AccessRequestMatcher::decideFromCandidates([$this->candidate(0.34)]);

        self::assertSame(MatchDecision::LEVEL_NONE, $decision->level);
        self::assertSame([], $decision->candidates);
        self::assertSame(MatchDecision::LEVEL_NONE, AccessRequestMatcher::decideFromCandidates([])->level);
    }

    public function testThresholdConstants(): void
    {
        self::assertSame(0.70, AccessRequestMatcher::SEMANTIC_HIGH);
        self::assertSame(0.35, AccessRequestMatcher::SEMANTIC_LOW);
        self::assertSame(0.15, AccessRequestMatcher::SEMANTIC_MARGIN);
    }

    // ── helpers ──

    private function candidate(float $score): MatchCandidate
    {
        return new MatchCandidate($this->request('Org', 'T', 'D', '2026-01-01'), $score, ['x']);
    }

    private function request(string $body, string $title, string $description, ?string $sentAt, bool $complaint = false, ?string $complaintRef = null, ?string $garante = null): AccessRequest
    {
        $publicBody = new PublicBody();
        $publicBody->setName($body);
        $law = new ApplicableLaw();
        $law->setName('Ley');
        if ($garante !== null) {
            $organism = new ComplaintOrganism();
            $organism->setShortName($garante);
            $law->setComplaintOrganism($organism);
        }

        $request = new AccessRequest();
        $request->setTitle($title);
        $request->setDescription($description);
        $request->setPublicBody($publicBody);
        $request->setApplicableLaw($law);
        $request->setStatus(AccessRequest::STATUS_PROCESSING);
        $request->setSentAt($sentAt !== null ? new \DateTimeImmutable($sentAt) : null);
        if ($complaint) {
            $c = new AccessRequestComplaint();
            $c->setAccessRequest($request);
            $c->setStatus(AccessRequestComplaint::STATUS_RECLAIMED);
            if ($complaintRef !== null) {
                $c->setExternalId($complaintRef);
            }
            $request->setComplaint($c);
        }

        return $request;
    }
}
