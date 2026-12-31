<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\AccessRequest;
use App\Entity\AccessRequestComplaint;
use App\Entity\ApplicableLaw;
use App\Entity\Document;
use App\Entity\PublicBody;
use App\Entity\User;
use App\Enum\DocumentType;
use App\Service\Document\AccessRequestMatcher;
use App\Tests\Support\PurgesAccessRequestFixtures;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Modal contract: /documentos/status, /documentos/orphaned and
 * /documentos/keyword-matched expose candidates[] (ordered, with reasons)
 * built from the matching audit the handlers store; the dashboard renders the
 * "Posibles coincidencias" container before the existing lists. No real
 * browser: the JS rendering itself is not exercised here.
 */
final class DocumentMatchCandidatesControllerTest extends WebTestCase
{
    use PurgesAccessRequestFixtures;

    private KernelBrowser $client;
    private User $user;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->user = $this->makeUser();
    }

    public function testStatusAndOrphanedExposeOrderedCandidatesWithReasons(): void
    {
        $best = $this->makeRequest('Contratos de alumbrado de El Algar', 'Contratos de alumbrado público de El Algar', 'Ayuntamiento de Cartagena', 'CTG 252/2026');
        $second = $this->makeRequest('Contratos de alumbrado de La Palma', 'Contratos de alumbrado de La Palma', 'Ayuntamiento de Cartagena', '252/2026');

        // Ambiguous reference (two complaints share 252/2026) → orphan with candidates.
        $doc = $this->processedDoc([
            'documentType' => DocumentType::ComplaintResolution,
            'referenceNumber' => '252/2026',
            'publicBodyName' => 'Ayuntamiento de Cartagena',
            'requestTitle' => 'Contratos alumbrado El Algar',
            'documentDate' => '2026-05-10',
        ]);

        $this->client->loginUser($this->user);
        $this->client->request('POST', '/documentos/status', [], [], ['CONTENT_TYPE' => 'application/json'], json_encode(['documentIds' => [(string) $doc->getId()]]));
        self::assertResponseIsSuccessful();
        $status = json_decode($this->client->getResponse()->getContent(), true);

        $row = $status['documents'][0];
        self::assertNull($row['accessRequest'], 'ambiguous → not linked');
        self::assertSame('ambiguous', $row['matchLevel']);
        self::assertCount(2, $row['candidates']);
        self::assertSame((string) $best->getId(), $row['candidates'][0]['requestId'], 'best score first');
        self::assertSame((string) $second->getId(), $row['candidates'][1]['requestId']);
        self::assertGreaterThan($row['candidates'][1]['score'], $row['candidates'][0]['score']);
        self::assertSame('referencia «252/2026» coincide', $row['candidates'][0]['reasons'][0]);
        self::assertSame(
            ['requestId', 'title', 'externalId', 'complaintReference', 'publicBodyName', 'sentAt', 'status', 'statusLabel', 'url', 'score', 'reasons'],
            array_keys($row['candidates'][0]),
        );
        self::assertSame('CTG 252/2026', $row['candidates'][0]['complaintReference']);

        $this->client->request('GET', '/documentos/orphaned');
        $orphaned = json_decode($this->client->getResponse()->getContent(), true);
        $mine = array_values(array_filter($orphaned['documents'], static fn ($d) => $d['id'] === (string) $doc->getId()));
        self::assertCount(1, $mine);
        self::assertSame($row['candidates'], $mine[0]['candidates']);
    }

    public function testKeywordMatchedPutsTheProposalFirst(): void
    {
        $target = $this->makeRequest('Contratos de alumbrado de El Algar', 'Contratos de alumbrado de El Algar', 'Ayuntamiento de Cartagena', null);
        $this->makeRequest('Fiestas patronales', 'Gasto en fiestas', 'Ayuntamiento de Murcia', null);

        // Medium content score → suggested: provisional link + verification modal.
        $doc = $this->processedDoc([
            'documentType' => DocumentType::Response,
            'publicBodyName' => 'Ayuntamiento de Cartagena',
            'summary' => 'Respuesta del ayuntamiento',
            'documentDate' => '2026-05-10',
        ]);
        self::assertSame(Document::MATCH_KEYWORDS, $doc->getMatchMethod(), json_encode($doc->getAiMetadata()['matching']));
        self::assertSame((string) $target->getId(), (string) $doc->getAccessRequest()->getId());

        $this->client->loginUser($this->user);
        $this->client->request('GET', '/documentos/keyword-matched');
        $data = json_decode($this->client->getResponse()->getContent(), true);
        $mine = array_values(array_filter($data['documents'], static fn ($d) => $d['id'] === (string) $doc->getId()))[0];

        self::assertSame((string) $target->getId(), $mine['proposal']['requestId']);
        self::assertContains('coincide organismo «Ayuntamiento de Cartagena»', $mine['proposal']['reasons']);
        self::assertNotNull($mine['proposal']['score']);
        foreach ($mine['candidates'] as $candidate) {
            self::assertNotSame($mine['proposal']['requestId'], $candidate['requestId'], 'proposal not repeated');
        }
    }

    public function testDashboardRendersCandidatesContainerBeforeLists(): void
    {
        $this->client->loginUser($this->user);
        $this->client->request('GET', '/panel');
        self::assertResponseIsSuccessful();
        $html = $this->client->getResponse()->getContent();

        $candidates = strpos($html, 'id="matchCandidates"');
        $suggested = strpos($html, 'id="suggestedRequests"');
        $all = strpos($html, 'id="allRequests"');
        self::assertNotFalse($candidates);
        self::assertTrue($candidates < $suggested && $suggested < $all);
    }

    // ── fixtures ──

    /**
     * A processed document as the single handler leaves it: decide() +
     * audit stored in aiMetadata['matching'] + link when the level links.
     *
     * @param array<string, mixed> $analysis
     */
    private function processedDoc(array $analysis): Document
    {
        $em = static::getContainer()->get('doctrine')->getManager();
        $matcher = static::getContainer()->get(AccessRequestMatcher::class);

        $doc = new Document();
        $doc->setOriginalFilename('resolucion.pdf');
        $doc->setStoredFilename('test/' . bin2hex(random_bytes(6)) . '.pdf');
        $doc->setMimeType('application/pdf');
        $doc->setFileSize(1000);
        $doc->setUploadedBy($this->user);
        $doc->setType($analysis['documentType']);
        $doc->setProcessed(true);

        $decision = $matcher->decide($this->user, $doc, $analysis);
        $doc->setAiMetadata($analysis + ['matching' => $decision->toAudit()]);
        if ($decision->links()) {
            $doc->setAccessRequest($decision->request);
            $doc->setMatchMethod($decision->matchMethod());
        }
        $em->persist($doc);
        $em->flush();

        return $doc;
    }

    private function makeRequest(string $title, string $description, string $body, ?string $complaintRef): AccessRequest
    {
        $em = static::getContainer()->get('doctrine')->getManager();
        $publicBody = new PublicBody();
        $publicBody->setName($body);
        $em->persist($publicBody);
        $this->trackFixtureBody($publicBody->getId()->toRfc4122());

        $law = new ApplicableLaw();
        $law->setName('Ley 19/2013');
        $law->setShortCode('LTBG');
        $em->persist($law);
        $this->trackFixtureLaw($law->getId()->toRfc4122());

        $request = new AccessRequest();
        $request->setUser($this->user);
        $request->setPublicBody($publicBody);
        $request->setApplicableLaw($law);
        $request->setTitle($title);
        $request->setDescription($description);
        $request->setStatus(AccessRequest::STATUS_PROCESSING);
        $request->setSentAt(new \DateTimeImmutable('2026-01-15'));
        if ($complaintRef !== null) {
            $complaint = new AccessRequestComplaint();
            $complaint->setAccessRequest($request);
            $complaint->setStatus(AccessRequestComplaint::STATUS_RECLAIMED);
            $complaint->setExternalId($complaintRef);
            $request->setComplaint($complaint);
            $em->persist($complaint);
        }
        $em->persist($request);
        $em->flush();
        $this->trackFixtureRequest($request->getId()->toRfc4122());

        return $request;
    }

    private function makeUser(): User
    {
        $em = static::getContainer()->get('doctrine')->getManager();
        $user = new User();
        $user->setEmail('docmatch+' . bin2hex(random_bytes(4)) . '@example.com');
        $user->setPassword('x');
        $user->setFirstName('Test');
        $user->setLastName('User');
        $em->persist($user);
        $em->flush();
        $this->trackFixtureUser($user->getId()->toRfc4122());

        return $user;
    }
}
