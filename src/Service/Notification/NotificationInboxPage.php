<?php

declare(strict_types=1);

namespace App\Service\Notification;

final readonly class NotificationInboxPage
{
    /**
     * @param list<NotificationGroup> $groups
     */
    public function __construct(
        public array $groups,
        public int $page,
        public int $totalPages,
        public int $totalGroups,
        public int $totalNotifications,
    ) {
    }
}
