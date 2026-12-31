<?php

declare(strict_types=1);

namespace App\Tests\Command;

use App\Entity\AccessRequest;
use App\Entity\AccessRequestComplaint;
use App\Entity\ApplicableLaw;
use App\Entity\Document;
use App\Entity\PublicBody;
use App\Entity\User;
use App\Enum\DocumentType;
use App\Tests\Support\PurgesAccessRequestFixtures;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * app:rematch-orphaned-documents against postgres_test: dry-run by default
 * (reports the level, writes nothing), --apply links a reference match and
 * feeds back the complaint reference.
 */
final class RematchOrphanedDocumentsCommandTest extends KernelTestCase
{
    use PurgesAccessRequestFixtures;

    public function testDryRunByDefaultThenApply(): void
    {
        self::bootKernel();
        $em = static::getContainer()->get('doctrine')->getManager();

        $user = new User();
        $user->setEmail('rematch+' . bin2hex(random_bytes(4)) . '@example.com');
        $user->setPassword('x');
        $user->setFirstName('T');
        $user->setLastName('U');
        $em->persist($user);
        $body = new PublicBody();
        $body->setName('Organismo');
        $em->persist($body);
        $law = new ApplicableLaw();
        $law->setName('Ley');
        $law->setShortCode('L');
        $em->persist($law);
        $request = new AccessRequest();
        $request->setUser($user);
        $request->setPublicBody($body);
        $request->setApplicableLaw($law);
        $request->setTitle('Solicitud REGAGE');
        $request->setDescription('x');
        $request->setStatus(AccessRequest::STATUS_PROCESSING);
        $request->setSentAt(new \DateTimeImmutable('2026-01-15'));
        $request->setExternalId('REGAGE26e00070208946');
        $complaint = new AccessRequestComplaint();
        $complaint->setAccessRequest($request);
        $complaint->setStatus(AccessRequestComplaint::STATUS_RECLAIMED);
        $request->setComplaint($complaint);
        $em->persist($complaint);
        $em->persist($request);

        $doc = new Document();
        $doc->setOriginalFilename('888_2026 CTPD.pdf');
        $doc->setStoredFilename('test/' . bin2hex(random_bytes(6)) . '.pdf');
        $doc->setMimeType('application/pdf');
        $doc->setFileSize(10);
        $doc->setUploadedBy($user);
        $doc->setType(DocumentType::ComplaintProcessingStart);
        $doc->setProcessed(true);
        $doc->setAiMetadata(['referenceNumber' => 'regage26E00070208946', 'complaintReference' => '888/2026 CTPD']);
        $em->persist($doc);
        $em->flush();
        $this->trackFixtureUser($user->getId()->toRfc4122());
        $this->trackFixtureBody($body->getId()->toRfc4122());
        $this->trackFixtureLaw($law->getId()->toRfc4122());
        $this->trackFixtureRequest($request->getId()->toRfc4122());

        $tester = new CommandTester((new Application(self::$kernel))->find('app:rematch-orphaned-documents'));

        $tester->execute(['--user' => $user->getEmail()]);
        $tester->assertCommandIsSuccessful();
        $out = $tester->getDisplay();
        self::assertStringContainsString('Dry-run (default)', $out);
        self::assertStringContainsString('reference', $out);
        $em->clear();
        self::assertNull($em->getRepository(Document::class)->find($doc->getId())->getAccessRequest(), 'dry-run writes nothing');

        $tester->execute(['--user' => $user->getEmail(), '--apply' => true]);
        $tester->assertCommandIsSuccessful();
        $em->clear();
        $fresh = $em->getRepository(Document::class)->find($doc->getId());
        self::assertSame((string) $request->getId(), (string) $fresh->getAccessRequest()?->getId());
        self::assertSame(Document::MATCH_REFERENCE, $fresh->getMatchMethod());
        self::assertSame('reference', $fresh->getAiMetadata()['matching']['level']);
        self::assertSame('recorded', $fresh->getAiMetadata()['matching']['complaintReference']['status']);
        self::assertSame('CTPD 888/2026', $em->getRepository(AccessRequest::class)->find($request->getId())->getComplaint()->getExternalId());
    }
}
