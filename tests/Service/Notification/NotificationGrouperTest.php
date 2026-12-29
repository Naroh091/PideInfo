<?php

declare(strict_types=1);

namespace App\Tests\Service\Notification;

use App\Entity\AccessRequest;
use App\Entity\UserNotification;
use App\Service\Notification\NotificationGroup;
use App\Service\Notification\NotificationGrouper;
use PHPUnit\Framework\TestCase;

final class NotificationGrouperTest extends TestCase
{
    private NotificationGrouper $grouper;

    protected function setUp(): void
    {
        $this->grouper = new NotificationGrouper();
    }

    // ── Rule 1: chained window ──

    public function testEventsThirtyMinutesApartJoinAndChain(): void
    {
        $ar = $this->request('A');
        // 10:00, 10:30, 11:00, 11:30: each ≤1 h from the previous → one group,
        // even though first→last spans 1 h 30 (chained, not fixed).
        $groups = $this->grouper->group([
            $this->n($ar, UserNotification::TYPE_STATUS_CHANGED, '2026-12-28 10:00'),
            $this->n($ar, UserNotification::TYPE_DOCUMENT_IMPORTED, '2026-12-28 10:30'),
            $this->n($ar, UserNotification::TYPE_DOCUMENT_IMPORTED, '2026-12-28 11:00'),
            $this->n($ar, UserNotification::TYPE_STATUS_CHANGED, '2026-12-28 11:30'),
        ]);

        self::assertCount(1, $groups);
        self::assertSame(4, $groups[0]->getNotificationCount());
        self::assertSame('2026-12-28 10:00', $groups[0]->getFirstAt()->format('Y-m-d H:i'));
        self::assertSame('2026-12-28 11:30', $groups[0]->getLastAt()->format('Y-m-d H:i'));
    }

    public function testExactlyOneHourStillJoins(): void
    {
        $ar = $this->request('A');
        $groups = $this->grouper->group([
            $this->n($ar, UserNotification::TYPE_STATUS_CHANGED, '2026-12-28 10:00:00'),
            $this->n($ar, UserNotification::TYPE_STATUS_CHANGED, '2026-12-28 11:00:00'),
        ]);

        self::assertCount(1, $groups);
    }

    public function testTwoHourGapSplits(): void
    {
        $ar = $this->request('A');
        $groups = $this->grouper->group([
            $this->n($ar, UserNotification::TYPE_STATUS_CHANGED, '2026-12-28 10:00'),
            $this->n($ar, UserNotification::TYPE_STATUS_CHANGED, '2026-12-28 10:20'),
            $this->n($ar, UserNotification::TYPE_STATUS_CHANGED, '2026-12-28 12:20'),
        ]);

        self::assertCount(2, $groups);
        // Newest first.
        self::assertTrue($groups[0]->isSingle());
        self::assertSame(2, $groups[1]->getNotificationCount());
    }

    public function testDifferentRequestsNeverMergeAndInterleavingDoesNotBreakAGroup(): void
    {
        $a = $this->request('A');
        $b = $this->request('B');
        $groups = $this->grouper->group([
            $this->n($a, UserNotification::TYPE_STATUS_CHANGED, '2026-12-28 10:00'),
            $this->n($b, UserNotification::TYPE_STATUS_CHANGED, '2026-12-28 10:10'),
            $this->n($a, UserNotification::TYPE_STATUS_CHANGED, '2026-12-28 10:20'),
        ]);

        self::assertCount(2, $groups);
        self::assertSame($a, $groups[0]->getAccessRequest());
        self::assertSame(2, $groups[0]->getNotificationCount());
        self::assertSame($b, $groups[1]->getAccessRequest());
    }

    public function testInputOrderIsIrrelevant(): void
    {
        $ar = $this->request('A');
        $groups = $this->grouper->group([
            $this->n($ar, UserNotification::TYPE_STATUS_CHANGED, '2026-12-28 10:30'),
            $this->n($ar, UserNotification::TYPE_STATUS_CHANGED, '2026-12-28 10:00'),
        ]);

        self::assertCount(1, $groups);
        self::assertSame('2026-12-28 10:00', $groups[0]->getFirstAt()->format('Y-m-d H:i'));
    }

    // ── Rule 2: no request ──

