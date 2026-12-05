<?php

class PasswordResetRepository {
    private PDO $connection;

    public function __construct(PDO $connection) {
        $this->connection = $connection;
    }

    public function create(int $userId, string $tokenHash, int $ttlMinutes): array|false {
        $ttlMinutes = max(1, $ttlMinutes);

        $stmt = $this->connection->prepare(
            "INSERT INTO password_reset_tokens (user_id, token_hash, expires_at)
            VALUES (:userId, :tokenHash, CURRENT_TIMESTAMP + INTERVAL '$ttlMinutes minutes')
            RETURNING password_reset_token_id, user_id, expires_at, created_at"
        );

        $stmt->execute([
            'userId' => $userId,
            'tokenHash' => $tokenHash
        ]);

        return $stmt->fetch(PDO::FETCH_ASSOC);
    }

    public function getActiveByHash(string $tokenHash): array|false {
        $stmt = $this->connection->prepare(
            'SELECT password_reset_token_id, user_id, token_hash, expires_at, used_at, created_at
            FROM password_reset_tokens
            WHERE token_hash = :tokenHash
              AND used_at IS NULL
              AND expires_at > CURRENT_TIMESTAMP'
        );

        $stmt->execute(['tokenHash' => $tokenHash]);
        return $stmt->fetch(PDO::FETCH_ASSOC);
    }

    public function invalidateActiveForUser(int $userId): bool {
        $stmt = $this->connection->prepare(
            'DELETE FROM password_reset_tokens
            WHERE user_id = :userId AND used_at IS NULL'
        );

        return $stmt->execute(['userId' => $userId]);
    }

    public function markUsed(int $tokenId): bool {
        $stmt = $this->connection->prepare(
            'UPDATE password_reset_tokens
            SET used_at = CURRENT_TIMESTAMP
            WHERE password_reset_token_id = :tokenId AND used_at IS NULL'
        );

        $stmt->execute(['tokenId' => $tokenId]);
        return $stmt->rowCount() > 0;
    }
}
