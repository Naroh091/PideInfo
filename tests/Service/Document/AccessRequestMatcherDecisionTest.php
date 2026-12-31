<?php

declare(strict_types=1);

namespace App\Tests\Service\Document;

use App\Entity\AccessRequest;
use App\Entity\AccessRequestComplaint;
use App\Entity\ApplicableLaw;
use App\Entity\Document;
use App\Entity\PublicBody;
use App\Entity\User;
use App\Enum\DocumentType;
use App\MessageHandler\ProcessDocumentHandler;
use App\Service\Document\AccessRequestMatcher;
use App\Service\Document\Matching\MatchDecision;
use App\Tests\Support\PurgesAccessRequestFixtures;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Match hierarchy against postgres_test (reference index, eager pool, real
 * repository queries). Single and batch handlers share these exact calls:
 * decide() (single, rematch) and matchStrict() + matchSemantic() (batch).
 */
final class AccessRequestMatcherDecisionTest extends KernelTestCase
{
    use PurgesAccessRequestFixtures;

    private EntityManagerInterface $em;
    private AccessRequestMatcher $matcher;
    private User $user;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = static::getContainer()->get('doctrine')->getManager();
        $this->matcher = static::getContainer()->get(AccessRequestMatcher::class);
        $this->user = $this->makeUser();
    }

    // ── Level 1: normalized reference ──

    public function testCaseAComplaintReferenceVariantLinksWithoutModal(): void
    {
        $target = $this->makeRequest('Solicitud 2026/935306', complaintRef: 'CTG 252/2026', externalId: '2026/935306');
        $this->makeRequest('Otra solicitud', complaintRef: 'CTG 999/2026');

        // Real case a): the AI read "CTG 252/2026"; filename "CTG 252_26.pdf".
        $decision = $this->matcher->decide($this->user, $this->doc('CTG 252_26.pdf'), [
            'documentType' => DocumentType::ComplaintResolution,
            'referenceNumber' => 'CTG 252/2026',
        ]);
        self::assertSame(MatchDecision::LEVEL_REFERENCE, $decision->level);
        self::assertSame((string) $target->getId(), (string) $decision->request->getId());
        self::assertSame(Document::MATCH_REFERENCE, $decision->matchMethod());
        self::assertStringContainsString('la referencia de la reclamación', $decision->reasons[0]);

        // Same document with NO AI reference: the filename variant is enough (regex extraction).
        $fromContent = $this->matcher->decide($this->user, $this->doc('CTG 252_26.pdf'), ['documentType' => DocumentType::ComplaintResolution]);
        self::assertSame(MatchDecision::LEVEL_REFERENCE, $fromContent->level);
        self::assertSame((string) $target->getId(), (string) $fromContent->request->getId());
        self::assertStringContainsString('(contenido)', $fromContent->reasons[0]);
    }

    public function testAlternativeReferenceWithSlashMatches(): void
    {
        // findByExternalId's CAST(json AS TEXT) LIKE never found it: the json
        // column stores "2026\/935306". The index decodes it.
        $target = $this->makeRequest('Solicitud alt', alternativeRefs: ['2026/935306']);

        self::assertSame(
            (string) $target->getId(),
            (string) $this->matcher->matchByReferences($this->user, ['2026-935306'])?->getId(),
        );
    }

    public function testAmbiguousReferenceNeverPicksBlindly(): void
    {
        $a = $this->makeRequest('Solicitud A', complaintRef: 'CTG 252/2026');
        $b = $this->makeRequest('Solicitud B', complaintRef: '252/2026');

        $decision = $this->matcher->decide($this->user, $this->doc('resolucion.pdf'), [
            'documentType' => DocumentType::ComplaintResolution,
            'referenceNumber' => '252/2026',
        ]);

        self::assertSame(MatchDecision::LEVEL_AMBIGUOUS, $decision->level);
        self::assertFalse($decision->links());
        self::assertNull($decision->matchMethod());
        $ids = array_map(static fn ($c) => (string) $c->request->getId(), $decision->candidates);
        self::assertEqualsCanonicalizing([(string) $a->getId(), (string) $b->getId()], $ids);
        self::assertSame('referencia «252/2026» coincide', $decision->candidates[0]->reasons[0]);
        self::assertNull($this->matcher->matchByReferences($this->user, ['252/2026']), 'unique-only API returns null on ambiguity');
    }

    public function testOtherUsersReferencesAreInvisible(): void
    {
        $stranger = $this->makeUser();
        $this->makeRequest('Ajena', complaintRef: 'CTG 252/2026', owner: $stranger);

        self::assertNull($this->matcher->matchByReferences($this->user, ['CTG 252/2026']));
    }

    // ── Complaint reference feedback (case b) ──

    public function testCaseBRegageInContentLinksAndRecordsMissingComplaintReference(): void
    {
        $target = $this->makeRequest('Solicitud REGAGE', externalId: 'REGAGE26e00070208946', alternativeRefs: ['REGAGE26e00097580743'], complaintRef: null, withComplaint: true);

        $doc = $this->doc('888_2026 CTPD.pdf', fullText: "CONSEJO DE TRANSPARENCIA\nAsunto: reclamación 888/2026 CTPD\nSolicitud REGAGE26e00097580743\n");
        $analysis = ['documentType' => DocumentType::ComplaintProcessingStart, 'referenceNumber' => '888/2026 CTPD', 'complaintReference' => '888/2026 CTPD'];

        $decision = $this->matcher->decide($this->user, $doc, $analysis);
        self::assertSame(MatchDecision::LEVEL_REFERENCE, $decision->level);
        self::assertSame((string) $target->getId(), (string) $decision->request->getId());

        $recorded = $this->matcher->recordComplaintReference($decision->request, $analysis, $doc);
        self::assertSame(['status' => 'recorded', 'reference' => 'CTPD 888/2026'], $recorded);
        $this->em->flush();
        $this->em->clear();

        $fresh = $this->em->getRepository(AccessRequest::class)->find($target->getId());
        self::assertSame('CTPD 888/2026', $fresh->getComplaint()->getExternalId());

        // Future documents of the same complaint now match by reference directly.
        self::assertSame((string) $target->getId(), (string) $this->matcher->matchByReferences($this->user, ['888_2026 CTPD'])?->getId());
    }

    public function testComplaintReferenceIsNeverOverwritten(): void
    {
        $request = $this->makeRequest('Con referencia', complaintRef: 'CTBG 2112/2026');
        $analysis = ['documentType' => DocumentType::ComplaintResolution, 'complaintReference' => 'CTBG 3000/2026'];

        self::assertSame(['status' => 'conflict', 'reference' => 'CTBG 3000/2026'], $this->matcher->recordComplaintReference($request, $analysis));
        self::assertSame('CTBG 2112/2026', $request->getComplaint()->getExternalId());
        self::assertSame('already_known', $this->matcher->recordComplaintReference($request, ['documentType' => DocumentType::ComplaintResolution, 'complaintReference' => '2112/2026'])['status']);
        self::assertNull($this->matcher->recordComplaintReference($request, ['documentType' => DocumentType::Response, 'complaintReference' => '1/2026']), 'only complaint-phase documents');
    }

    // ── Level 2: agentic ──

    public function testAgenticMatchLinksWhenCompatibleAndIsDemotedOtherwise(): void
    {
        $withComplaint = $this->makeRequest('Con reclamación', withComplaint: true);
        $decision = $this->matcher->decide($this->user, $this->doc('x.pdf'), [
            'documentType' => DocumentType::ComplaintResolution,
            'matchedRequestId' => (string) $withComplaint->getId(),
        ]);
        self::assertSame(MatchDecision::LEVEL_AGENTIC, $decision->level);
        self::assertSame(Document::MATCH_REFERENCE, $decision->matchMethod());

        // A complaint resolution proposed for a request without complaint is
        // doubtful: never a direct link.
        $noComplaint = $this->makeRequest('Sin reclamación');
        $demoted = $this->matcher->decide($this->user, $this->doc('y.pdf'), [
            'documentType' => DocumentType::ComplaintResolution,
            'matchedRequestId' => (string) $noComplaint->getId(),
        ]);
        self::assertNotSame(MatchDecision::LEVEL_AGENTIC, $demoted->level);
        self::assertNotSame((string) $noComplaint->getId(), (string) $demoted->request?->getId());
        self::assertSame((string) $noComplaint->getId(), $demoted->extra('agentDemoted')['requestId']);
    }

    // ── Levels 3–5: content ──

    public function testStrongContentLinksWithoutModal(): void
    {
        $target = $this->makeRequest('Contratos de alumbrado de El Algar', description: 'Copia de los contratos de alumbrado público del barrio de El Algar', body: 'Ayuntamiento de Cartagena', withComplaint: true);
        $this->makeRequest('Presupuesto de fiestas patronales', description: 'Gasto en fiestas', body: 'Ayuntamiento de Murcia');

        $decision = $this->matcher->decide($this->user, $this->doc('resolucion.pdf'), [
            'documentType' => DocumentType::ComplaintResolution,
            'publicBodyName' => 'Ayuntamiento de Cartagena',
            'requestTitle' => 'Contratos alumbrado El Algar',
            'summary' => 'Se estima la reclamación sobre los contratos de alumbrado de El Algar',
            'documentDate' => '2026-05-10',
        ]);

        self::assertSame(MatchDecision::LEVEL_SEMANTIC, $decision->level, implode(' | ', $decision->reasons));
        self::assertSame((string) $target->getId(), (string) $decision->request->getId());
        self::assertSame(Document::MATCH_SEMANTIC, $decision->matchMethod());
        self::assertGreaterThanOrEqual(AccessRequestMatcher::SEMANTIC_HIGH, $decision->score);
        self::assertSame('semantic', $decision->toAudit()['level']);
    }

    public function testTieGoesToModalWithoutLink(): void
    {
        foreach (['A', 'B'] as $suffix) {
            $this->makeRequest('Contratos de alumbrado de El Algar ' . $suffix, description: 'Contratos de alumbrado público de El Algar', body: 'Ayuntamiento de Cartagena', withComplaint: true);
        }

        $decision = $this->matcher->decide($this->user, $this->doc('resolucion.pdf'), [
            'documentType' => DocumentType::ComplaintResolution,
            'publicBodyName' => 'Ayuntamiento de Cartagena',
            'requestTitle' => 'Contratos alumbrado El Algar',
            'documentDate' => '2026-05-10',
        ]);

        self::assertSame(MatchDecision::LEVEL_AMBIGUOUS, $decision->level);
        self::assertNull($decision->request);
        self::assertCount(2, $decision->candidates);
    }

    public function testNoSignalsIsOrphan(): void
    {
        $this->makeRequest('Presupuesto de fiestas patronales', description: 'Gasto en fiestas', body: 'Ayuntamiento de Murcia');

        $decision = $this->matcher->decide($this->user, $this->doc('carta.pdf'), [
            'documentType' => DocumentType::Other,
            'publicBodyName' => 'Diputación de Badajoz',
            'summary' => 'Comunicación sobre carreteras provinciales',
        ]);

        self::assertSame(MatchDecision::LEVEL_NONE, $decision->level);
        self::assertSame([], $decision->candidates);
    }

    public function testIncompatiblePhaseNeverLinksEvenWithPerfectContent(): void
    {
        $this->makeRequest('Contratos de alumbrado de El Algar', description: 'Contratos de alumbrado público de El Algar', body: 'Ayuntamiento de Cartagena', withComplaint: false);

        $decision = $this->matcher->decide($this->user, $this->doc('resolucion.pdf'), [
            'documentType' => DocumentType::ComplaintResolution,
            'publicBodyName' => 'Ayuntamiento de Cartagena',
            'requestTitle' => 'Contratos alumbrado El Algar',
            'documentDate' => '2026-05-10',
        ]);

        self::assertSame(MatchDecision::LEVEL_NONE, $decision->level);
        self::assertNull($decision->request);
    }

    // ── Single handler wiring (batch uses matchStrict + matchSemantic) ──

    public function testSingleHandlerStoresAuditAndLeavesAmbiguousOrphan(): void
    {
        $this->makeRequest('Solicitud A', complaintRef: 'CTG 252/2026');
        $this->makeRequest('Solicitud B', complaintRef: '252/2026');
        $doc = $this->doc('resolucion.pdf');
        $analysis = ['documentType' => DocumentType::ComplaintResolution, 'referenceNumber' => '252/2026'];
        $doc->setAiMetadata($analysis);

        $handler = static::getContainer()->get(ProcessDocumentHandler::class);
        $method = new \ReflectionMethod($handler, 'findOrCreateAccessRequest');
        $result = $method->invoke($handler, $doc, $analysis);

        self::assertNull($result, 'ambiguous: no link and no new request');
        self::assertNull($doc->getMatchMethod());
        self::assertSame('ambiguous', $doc->getAiMetadata()['matching']['level']);
        self::assertCount(2, $doc->getAiMetadata()['matching']['candidates']);
        self::assertArrayHasKey('reasons', $doc->getAiMetadata()['matching']['candidates'][0]);
    }

    // ── fixtures ──

    private function doc(string $filename, ?string $fullText = null): Document
    {
        $doc = new Document();
        $doc->setOriginalFilename($filename);
        $doc->setStoredFilename('test/' . bin2hex(random_bytes(6)) . '.pdf');
        $doc->setMimeType('application/pdf');
        $doc->setFileSize(1000);
        $doc->setUploadedBy($this->user);
        $doc->setFullText($fullText);

        return $doc;
    }

    /** @param list<string> $alternativeRefs */
    private function makeRequest(
        string $title,
        ?string $complaintRef = null,
        ?string $externalId = null,
        array $alternativeRefs = [],
        bool $withComplaint = false,
        string $description = 'Fixture',
        string $body = 'Organismo de Prueba',
        ?User $owner = null,
    ): AccessRequest {
        $publicBody = new PublicBody();
        $publicBody->setName($body);
        $this->em->persist($publicBody);
        $this->trackFixtureBody($publicBody->getId()->toRfc4122());

        $law = new ApplicableLaw();
        $law->setName('Ley 19/2013');
        $law->setShortCode('LTBG');
        $this->em->persist($law);
        $this->trackFixtureLaw($law->getId()->toRfc4122());

        $request = new AccessRequest();
        $request->setUser($owner ?? $this->user);
        $request->setPublicBody($publicBody);
        $request->setApplicableLaw($law);
        $request->setTitle($title);
        $request->setDescription($description);
        $request->setStatus(AccessRequest::STATUS_PROCESSING);
        $request->setSentAt(new \DateTimeImmutable('2026-01-15'));
        $request->setExternalId($externalId);
        foreach ($alternativeRefs as $ref) {
            $request->addAlternativeReference($ref);
        }
        if ($complaintRef !== null || $withComplaint) {
            $complaint = new AccessRequestComplaint();
            $complaint->setAccessRequest($request);
            $complaint->setStatus(AccessRequestComplaint::STATUS_RECLAIMED);
            $complaint->setExternalId($complaintRef);
            $request->setComplaint($complaint);
            $this->em->persist($complaint);
        }
        $this->em->persist($request);
        $this->em->flush();
        $this->trackFixtureRequest($request->getId()->toRfc4122());

        return $request;
    }

    private function makeUser(): User
    {
        $user = new User();
        $user->setEmail('match+' . bin2hex(random_bytes(4)) . '@example.com');
        $user->setPassword('x');
        $user->setFirstName('Test');
        $user->setLastName('User');
        $this->em->persist($user);
        $this->em->flush();
        $this->trackFixtureUser($user->getId()->toRfc4122());

        return $user;
    }
}