    public function testNotificationsWithoutRequestAreNeverMerged(): void
    {
        $groups = $this->grouper->group([
            $this->n(null, UserNotification::TYPE_NOTIFICATION_ACCEPTED, '2026-12-28 10:00'),
            $this->n(null, UserNotification::TYPE_NOTIFICATION_ACCEPTED, '2026-12-28 10:01'),
            $this->n(null, UserNotification::TYPE_AGENT_DOCUMENT_DOWNLOADED, '2026-12-28 10:02', ['filenames' => ['a.pdf']]),
        ]);

        self::assertCount(3, $groups);
        foreach ($groups as $group) {
            self::assertTrue($group->isSingle());
            self::assertNull($group->getAccessRequest());
        }
    }

    // ── Rule 5: single group untouched ──

    public function testSingleNotificationGroupKeepsTheRow(): void
    {
        $ar = $this->request('A');
        $only = $this->n($ar, UserNotification::TYPE_REQUEST_CREATED, '2026-12-28 10:00');
        $groups = $this->grouper->group([$only]);

        self::assertCount(1, $groups);
        self::assertTrue($groups[0]->isSingle());
        self::assertSame($only, $groups[0]->getFirst());
        self::assertSame(1, $groups[0]->getEventCount());
    }

    // ── Rule 7: ordering ──

    public function testGroupsOrderedByLatestEventDescending(): void
    {
        $a = $this->request('A');
        $b = $this->request('B');
        // A starts first but its last event (12:50) is newer than B's (12:00).
        $groups = $this->grouper->group([
            $this->n($a, UserNotification::TYPE_STATUS_CHANGED, '2026-12-28 11:00'),
            $this->n($b, UserNotification::TYPE_STATUS_CHANGED, '2026-12-28 12:00'),
            $this->n($a, UserNotification::TYPE_STATUS_CHANGED, '2026-12-28 11:50'),
            $this->n($a, UserNotification::TYPE_STATUS_CHANGED, '2026-12-28 12:50'),
            $this->n(null, UserNotification::TYPE_NOTIFICATION_ACCEPTED, '2026-12-28 12:30'),
        ]);

        self::assertSame(['A', null, 'B'], array_map(
            static fn (NotificationGroup $g) => $g->getAccessRequest()?->getTitle(),
            $groups,
        ));
    }

    // ── Rule 3: summary ──

    public function testTransitionUsesFirstFromStatusAndLastToStatus(): void
    {
        $ar = $this->request('A');
        $groups = $this->grouper->group([
            $this->n($ar, UserNotification::TYPE_DOCUMENT_IMPORTED, '2026-12-28 10:00', ['filename' => 'x.pdf']),
            $this->n($ar, UserNotification::TYPE_STATUS_CHANGED, '2026-12-28 10:01', ['fromStatus' => 'sent', 'toStatus' => 'processing']),
            $this->n($ar, UserNotification::TYPE_COMPLAINT_FILED, '2026-12-28 10:02', ['fromStatus' => 'delayed', 'toStatus' => 'reclaimed']),
            $this->n($ar, UserNotification::TYPE_DOCUMENT_IMPORTED, '2026-12-28 10:03', ['filename' => 'y.pdf']),
        ]);

        self::assertSame('sent', $groups[0]->getFromStatus());
        self::assertSame('reclaimed', $groups[0]->getToStatus());
    }

    public function testNoTransitionWithoutStatusEvents(): void
    {
        $ar = $this->request('A');
        $groups = $this->grouper->group([
            $this->n($ar, UserNotification::TYPE_DOCUMENT_IMPORTED, '2026-12-28 10:00', ['filename' => 'x.pdf']),
            $this->n($ar, UserNotification::TYPE_DOCUMENT_IMPORTED, '2026-12-28 10:01', ['filename' => 'y.pdf']),
        ]);

        self::assertNull($groups[0]->getFromStatus());
        self::assertNull($groups[0]->getToStatus());
    }

    public function testTypeCountsAndUnread(): void
    {
        $ar = $this->request('A');
        $read = $this->n($ar, UserNotification::TYPE_STATUS_CHANGED, '2026-12-28 10:00', ['fromStatus' => 'sent', 'toStatus' => 'processing']);
        $read->markAsRead();
        $groups = $this->grouper->group([
            $read,
            $this->n($ar, UserNotification::TYPE_DOCUMENT_IMPORTED, '2026-12-28 10:01', ['filename' => 'a.pdf']),
            $this->n($ar, UserNotification::TYPE_DOCUMENT_IMPORTED, '2026-12-28 10:02', ['filename' => 'b.pdf']),
        ]);

        self::assertSame([
            UserNotification::TYPE_STATUS_CHANGED => 1,
            UserNotification::TYPE_DOCUMENT_IMPORTED => 2,
        ], $groups[0]->getTypeCounts());
        self::assertSame(3, $groups[0]->getEventCount());
        self::assertTrue($groups[0]->hasUnread());
        self::assertSame(2, $groups[0]->getUnreadCount());
    }

