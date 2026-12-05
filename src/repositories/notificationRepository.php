<?php

class NotificationRepository {
    private PDO $connection;

    public function __construct(PDO $connection) {
        $this->connection = $connection;
    }

    public function getByUserId(int $userId, ?string $status = null): array {
        $sql = 'SELECT notification_id, user_id, description, created_at, status
            FROM notifications
            WHERE user_id = :userId';

        $parameters = ['userId' => $userId];

        if ($status !== null) {
            $sql .= ' AND status = :status';
            $parameters['status'] = $status;
        }

        $sql .= ' ORDER BY created_at DESC, notification_id DESC';

        $stmt = $this->connection->prepare($sql);
        $stmt->execute($parameters);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function getById(int $id): array|false {
        $stmt = $this->connection->prepare(
            'SELECT notification_id, user_id, description, created_at, status
            FROM notifications
            WHERE notification_id = :id'
        );
        $stmt->execute(['id' => $id]);
        return $stmt->fetch(PDO::FETCH_ASSOC);
    }

    public function create(int $userId, string $description): array|false {
        $stmt = $this->connection->prepare(
            'INSERT INTO notifications (user_id, description)
            VALUES (:userId, :description)
            RETURNING notification_id, user_id, description, created_at, status'
        );

        $stmt->execute([
            'userId' => $userId,
            'description' => $description
        ]);

        return $stmt->fetch(PDO::FETCH_ASSOC);
    }

    public function markRead(int $notificationId, int $userId): bool {
        $stmt = $this->connection->prepare(
            'UPDATE notifications
            SET status = :status
            WHERE notification_id = :notificationId AND user_id = :userId'
        );

        $stmt->execute([
            'status' => 'read',
            'notificationId' => $notificationId,
            'userId' => $userId
        ]);

        return $stmt->rowCount() > 0;
    }

    public function markAllRead(int $userId): bool {
        $stmt = $this->connection->prepare(
            'UPDATE notifications
            SET status = :status
            WHERE user_id = :userId AND status = :unread'
        );

        return $stmt->execute([
            'status' => 'read',
            'unread' => 'unread',
            'userId' => $userId
        ]);
    }

    public function countUnread(int $userId): int {
        $stmt = $this->connection->prepare(
            'SELECT COUNT(*) FROM notifications
            WHERE user_id = :userId AND status = :status'
        );
        $stmt->execute(['userId' => $userId, 'status' => 'unread']);
        return (int) $stmt->fetchColumn();
    }
}
