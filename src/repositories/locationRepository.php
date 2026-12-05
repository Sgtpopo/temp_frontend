<?php

class LocationRepository {
    private PDO $connection;

    public function __construct(PDO $connection) {
        $this->connection = $connection;
    }

    public function getAll(): array {
        $stmt = $this->connection->prepare(
            'SELECT location_id, name FROM locations ORDER BY name'
        );
        $stmt->execute();
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function getById(int $id): array|false {
        $stmt = $this->connection->prepare(
            'SELECT location_id, name FROM locations WHERE location_id = :id'
        );
        $stmt->execute(['id' => $id]);
        return $stmt->fetch(PDO::FETCH_ASSOC);
    }

    public function getByName(string $name): array|false {
        $stmt = $this->connection->prepare(
            'SELECT location_id, name FROM locations WHERE name = :name'
        );
        $stmt->execute(['name' => $name]);
        return $stmt->fetch(PDO::FETCH_ASSOC);
    }

    public function create(string $name): array|false {
        $stmt = $this->connection->prepare(
            'INSERT INTO locations (name)
            VALUES (:name)
            ON CONFLICT (name) DO UPDATE SET name = EXCLUDED.name
            RETURNING location_id, name'
        );

        $stmt->execute(['name' => $name]);
        return $stmt->fetch(PDO::FETCH_ASSOC);
    }
}