    public function testFullyReadGroupHasNoUnreadIndicator(): void
    {
        $ar = $this->request('A');
        $a = $this->n($ar, UserNotification::TYPE_STATUS_CHANGED, '2026-12-28 10:00');
        $b = $this->n($ar, UserNotification::TYPE_STATUS_CHANGED, '2026-12-28 10:05');
        $a->markAsRead();
        $b->markAsRead();

        self::assertFalse($this->grouper->group([$a, $b])[0]->hasUnread());
    }

    public function testDetailIsNewestFirstAndKeepsEveryRow(): void
    {
        $ar = $this->request('A');
        $first = $this->n($ar, UserNotification::TYPE_STATUS_CHANGED, '2026-12-28 10:00');
        $second = $this->n($ar, UserNotification::TYPE_STATUS_CHANGED, '2026-12-28 10:05');
        $groups = $this->grouper->group([$first, $second]);

        self::assertSame([$second, $first], $groups[0]->getNotifications());
    }

    // ── Rule 6: type filter (the caller passes only that type) ──

    public function testFilteredInputGroupsOnlyThatType(): void
    {
        $ar = $this->request('A');
        $all = [
            $this->n($ar, UserNotification::TYPE_STATUS_CHANGED, '2026-12-28 10:00'),
            $this->n($ar, UserNotification::TYPE_DOCUMENT_IMPORTED, '2026-12-28 10:40', ['filename' => 'a.pdf']),
            $this->n($ar, UserNotification::TYPE_STATUS_CHANGED, '2026-12-28 11:20'),
        ];
        // Unfiltered: chained via the 10:40 import → 1 group.
        self::assertCount(1, $this->grouper->group($all));

        // Filtered by status_changed: the 10:40 bridge is gone, 1 h 20 gap → 2 groups,
        // and no group promises a document_imported.
        $filtered = array_values(array_filter($all, static fn (UserNotification $n) => $n->getType() === UserNotification::TYPE_STATUS_CHANGED));
        $groups = $this->grouper->group($filtered, fuseAgentBatches: false);
        self::assertCount(2, $groups);
        foreach ($groups as $group) {
            self::assertSame([UserNotification::TYPE_STATUS_CHANGED], array_keys($group->getTypeCounts()));
        }
    }

    // ── Rule 8: agent download + import fusion ──

    public function testAgentBatchWithAllImportsCountsOnce(): void
    {
        $ar = $this->request('A');
        $download = $this->n($ar, UserNotification::TYPE_AGENT_DOCUMENT_DOWNLOADED, '2026-12-28 13:04:00', ['filenames' => ['a.pdf', 'b.pdf', 'c.pdf'], 'count' => 3]);
        $imports = [
            $this->n($ar, UserNotification::TYPE_DOCUMENT_IMPORTED, '2026-12-28 13:05:01', ['filename' => 'a.pdf']),
            $this->n($ar, UserNotification::TYPE_DOCUMENT_IMPORTED, '2026-12-28 13:05:02', ['filename' => 'b.pdf']),
            $this->n($ar, UserNotification::TYPE_DOCUMENT_IMPORTED, '2026-12-28 13:05:03', ['filename' => 'c.pdf']),
        ];
        $groups = $this->grouper->group([$download, ...$imports]);

        self::assertCount(1, $groups);
        $group = $groups[0];
        self::assertSame(4, $group->getNotificationCount(), 'detail keeps both legs');
        self::assertCount(4, $group->getNotifications());
        self::assertSame(1, $group->getEventCount(), 'one logical batch');
        self::assertSame([UserNotification::TYPE_AGENT_DOCUMENT_DOWNLOADED => 1], $group->getTypeCounts());

        $batches = $group->getAgentBatches();
        self::assertCount(1, $batches);
        self::assertSame($download, $batches[0]->getDownload());
        self::assertSame(3, $batches[0]->getDocumentCount());
        self::assertSame(3, $batches[0]->getAnalyzedCount());
        foreach ($imports as $import) {
            self::assertTrue($group->isAbsorbed($import));
        }
        self::assertFalse($group->isAbsorbed($download));
    }

