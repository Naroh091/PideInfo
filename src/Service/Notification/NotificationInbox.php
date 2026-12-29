<?php

declare(strict_types=1);

namespace App\Service\Notification;

use App\Entity\User;
use App\Entity\UserNotification;
use App\Repository\UserNotificationRepository;

/**
 * Builds one page of the grouped /notificaciones inbox. Pagination and totals
 * count GROUPS (cards), not notifications; the badge (countUnreadByUser) is not
 * involved and keeps counting events.
 */
final class NotificationInbox
{
    public const PER_PAGE = 20;

    /**
     * Filter pills / summary labels (unchanged copy, moved here from
     * NotificationController so the card summary reuses them).
     */
    public const TYPE_LABELS = [
        UserNotification::TYPE_DOCUMENT_IMPORTED => 'Documentos importados',
        UserNotification::TYPE_STATUS_CHANGED => 'Cambios de estado',
        UserNotification::TYPE_REQUEST_CREATED => 'Solicitudes creadas',
        UserNotification::TYPE_NOTIFICATION_ACCEPTED => 'Notificaciones aceptadas',
        UserNotification::TYPE_COMMUNICATION_ACCEPTED => 'Comunicaciones aceptadas',
        UserNotification::TYPE_AGENT_DOCUMENT_DOWNLOADED => 'Documentación importada',
        UserNotification::TYPE_COMPLAINT_FILED => 'Reclamaciones presentadas',
    ];

    public function __construct(
        private readonly UserNotificationRepository $repository,
        private readonly NotificationGrouper $grouper,
    ) {
    }

    public function page(User $user, ?string $type, int $page, int $perPage = self::PER_PAGE): NotificationInboxPage
    {
        $notifications = $this->repository->findAllForInbox($user, $type);

        // A single-type filter must not fuse: one leg of the batch is missing,
        // and a filtered card must not promise events of another type (rule 6).
        $groups = $this->grouper->group($notifications, fuseAgentBatches: $type === null);

        $totalGroups = \count($groups);
        $totalPages = max(1, (int) ceil($totalGroups / $perPage));
        $page = max(1, $page);

        return new NotificationInboxPage(
            groups: \array_slice($groups, ($page - 1) * $perPage, $perPage),
            page: $page,
            totalPages: $totalPages,
            totalGroups: $totalGroups,
            totalNotifications: \count($notifications),
        );
    }
}
