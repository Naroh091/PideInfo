<?php

declare(strict_types=1);

namespace App\Service\Notification;

use App\Entity\AccessRequest;
use App\Entity\UserNotification;

/**
 * One card in the /notificaciones inbox: consecutive notifications of the same
 * request (see NotificationGrouper). Read model only — nothing here is persisted
 * and the members are the untouched UserNotification rows.
 */
final class NotificationGroup
{
    /** @var list<UserNotification> chronological (oldest first) */
    private array $members = [];

    /** @var list<AgentBatch> */
    private array $agentBatches = [];

    /** @var array<string, true> ids of document_imported rows folded into an AgentBatch */
    private array $absorbedIds = [];

    public function __construct(private readonly ?AccessRequest $accessRequest)
    {
    }

    public function add(UserNotification $notification): void
    {
        $this->members[] = $notification;
    }

    public function addAgentBatch(AgentBatch $batch): void
    {
        $this->agentBatches[] = $batch;
        foreach ($batch->getImports() as $import) {
            $this->absorbedIds[(string) $import->getId()] = true;
        }
    }

    public function getAccessRequest(): ?AccessRequest
    {
        return $this->accessRequest;
    }

    /** @return list<UserNotification> oldest first */
    public function getMembers(): array
    {
        return $this->members;
    }

    /** Detail rows in the same order as the inbox (newest first). */
    public function getNotifications(): array
    {
        return array_reverse($this->members);
    }

    public function getFirst(): UserNotification
    {
        return $this->members[0];
    }

    public function getLast(): UserNotification
    {
        return $this->members[\count($this->members) - 1];
    }

    public function getFirstAt(): \DateTimeImmutable
    {
        return $this->getFirst()->getCreatedAt();
    }

    public function getLastAt(): \DateTimeImmutable
    {
        return $this->getLast()->getCreatedAt();
    }

    /** A single-row group renders exactly like the old per-event inbox. */
    public function isSingle(): bool
    {
        return \count($this->members) === 1;
    }

    /** Raw rows in the detail (every event, both legs of a fused batch). */
    public function getNotificationCount(): int
    {
        return \count($this->members);
    }

    /** Events shown in the summary: a fused agent batch counts once. */
    public function getEventCount(): int
    {
        return \count($this->members) - \count($this->absorbedIds);
    }

    /** @return list<AgentBatch> */
    public function getAgentBatches(): array
    {
        return $this->agentBatches;
    }

    /** True for a document_imported row already counted through its agent batch. */
    public function isAbsorbed(UserNotification $notification): bool
    {
        return isset($this->absorbedIds[(string) $notification->getId()]);
    }

    /**
     * Front-of-card counts by type, excluding fused imports so the same
     * document is not counted twice (rule 8). Keyed by type, in first-seen order.
     *
     * @return array<string, int>
     */
    public function getTypeCounts(): array
    {
        $counts = [];
        foreach ($this->members as $notification) {
            if ($this->isAbsorbed($notification)) {
                continue;
            }
            $counts[$notification->getType()] = ($counts[$notification->getType()] ?? 0) + 1;
        }

        return $counts;
    }

    public function getUnreadCount(): int
    {
        return \count(array_filter($this->members, static fn (UserNotification $n) => !$n->isRead()));
    }

    public function hasUnread(): bool
    {
        return $this->getUnreadCount() > 0;
    }

    public function hasWarning(): bool
    {
        foreach ($this->members as $notification) {
            if ($notification->getAlertLevel() === 'warning') {
                return true;
            }
        }

        return false;
    }

    /** fromStatus of the first status-bearing event of the group. */
    public function getFromStatus(): ?string
    {
        foreach ($this->members as $notification) {
            if (self::carriesTransition($notification)) {
                return $notification->getFromStatus();
            }
        }

        return null;
    }

    /** toStatus of the last status-bearing event of the group. */
    public function getToStatus(): ?string
    {
        foreach (array_reverse($this->members) as $notification) {
            if (self::carriesTransition($notification)) {
                return $notification->getToStatus();
            }
        }

        return null;
    }

    private static function carriesTransition(UserNotification $notification): bool
    {
        return \in_array($notification->getType(), [UserNotification::TYPE_STATUS_CHANGED, UserNotification::TYPE_COMPLAINT_FILED], true)
            && $notification->getFromStatus() !== null
            && $notification->getToStatus() !== null;
    }
}
