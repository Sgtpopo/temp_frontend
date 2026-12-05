<?php

class AdminService {
    private PDO $connection;
    private AdminRepository $adminRepository;

    public function __construct(PDO $connection) {
        $this->connection = $connection;
        $this->adminRepository = new AdminRepository($connection);
    }

    public function login(array $data): array {
        $name = $data['name'] ?? null;
        $password = $data['password'] ?? null;

        if (!is_string($name) || trim($name) === '' || !is_string($password) || $password === '') {
            http_response_code(400);
            return ['message' => 'A name and password are required.'];
        }

        $admins = $this->adminRepository->getByName(trim($name));
        $authenticatedAdmin = null;

        foreach ($admins as $admin) {
            if (password_verify($password, $admin['password'])) {
                $authenticatedAdmin = $admin;
                break;
            }
        }

        if (!$authenticatedAdmin) {
            http_response_code(401);
            return ['message' => 'Invalid credentials.'];
        }

        unset($authenticatedAdmin['password']);
        SessionUtils::loginAdmin($authenticatedAdmin);

        return [
            'message' => 'Logged in successfully.',
            'admin' => $authenticatedAdmin
        ];
    }

    public function logout(): array {
        SessionUtils::logoutAdmin();
        return ['message' => 'Logged out successfully.'];
    }

    public function getProfile(int $adminId): array {
        $admin = $this->adminRepository->getById($adminId);
        return RequestUtils::handleFindFailure($admin) ?? $admin;
    }

    public function getAllAdmins(): array {
        return $this->adminRepository->getAll();
    }

    public function getDashboardCounts(): array {
        $stmt = $this->connection->prepare(
            "SELECT
                (SELECT COUNT(*) FROM claims WHERE status = 'pending') AS pending_claims,
                (SELECT COUNT(*) FROM lost_reports WHERE status = 'active') AS active_lost_reports,
                (SELECT COUNT(*) FROM items WHERE status = 'unclaimed') AS unclaimed_items,
                (SELECT COUNT(*) FROM claims) AS total_claims,
                (SELECT COUNT(*) FROM lost_reports) AS total_lost_reports,
                (SELECT COUNT(*) FROM users) AS total_users,
                (SELECT COUNT(*) FROM users WHERE registration_status = 'pending') AS pending_registrations"
        );
        $stmt->execute();

        return $stmt->fetch(PDO::FETCH_ASSOC);
    }

    public function createAdmin(array $data): array {
        $name = $data['name'] ?? null;
        $password = $data['password'] ?? null;
        $role = $data['role'] ?? 'admin';

        if (!is_string($name) || trim($name) === '') {
            http_response_code(400);
            return ['message' => 'Missing required field: name'];
        }

        if (!is_string($password) || strlen($password) < 8) {
            http_response_code(400);
            return ['message' => 'The password must be at least 8 characters.'];
        }

        if (!in_array($role, ['admin', 'ac_reviewer', 'super_admin'], true)) {
            http_response_code(400);
            return ['message' => 'Invalid role. Allowed values: admin, ac_reviewer, super_admin.'];
        }

        if ($this->adminRepository->nameExists(trim($name))) {
            http_response_code(409);
            return ['message' => 'An administrator with that name already exists.'];
        }

        $admin = new Admin(
            name: trim($name),
            password: password_hash($password, PASSWORD_DEFAULT),
            role: $role
        );

        $createdAdmin = $this->adminRepository->create($admin);

        if (!$createdAdmin) {
            return RequestUtils::handleCreateFailure(false);
        }

        http_response_code(201);
        return [
            'message' => 'Administrator created successfully.',
            'admin' => $createdAdmin
        ];
    }

    public function updateAdmin(int $adminId, array $data, int $actingAdminId, bool $allowRole = true): array {
        $admin = $this->adminRepository->getById($adminId);
        if (!$admin) {
            http_response_code(404);
            return ['message' => 'Administrator not found.'];
        }

        $allowedFields = $allowRole ? ['name', 'password', 'role'] : ['name', 'password'];
        foreach (array_keys($data) as $field) {
            if (!in_array($field, $allowedFields, true)) {
                http_response_code(400);
                return ['message' => "Unexpected field: $field"];
            }
        }

        if (array_key_exists('name', $data)) {
            if (!is_string($data['name']) || trim($data['name']) === '') {
                http_response_code(400);
                return ['message' => 'Invalid name provided.'];
            }

            $data['name'] = trim($data['name']);

            if (
                $data['name'] !== $admin['name'] &&
                $this->adminRepository->nameExists($data['name'])
            ) {
                http_response_code(409);
                return ['message' => 'An administrator with that name already exists.'];
            }
        }

        if (array_key_exists('role', $data)) {
            if (!in_array($data['role'], ['admin', 'ac_reviewer', 'super_admin'], true)) {
                http_response_code(400);
                return ['message' => 'Invalid role. Allowed values: admin, ac_reviewer, super_admin.'];
            }

            if (
                $admin['role'] === 'super_admin' &&
                $data['role'] !== 'super_admin' &&
                $this->adminRepository->countByRole('super_admin') <= 1
            ) {
                http_response_code(400);
                return ['message' => 'At least one Super Admin account must remain.'];
            }

            if ($adminId === $actingAdminId && $data['role'] !== 'super_admin') {
                http_response_code(400);
                return ['message' => 'You cannot remove your own Super Admin role.'];
            }
        }

        if (array_key_exists('password', $data)) {
            if (!is_string($data['password']) || strlen($data['password']) < 8) {
                http_response_code(400);
                return ['message' => 'The password must be at least 8 characters.'];
            }

            $data['password'] = password_hash($data['password'], PASSWORD_DEFAULT);
        }

        if (empty($data)) {
            http_response_code(400);
            return ['message' => 'No changes provided.'];
        }

        $success = $this->adminRepository->update($adminId, $data);

        if (!$success) {
            return RequestUtils::handleUpdateFailure(false);
        }

        return [
            'message' => 'Administrator updated successfully.',
            'admin' => $this->adminRepository->getById($adminId)
        ];
    }
}
