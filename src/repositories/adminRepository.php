<?php

class AdminRepository {
    private PDO $connection;

    public function __construct(PDO $connection) {
        $this->connection = $connection;
    }

    public function getAll(): array {
        $stmt = $this->connection->prepare(
            'SELECT admin_id, name, role, created_at
            FROM admins
            ORDER BY created_at, admin_id'
        );
        $stmt->execute();
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function getById(int $id): array|false {
        $stmt = $this->connection->prepare(
            'SELECT admin_id, name, role, created_at
            FROM admins
            WHERE admin_id = :id'
        );
        $stmt->execute(['id' => $id]);
        return $stmt->fetch(PDO::FETCH_ASSOC);
    }

    public function getByName(string $name): array {
        $stmt = $this->connection->prepare(
            'SELECT *
            FROM admins
            WHERE name = :name
            ORDER BY admin_id'
        );
        $stmt->execute(['name' => $name]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function count(): int {
        $stmt = $this->connection->query('SELECT COUNT(*) FROM admins');
        return (int) $stmt->fetchColumn();
    }

    public function countByRole(string $role): int {
        $stmt = $this->connection->prepare('SELECT COUNT(*) FROM admins WHERE role = :role');
        $stmt->execute(['role' => $role]);
        return (int) $stmt->fetchColumn();
    }

    public function nameExists(string $name): bool {
        $stmt = $this->connection->prepare('SELECT 1 FROM admins WHERE name = :name');
        $stmt->execute(['name' => $name]);
        return $stmt->fetchColumn() !== false;
    }

    public function create(Admin $admin): array|false {
        $stmt = $this->connection->prepare(
            'INSERT INTO admins (name, password, role)
            VALUES (:name, :password, :role)
            RETURNING admin_id, name, role, created_at'
        );

        $stmt->execute([
            'name' => $admin->getName(),
            'password' => $admin->getPassword(),
            'role' => $admin->getRole()
        ]);

        return $stmt->fetch(PDO::FETCH_ASSOC);
    }

    public function update(int $adminId, array $data): bool {
        $allowedFields = ['name', 'password', 'role'];
        $updates = [];

        foreach ($data as $field => $value) {
            if (!in_array($field, $allowedFields, true)) {
                continue;
            }

            $updates[] = "$field = :$field";
        }

        if (empty($updates)) return false;

        $sql = 'UPDATE admins SET ' . implode(', ', $updates) . ' WHERE admin_id = :adminId';
        $stmt = $this->connection->prepare($sql);

        return $stmt->execute([...$data, 'adminId' => $adminId]);
    }
}
