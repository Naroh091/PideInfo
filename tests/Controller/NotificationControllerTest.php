<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\AccessRequest;
use App\Entity\ApplicableLaw;
use App\Entity\PublicBody;
use App\Entity\User;
use App\Entity\UserNotification;
use App\Repository\UserNotificationRepository;
use App\Tests\Support\PurgesAccessRequestFixtures;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Grouped /notificaciones inbox (read-only grouping): cards per request +
 * chained 1 h window, agent batch fusion, totals/pagination over groups,
 * badge untouched.
 */
final class NotificationControllerTest extends WebTestCase
{
    use PurgesAccessRequestFixtures;

    public function testInboxShowsGroupsCountsAndIndividualMessages(): void
    {
        $client = static::createClient();
        $user = $this->makeUser();
        $ar = $this->makeRequest($user, 'Expediente agrupado');
        $other = $this->makeRequest($user, 'Expediente suelto');

        // Group 1: agent batch of 3 + 3 imports + status change (prod pattern).
        $this->notify($user, $ar, UserNotification::TYPE_AGENT_DOCUMENT_DOWNLOADED, '3 documentos importados automáticamente por el agente', '2026-12-28 13:04:00', ['filenames' => ['a.pdf', 'b.pdf', 'c.pdf'], 'count' => 3]);
        $this->notify($user, $ar, UserNotification::TYPE_DOCUMENT_IMPORTED, 'Añadido el documento a.pdf', '2026-12-28 13:05:01', ['filename' => 'a.pdf']);
        $this->notify($user, $ar, UserNotification::TYPE_DOCUMENT_IMPORTED, 'Añadido el documento b.pdf', '2026-12-28 13:05:02', ['filename' => 'b.pdf']);
        $this->notify($user, $ar, UserNotification::TYPE_DOCUMENT_IMPORTED, 'Añadido el documento c.pdf', '2026-12-28 13:05:03', ['filename' => 'c.pdf']);
        $this->notify($user, $ar, UserNotification::TYPE_STATUS_CHANGED, 'Acuse de recibo recibido', '2026-12-28 13:05:04', ['fromStatus' => 'sent', 'toStatus' => 'processing']);
        // Group 2: same request, 3 h later → separate single row.
        $this->notify($user, $ar, UserNotification::TYPE_STATUS_CHANGED, 'Silencio administrativo', '2026-12-28 16:30:00', ['fromStatus' => 'processing', 'toStatus' => 'delayed']);
        // Group 3: another request, single.
        $this->notify($user, $other, UserNotification::TYPE_REQUEST_CREATED, 'Nueva solicitud añadida', '2026-12-28 12:00:00');
        // Groups 4+5: no request, never merged.
        $this->notify($user, null, UserNotification::TYPE_NOTIFICATION_ACCEPTED, 'Notificación aceptada uno', '2026-12-28 11:00:00');
        $this->notify($user, null, UserNotification::TYPE_NOTIFICATION_ACCEPTED, 'Notificación aceptada dos', '2026-12-28 11:01:00');

        $client->loginUser($user);
        $crawler = $client->request('GET', '/notificaciones');
        self::assertResponseIsSuccessful();

        self::assertSame('5 grupos · 9 notificaciones', $this->squash($crawler->filter('[data-inbox-totals]')->text()));

        $cards = $crawler->filter('details[data-notification-group]');
        self::assertCount(1, $cards, 'only the multi-event group collapses');
        $card = $cards->first();
        $summary = $this->squash($card->filter('summary')->text());
        self::assertStringContainsString('Expediente agrupado', $summary);
        self::assertStringContainsString('2 eventos (5 avisos)', $summary);
        self::assertStringContainsString('28/12/2026 13:04–13:05', $summary);
        // Fused batch counted once: no "Documentos importados" pill.
        $pills = $card->filter('[data-group-type-counts] span')->each(fn ($s) => $this->squash($s->text()));
        self::assertSame(['Documentación importada · 1', 'Cambios de estado · 1'], $pills);
        self::assertSame('3 documentos importados por el agente · 3 analizados', $this->squash($card->filter('[data-agent-batch]')->text()));
        self::assertStringContainsString('Enviada', $summary);
        self::assertStringContainsString('En trámite', $summary);

        // Detail keeps every row as-is, each linking to its read route.
        $detail = $card->filter('[data-group-detail] a.dash-timeline-item');
        self::assertCount(5, $detail);
        $detailText = $this->squash($card->filter('[data-group-detail]')->text());
        foreach (['Añadido el documento a.pdf', 'Añadido el documento b.pdf', 'Añadido el documento c.pdf', 'Acuse de recibo recibido', '3 documentos importados automáticamente por el agente'] as $msg) {
            self::assertStringContainsString($msg, $detailText);
        }
        self::assertSame(3, substr_count($detailText, 'analizado'));
        self::assertMatchesRegularExpression('#^/notificaciones/[0-9a-f-]{36}/leer$#', $detail->first()->attr('href'));

        // Singles keep the old row; order by latest event desc.
        $topLevel = $crawler->filter('.dash-timeline > a.dash-timeline-item, .dash-timeline > details');
        self::assertCount(5, $topLevel);
        self::assertStringContainsString('Silencio administrativo', $topLevel->eq(0)->text());
        self::assertSame('details', $topLevel->eq(1)->nodeName());
        self::assertStringContainsString('Nueva solicitud añadida', $topLevel->eq(2)->text());
        self::assertStringContainsString('Notificación aceptada dos', $topLevel->eq(3)->text());
        self::assertStringContainsString('Notificación aceptada uno', $topLevel->eq(4)->text());
    }

