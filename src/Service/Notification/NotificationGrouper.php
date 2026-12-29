<?php

declare(strict_types=1);

namespace App\Service\Notification;

use App\Entity\UserNotification;

/**
 * Read-only grouping of the /notificaciones inbox (docs/notifications.md).
 *
 * Generation is untouched: one UserNotification per event is still created,
 * and the unread badge still counts events. This class only decides how the
 * existing rows are presented.
 *
 * Rules:
 *  - Key: same access request, chained time window. A notification joins the
 *    request's open group when it is at most WINDOW_SECONDS after the previous
 *    member of that group; a larger gap closes it and opens a new one.
 *  - Notifications without a request are never merged (one group each).
 *  - Optional agent-batch fusion (see fuseAgentBatches()).
 *  - Groups ordered by their latest event, newest first.
 *
 * Pure PHP (no Doctrine, no Twig) so it is unit-testable on in-memory entities.
 */
final class NotificationGrouper
{
    /**
     * 1 hour between consecutive events of the same request.
     *
     * The bursts we want to collapse are short: an agent batch notice and its
     * per-document import notices land within ~1 minute (prod 2026-12-28:
     * 13:34:05 → 13:34:55; batch of 3 at 13:04 → imports at 13:05), and a
     * document that flips the status emits its status_changed in the same
     * second. One hour absorbs slow analysis queues with a wide margin while
     * keeping unrelated activity apart. A calendar-day window was rejected:
     * it would glue a morning submission to an evening reply of the same
     * request, and a burst crossing midnight would be split for no reason.
     */
    public const WINDOW_SECONDS = 3600;

    public function __construct(private readonly int $windowSeconds = self::WINDOW_SECONDS)
    {
    }

    /**
     * @param iterable<UserNotification> $notifications any order
     * @param bool $fuseAgentBatches apply rule 8 (only when both
     *                               agent_document_downloaded and document_imported are in the input set,
     *                               i.e. the unfiltered view)
     *
     * @return list<NotificationGroup> newest group first
     */
    public function group(iterable $notifications, bool $fuseAgentBatches = true): array
    {
        $sorted = \is_array($notifications) ? $notifications : iterator_to_array($notifications, false);
        // Chronological, stable on equal timestamps (usort is stable since PHP 8).
        usort($sorted, static fn (UserNotification $a, UserNotification $b) => $a->getCreatedAt() <=> $b->getCreatedAt());

        /** @var list<NotificationGroup> $groups */
        $groups = [];
        /** @var array<string, NotificationGroup> $open last group per request id */
        $open = [];

        foreach ($sorted as $notification) {
            $request = $notification->getAccessRequest();
            if ($request === null) {
                $group = new NotificationGroup(null);
                $group->add($notification);
                $groups[] = $group;
                continue;
            }

            $key = (string) $request->getId();
            $current = $open[$key] ?? null;
            if ($current !== null && $this->withinWindow($current->getLastAt(), $notification->getCreatedAt())) {
                $current->add($notification);
                continue;
            }

            $group = new NotificationGroup($request);
            $group->add($notification);
            $groups[] = $group;
            $open[$key] = $group;
        }

        if ($fuseAgentBatches) {
            foreach ($groups as $group) {
                $this->fuseAgentBatches($group);
            }
        }

        // Newest activity first; ties keep the later-opened group first.
        $indexed = array_keys($groups);
        usort($indexed, static function (int $a, int $b) use ($groups) {
            return [$groups[$b]->getLastAt(), $b] <=> [$groups[$a]->getLastAt(), $a];
        });

        return array_map(static fn (int $i) => $groups[$i], $indexed);
    }

    /**
     * Rule 8: an agent_document_downloaded notice plus the later
     * document_imported notices of the same request whose metadata.filename is
     * one of the notice's metadata.filenames[] (within the window counted from
     * the notice) form one logical batch.
     *
     * Fusion never crosses groups: any import within the window from the
     * notice is also within the window from the group's previous member, so it
     * always lands in the notice's group. Each filename is paired at most once
     * (the first later import with that name), each import at most once (the
     * earliest notice listing it). Files whose analysis is still pending or
     * failed simply have no import; nothing is invented.
     */
    private function fuseAgentBatches(NotificationGroup $group): void
    {
        $members = $group->getMembers();
        /** @var array<string, true> $taken */
        $taken = [];

        foreach ($members as $i => $download) {
            if ($download->getType() !== UserNotification::TYPE_AGENT_DOCUMENT_DOWNLOADED) {
                continue;
            }
            $filenames = array_values(array_filter(
                (array) ($download->getMetadata()['filenames'] ?? []),
                static fn ($f) => \is_string($f) && $f !== '',
            ));
            if ($filenames === []) {
                continue;
            }

            $batch = new AgentBatch($download, $filenames);
            $pending = array_count_values($filenames);

            for ($j = $i + 1, $n = \count($members); $j < $n; ++$j) {
                $import = $members[$j];
                if (!$this->withinWindow($download->getCreatedAt(), $import->getCreatedAt())) {
                    break;
                }
                if ($import->getType() !== UserNotification::TYPE_DOCUMENT_IMPORTED || isset($taken[(string) $import->getId()])) {
                    continue;
                }
                $filename = $import->getMetadata()['filename'] ?? null;
                if (!\is_string($filename) || ($pending[$filename] ?? 0) < 1) {
                    continue;
                }
                --$pending[$filename];
                $taken[(string) $import->getId()] = true;
                $batch->addImport($import);
            }

            $group->addAgentBatch($batch);
        }
    }

    private function withinWindow(\DateTimeImmutable $from, \DateTimeImmutable $to): bool
    {
        return $to->getTimestamp() - $from->getTimestamp() <= $this->windowSeconds;
    }
}
