<?php

class SessionUtils {
    public static function start(): void {
        if (session_status() === PHP_SESSION_NONE) {
            ini_set('session.use_strict_mode', '1');
            ini_set('session.use_only_cookies', '1');
            session_set_cookie_params([
                'httponly' => true,
                'samesite' => 'Strict',
                'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off'
            ]);
            session_start();
        }
    }

    public static function getCsrfToken(string $scope = 'public'): string {
        self::start();
        $key = self::csrfKey($scope);
        if (empty($_SESSION[$key]) || !is_string($_SESSION[$key])) {
            $_SESSION[$key] = bin2hex(random_bytes(32));
        }
        return $_SESSION[$key];
    }

    public static function rotateCsrfToken(string $scope = 'public'): string {
        self::start();
        $key = self::csrfKey($scope);
        $_SESSION[$key] = bin2hex(random_bytes(32));
        return $_SESSION[$key];
    }

    private static function csrfKey(string $scope): string {
        return $scope === 'admin' ? 'admin_csrf_token' : 'public_csrf_token';
    }

    public static function loginUser(array $user): void {
        self::start();
        session_regenerate_id(true);

        $_SESSION['user_id'] = (int) $user['user_id'];
        $_SESSION['user'] = [
            'user_id' => (int) $user['user_id'],
            'full_name' => $user['full_name'],
            'student_number' => $user['student_number'],
            'email' => $user['email'] ?? null,
            'phone_number' => $user['phone_number'] ?? null,
            'default_contact_pref' => $user['default_contact_pref'] ?? 'email',
            'registration_status' => $user['registration_status'] ?? 'approved'
        ];
        self::rotateCsrfToken('public');
    }

    public static function currentUserId(): ?int {
        self::start();
        return isset($_SESSION['user_id']) ? (int) $_SESSION['user_id'] : null;
    }

    public static function currentUser(): ?array {
        self::start();
        return $_SESSION['user'] ?? null;
    }

    public static function requireUser(): ?array {
        if (self::currentUserId() === null) {
            http_response_code(401);
            return ['message' => 'Student authentication required.'];
        }

        return null;
    }

    public static function loginAdmin(array $admin): void {
        self::start();
        session_regenerate_id(true);

        $_SESSION['admin_id'] = (int) $admin['admin_id'];
        $_SESSION['admin'] = [
            'admin_id' => (int) $admin['admin_id'],
            'name' => $admin['name'],
            'role' => $admin['role']
        ];
        self::rotateCsrfToken('admin');
    }

    public static function currentAdmin(): ?array {
        self::start();
        return $_SESSION['admin'] ?? null;
    }

    public static function currentAdminId(): ?int {
        self::start();
        return isset($_SESSION['admin_id']) ? (int) $_SESSION['admin_id'] : null;
    }

    public static function requireAdmin(array $allowedRoles = []): ?array {
        $admin = self::currentAdmin();

        if (!$admin) {
            http_response_code(401);
            return ['message' => 'Administrator authentication required.'];
        }

        if ($allowedRoles && !in_array($admin['role'], $allowedRoles, true)) {
            http_response_code(403);
            return ['message' => 'You do not have permission to perform this action.'];
        }

        return null;
    }

    public static function logoutUser(): void {
        self::start();
        unset($_SESSION['user_id'], $_SESSION['user']);
        self::rotateCsrfToken('public');
    }

    public static function logoutAdmin(): void {
        self::start();
        unset($_SESSION['admin_id'], $_SESSION['admin']);
        self::rotateCsrfToken('admin');
    }
}