    public function testSingleTypeFilterGroupsOnlyThatTypeAndDoesNotFuse(): void
    {
        $client = static::createClient();
        $user = $this->makeUser();
        $ar = $this->makeRequest($user, 'Expediente filtrado');
        $this->notify($user, $ar, UserNotification::TYPE_AGENT_DOCUMENT_DOWNLOADED, 'Documentación importada automáticamente: a.pdf', '2026-12-28 13:34:05', ['filenames' => ['a.pdf'], 'count' => 1]);
        $this->notify($user, $ar, UserNotification::TYPE_DOCUMENT_IMPORTED, 'Añadido el documento a.pdf', '2026-12-28 13:34:55', ['filename' => 'a.pdf']);
        $this->notify($user, $ar, UserNotification::TYPE_DOCUMENT_IMPORTED, 'Añadido el documento b.pdf', '2026-12-28 13:36:00', ['filename' => 'b.pdf']);

        $client->loginUser($user);
        $crawler = $client->request('GET', '/notificaciones?type='.UserNotification::TYPE_DOCUMENT_IMPORTED);
        self::assertResponseIsSuccessful();

        self::assertSame('1 grupo · 2 notificaciones', $this->squash($crawler->filter('[data-inbox-totals]')->text()));
        $card = $crawler->filter('details[data-notification-group]');
        self::assertCount(1, $card);
        self::assertStringContainsString('2 eventos', $card->filter('summary')->text());
        self::assertStringNotContainsString('avisos', $card->filter('summary')->text());
        self::assertCount(0, $card->filter('[data-agent-batch]'));
        self::assertSame(['Documentos importados · 2'], $card->filter('[data-group-type-counts] span')->each(fn ($s) => $this->squash($s->text())));
        self::assertStringNotContainsString('analizado', $card->filter('[data-group-detail]')->text());
    }

    public function testPaginationCountsGroups(): void
    {
        $client = static::createClient();
        $user = $this->makeUser();
        $ar = $this->makeRequest($user, 'Expediente largo');
        // 25 groups of 2 notifications each (2 h between groups) = 50 rows.
        $base = new \DateTimeImmutable('2026-12-01 08:00:00');
        for ($i = 0; $i < 25; ++$i) {
            $start = $base->modify('+'.($i * 2).' hours');
            $this->notify($user, $ar, UserNotification::TYPE_STATUS_CHANGED, 'Evento '.$i.'a', $start->format('Y-m-d H:i:s'));
            $this->notify($user, $ar, UserNotification::TYPE_STATUS_CHANGED, 'Evento '.$i.'b', $start->modify('+5 minutes')->format('Y-m-d H:i:s'));
        }

        $client->loginUser($user);
        $crawler = $client->request('GET', '/notificaciones');
        self::assertSame('25 grupos · 50 notificaciones', $this->squash($crawler->filter('[data-inbox-totals]')->text()));
        self::assertCount(20, $crawler->filter('details[data-notification-group]'));
        self::assertStringContainsString('Evento 24b', $crawler->filter('details[data-notification-group]')->first()->text());

        $crawler = $client->request('GET', '/notificaciones?page=2');
        self::assertCount(5, $crawler->filter('details[data-notification-group]'));
        self::assertStringContainsString('Evento 0a', $crawler->filter('details[data-notification-group]')->last()->text());
    }

