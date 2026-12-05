<?php

class NotificationService {
    private NotificationRepository $notificationRepository;

    public function __construct(PDO $connection) {
        $this->notificationRepository = new NotificationRepository($connection);
    }

    public function getNotifications(int $userId, ?string $status = null): array {
        if ($status !== null && !in_array($status, ['unread', 'read'], true)) {
            http_response_code(400);
            return ['message' => 'Invalid status. Allowed values: unread, read.'];
        }

        return $this->notificationRepository->getByUserId($userId, $status);
    }

    public function getUnreadCount(int $userId): array {
        return ['unread' => $this->notificationRepository->countUnread($userId)];
    }

    public function markRead(int $notificationId, int $userId): array {
        if (!$this->notificationRepository->markRead($notificationId, $userId)) {
            http_response_code(404);
            return ['message' => 'Notification not found.'];
        }

        return ['message' => 'Notification marked as read.'];
    }

    public function markAllRead(int $userId): array {
        $this->notificationRepository->markAllRead($userId);
        return ['message' => 'All notifications marked as read.'];
    }

    public function notify(int $userId, string $description): array|false {
        return $this->notificationRepository->create($userId, $description);
    }

    public function notifyPotentialMatch(int $userId, string $itemTitle, string $reportCode): array|false {
        return $this->notify(
            $userId,
            "A possible match for lost report $reportCode was found: $itemTitle."
        );
    }

    public function notifyClaimStatus(int $userId, string $claimCode, string $status): array|false {
        return $this->notify(
            $userId,
            "Your claim $claimCode has been $status."
        );
    }
}