    public function testRealSingleFileCaseFiftySecondsApart(): void
    {
        $ar = $this->request('A');
        $groups = $this->grouper->group([
            $this->n($ar, UserNotification::TYPE_AGENT_DOCUMENT_DOWNLOADED, '2026-12-28 13:34:05', ['filenames' => ['Tramite de audiencia.pdf'], 'count' => 1]),
            $this->n($ar, UserNotification::TYPE_DOCUMENT_IMPORTED, '2026-12-28 13:34:55', ['filename' => 'Tramite de audiencia.pdf']),
        ]);

        self::assertSame(1, $groups[0]->getEventCount());
        self::assertSame(2, $groups[0]->getNotificationCount());
    }

    public function testPartialBatchKeepsWhatWasAnalyzed(): void
    {
        $ar = $this->request('A');
        $groups = $this->grouper->group([
            $this->n($ar, UserNotification::TYPE_AGENT_DOCUMENT_DOWNLOADED, '2026-12-28 13:04', ['filenames' => ['a.pdf', 'b.pdf']]),
            $this->n($ar, UserNotification::TYPE_DOCUMENT_IMPORTED, '2026-12-28 13:05', ['filename' => 'a.pdf']),
        ]);

        $batch = $groups[0]->getAgentBatches()[0];
        self::assertSame(2, $batch->getDocumentCount());
        self::assertSame(1, $batch->getAnalyzedCount(), 'no import is invented for b.pdf');
        self::assertSame(1, $groups[0]->getEventCount());
    }

    public function testImportWithoutPriorDownloadIsNotFused(): void
    {
        $ar = $this->request('A');
        // The import happens BEFORE the agent notice: not "posterior", no fusion.
        $import = $this->n($ar, UserNotification::TYPE_DOCUMENT_IMPORTED, '2026-12-28 13:00', ['filename' => 'a.pdf']);
        $groups = $this->grouper->group([
            $import,
            $this->n($ar, UserNotification::TYPE_AGENT_DOCUMENT_DOWNLOADED, '2026-12-28 13:04', ['filenames' => ['a.pdf']]),
        ]);

        self::assertFalse($groups[0]->isAbsorbed($import));
        self::assertSame(2, $groups[0]->getEventCount());
        self::assertSame(0, $groups[0]->getAgentBatches()[0]->getAnalyzedCount());
    }

    public function testImportOnlyGroupHasNoBatch(): void
    {
        $ar = $this->request('A');
        $groups = $this->grouper->group([
            $this->n($ar, UserNotification::TYPE_DOCUMENT_IMPORTED, '2026-12-28 13:00', ['filename' => 'a.pdf']),
            $this->n($ar, UserNotification::TYPE_DOCUMENT_IMPORTED, '2026-12-28 13:01', ['filename' => 'b.pdf']),
        ]);

        self::assertSame([], $groups[0]->getAgentBatches());
        self::assertSame(2, $groups[0]->getEventCount());
    }

    public function testUnmatchedFilenameIsNotFused(): void
    {
        $ar = $this->request('A');
        $other = $this->n($ar, UserNotification::TYPE_DOCUMENT_IMPORTED, '2026-12-28 13:05', ['filename' => 'manual-upload.pdf']);
        $groups = $this->grouper->group([
            $this->n($ar, UserNotification::TYPE_AGENT_DOCUMENT_DOWNLOADED, '2026-12-28 13:04', ['filenames' => ['a.pdf']]),
            $other,
        ]);

        self::assertFalse($groups[0]->isAbsorbed($other));
        self::assertSame(2, $groups[0]->getEventCount());
        self::assertSame([
            UserNotification::TYPE_AGENT_DOCUMENT_DOWNLOADED => 1,
            UserNotification::TYPE_DOCUMENT_IMPORTED => 1,
        ], $groups[0]->getTypeCounts());
    }

    public function testImportOutsideWindowFromDownloadIsNotFused(): void
    {
        $ar = $this->request('A');
        // Chained through a status change the import stays in the group, but it
        // is 1 h 30 after the agent notice → not part of the batch.
        $late = $this->n($ar, UserNotification::TYPE_DOCUMENT_IMPORTED, '2026-12-28 14:34', ['filename' => 'a.pdf']);
        $groups = $this->grouper->group([
            $this->n($ar, UserNotification::TYPE_AGENT_DOCUMENT_DOWNLOADED, '2026-12-28 13:04', ['filenames' => ['a.pdf']]),
            $this->n($ar, UserNotification::TYPE_STATUS_CHANGED, '2026-12-28 13:50'),
            $late,
        ]);

        self::assertCount(1, $groups);
        self::assertFalse($groups[0]->isAbsorbed($late));
    }