    public function testBadgeStillCountsEventsAndReadRouteWorks(): void
    {
        $client = static::createClient();
        $user = $this->makeUser();
        $ar = $this->makeRequest($user, 'Expediente badge');
        $first = $this->notify($user, $ar, UserNotification::TYPE_STATUS_CHANGED, 'Uno', '2026-12-28 10:00:00');
        $this->notify($user, $ar, UserNotification::TYPE_STATUS_CHANGED, 'Dos', '2026-12-28 10:10:00');
        $this->notify($user, $ar, UserNotification::TYPE_STATUS_CHANGED, 'Tres', '2026-12-28 10:20:00');

        /** @var UserNotificationRepository $repo */
        $repo = static::getContainer()->get(UserNotificationRepository::class);
        self::assertSame(3, $repo->countUnreadByUser($user), 'badge counts events, not groups');

        $client->loginUser($user);
        $crawler = $client->request('GET', '/notificaciones');
        self::assertStringContainsString('3 sin leer', $crawler->filter('details[data-notification-group] summary')->text());

        $client->request('GET', '/notificaciones/'.$first->getId()->toRfc4122().'/leer');
        self::assertResponseRedirects('/solicitudes/'.$ar->getId()->toRfc4122());
        self::assertSame(2, $repo->countUnreadByUser($user));

        $crawler = $client->request('GET', '/notificaciones');
        self::assertStringContainsString('2 sin leer', $crawler->filter('details[data-notification-group] summary')->text());
    }

    // ── helpers ──

    private function squash(string $text): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $text));
    }

    /** @param array<string, mixed> $metadata */
    private function notify(User $user, ?AccessRequest $ar, string $type, string $message, string $at, array $metadata = []): UserNotification
    {
        $em = static::getContainer()->get('doctrine')->getManager();
        $n = new UserNotification();
        $n->setUser($user);
        $n->setAccessRequest($ar);
        $n->setType($type);
        $n->setMessage($message);
        if ($metadata !== []) {
            $n->setMetadata($metadata);
        }
        (new \ReflectionProperty(UserNotification::class, 'createdAt'))->setValue($n, new \DateTimeImmutable($at));
        $em->persist($n);
        $em->flush();

        return $n;
    }

    private function makeRequest(User $owner, string $title): AccessRequest
    {
        $em = static::getContainer()->get('doctrine')->getManager();

        $body = new PublicBody();
        $body->setName('Ayuntamiento de Prueba');
        $em->persist($body);
        $this->trackFixtureBody($body->getId()->toRfc4122());

        $law = new ApplicableLaw();
        $law->setName('Ley 19/2013 de transparencia');
        $law->setShortCode('LTBG');
        $em->persist($law);
        $this->trackFixtureLaw($law->getId()->toRfc4122());

        $request = new AccessRequest();
        $request->setUser($owner);
        $request->setPublicBody($body);
        $request->setApplicableLaw($law);
        $request->setTitle($title);
        $request->setDescription('Fixture');
        $request->setStatus(AccessRequest::STATUS_PROCESSING);
        $em->persist($request);
        $em->flush();
        $this->trackFixtureRequest($request->getId()->toRfc4122());

        return $request;
    }

    private function makeUser(): User
    {
        $em = static::getContainer()->get('doctrine')->getManager();
        $user = new User();
        $user->setEmail('notif+'.bin2hex(random_bytes(4)).'@example.com');
        $user->setPassword('x');
        $user->setFirstName('Test');
        $user->setLastName('User');
        $em->persist($user);
        $em->flush();
        $this->trackFixtureUser($user->getId()->toRfc4122());

        return $user;
    }
}
