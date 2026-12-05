<?php

class SettingRepository {
    private PDO $connection;

    public function __construct(PDO $connection) {
        $this->connection = $connection;
    }

    public function getAll(): array {
        $stmt = $this->connection->prepare(
            'SELECT settings_id, settings_key, settings_val, updated_by, updated_at
            FROM settings
            ORDER BY settings_key'
        );
        $stmt->execute();
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function getByKey(string $key): array|false {
        $stmt = $this->connection->prepare(
            'SELECT settings_id, settings_key, settings_val, updated_by, updated_at
            FROM settings
            WHERE settings_key = :key'
        );
        $stmt->execute(['key' => $key]);
        return $stmt->fetch(PDO::FETCH_ASSOC);
    }

    public function upsert(string $key, ?string $value, int $adminId): bool {
        $stmt = $this->connection->prepare(
            'INSERT INTO settings (settings_key, settings_val, updated_by, updated_at)
            VALUES (:key, :value, :adminId, CURRENT_TIMESTAMP)
            ON CONFLICT (settings_key)
            DO UPDATE SET settings_val = EXCLUDED.settings_val,
                updated_by = EXCLUDED.updated_by,
                updated_at = CURRENT_TIMESTAMP'
        );

        return $stmt->execute([
            'key' => $key,
            'value' => $value,
            'adminId' => $adminId
        ]);
    }
}