    public function testSameFilenameIsPairedOnlyOnce(): void
    {
        $ar = $this->request('A');
        $first = $this->n($ar, UserNotification::TYPE_DOCUMENT_IMPORTED, '2026-12-28 13:05', ['filename' => 'a.pdf']);
        $second = $this->n($ar, UserNotification::TYPE_DOCUMENT_IMPORTED, '2026-12-28 13:06', ['filename' => 'a.pdf']);
        $groups = $this->grouper->group([
            $this->n($ar, UserNotification::TYPE_AGENT_DOCUMENT_DOWNLOADED, '2026-12-28 13:04', ['filenames' => ['a.pdf']]),
            $first,
            $second,
        ]);

        self::assertTrue($groups[0]->isAbsorbed($first));
        self::assertFalse($groups[0]->isAbsorbed($second));
        self::assertSame(2, $groups[0]->getEventCount());
    }

    public function testTwoBatchesInOneGroupEachKeepTheirImports(): void
    {
        $ar = $this->request('A');
        $groups = $this->grouper->group([
            $this->n($ar, UserNotification::TYPE_AGENT_DOCUMENT_DOWNLOADED, '2026-12-28 13:00', ['filenames' => ['a.pdf']]),
            $this->n($ar, UserNotification::TYPE_DOCUMENT_IMPORTED, '2026-12-28 13:01', ['filename' => 'a.pdf']),
            $this->n($ar, UserNotification::TYPE_AGENT_DOCUMENT_DOWNLOADED, '2026-12-28 13:30', ['filenames' => ['b.pdf', 'c.pdf']]),
            $this->n($ar, UserNotification::TYPE_DOCUMENT_IMPORTED, '2026-12-28 13:31', ['filename' => 'b.pdf']),
            $this->n($ar, UserNotification::TYPE_DOCUMENT_IMPORTED, '2026-12-28 13:31', ['filename' => 'c.pdf']),
        ]);

        self::assertSame(2, $groups[0]->getEventCount());
        self::assertSame([UserNotification::TYPE_AGENT_DOCUMENT_DOWNLOADED => 2], $groups[0]->getTypeCounts());
        self::assertSame([1, 2], array_map(static fn ($b) => $b->getAnalyzedCount(), $groups[0]->getAgentBatches()));
    }

    public function testNoFusionWhenDisabledForSingleTypeFilter(): void
    {
        $ar = $this->request('A');
        $import = $this->n($ar, UserNotification::TYPE_DOCUMENT_IMPORTED, '2026-12-28 13:05', ['filename' => 'a.pdf']);
        $groups = $this->grouper->group([
            $this->n($ar, UserNotification::TYPE_AGENT_DOCUMENT_DOWNLOADED, '2026-12-28 13:04', ['filenames' => ['a.pdf']]),
            $import,
        ], fuseAgentBatches: false);

        self::assertSame([], $groups[0]->getAgentBatches());
        self::assertFalse($groups[0]->isAbsorbed($import));
        self::assertSame(2, $groups[0]->getEventCount());
    }

    public function testWindowIsConfigurable(): void
    {
        $ar = $this->request('A');
        $grouper = new NotificationGrouper(windowSeconds: 600);
        $groups = $grouper->group([
            $this->n($ar, UserNotification::TYPE_STATUS_CHANGED, '2026-12-28 10:00'),
            $this->n($ar, UserNotification::TYPE_STATUS_CHANGED, '2026-12-28 10:30'),
        ]);

        self::assertCount(2, $groups);
        self::assertSame(3600, NotificationGrouper::WINDOW_SECONDS);
    }

    // ── helpers ──

    private function request(string $title): AccessRequest
    {
        $ar = new AccessRequest();
        $ar->setTitle($title);

        return $ar;
    }

    /** @param array<string, mixed> $metadata */
    private function n(?AccessRequest $ar, string $type, string $at, array $metadata = []): UserNotification
    {
        $n = new UserNotification();
        $n->setType($type);
        $n->setMessage($type.' @ '.$at);
        $n->setAccessRequest($ar);
        if ($metadata !== []) {
            $n->setMetadata($metadata);
        }
        $ref = new \ReflectionProperty(UserNotification::class, 'createdAt');
        $ref->setValue($n, new \DateTimeImmutable($at));

        return $n;
    }
}
