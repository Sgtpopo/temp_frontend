<?php

class UserService {
    private PDO $connection;
    private UserRepository $userRepository;
    private ImageService $imageService;
    private NotificationService $notificationService;

    public function __construct(PDO $connection) {
        $this->connection = $connection;
        $this->userRepository = new UserRepository($connection);
        $this->imageService = new ImageService($connection);
        $this->notificationService = new NotificationService($connection);
    }

    public function register(array $data, array $idUploads = []): array {
        $validationError = $this->validateRegistration($data);
        if ($validationError) return $validationError;

        $data = RequestUtils::normalizeContactFields($data);
        $studentNumber = trim($data['student_number']);
        $existingUser = $this->userRepository->getByStudentNumber($studentNumber);

        if ($existingUser && $existingUser['registration_status'] !== 'rejected') {
            http_response_code(409);
            return [
                'message' => $existingUser['registration_status'] === 'pending'
                    ? 'That student number is already awaiting registration review.'
                    : 'That student number is already registered.'
            ];
        }

        $existingUserId = $existingUser ? (int) $existingUser['user_id'] : null;

        if (!empty($data['email']) && $this->userRepository->emailExists($data['email'], $existingUserId)) {
            http_response_code(409);
            return ['message' => 'That email address is already registered.'];
        }

        try {
            $validatedUploads = $this->imageService->validateUploads($idUploads);
        } catch (InvalidArgumentException $error) {
            http_response_code(400);
            return ['message' => $error->getMessage()];
        }

        if (count($validatedUploads) === 0) {
            http_response_code(400);
            return ['message' => 'A photo of your student ID is required to register.'];
        }

        if (count($validatedUploads) > 1) {
            http_response_code(400);
            return ['message' => 'Upload only one student ID image.'];
        }

        $user = new User(
            full_name: trim($data['full_name']),
            student_number: $studentNumber,
            email: $data['email'] ?? null,
            phone_number: $data['phone_number'] ?? null,
            default_contact_pref: $data['default_contact_pref'] ?? 'email',
            password: password_hash($data['password'], PASSWORD_DEFAULT)
        );

        $savedStorageKeys = [];
        $existingImage = $existingUserId !== null
            ? $this->userRepository->getStudentIdImage($existingUserId)
            : false;

        try {
            $this->connection->beginTransaction();

            if ($existingUserId !== null) {
                if (!$this->userRepository->resubmit($existingUserId, $user)) {
                    $this->connection->rollBack();
                    http_response_code(409);
                    return ['message' => 'This registration can no longer be resubmitted.'];
                }

                $userId = $existingUserId;
            } else {
                $createdUser = $this->userRepository->create($user);

                if (!$createdUser) {
                    $this->connection->rollBack();
                    return RequestUtils::handleCreateFailure(false);
                }

                $userId = (int) $createdUser['user_id'];
            }

            $savedStorageKeys = $this->imageService->saveUploads(
                'student-id',
                $userId,
                $validatedUploads
            );

            $this->connection->commit();
        } catch (Throwable $error) {
            if ($this->connection->inTransaction()) {
                $this->connection->rollBack();
            }

            $this->imageService->deleteStoredFiles($savedStorageKeys);
            error_log($error->getMessage());
            http_response_code(500);
            return ['message' => 'Failed to submit the registration.'];
        }

        if ($existingImage && $existingImage['storage_key'] !== ($savedStorageKeys[0] ?? null)) {
            $this->imageService->deleteStoredFiles([$existingImage['storage_key']]);
        }

        $submittedUser = $this->userRepository->getById($userId);

        http_response_code(201);
        return [
            'message' => 'Registration submitted for review. You will be notified after an administrator reviews your account.',
            'user' => $submittedUser
        ];
    }

    public function login(array $data): array {
        $identifier = $data['identifier'] ?? $data['email'] ?? $data['student_number'] ?? null;
        $password = $data['password'] ?? null;

        if (!is_string($identifier) || trim($identifier) === '' || !is_string($password) || $password === '') {
            http_response_code(400);
            return ['message' => 'An email (or student number) and password are required.'];
        }

        $identifier = trim($identifier);
        $user = $this->userRepository->getByEmail($identifier);

        if (!$user) {
            $user = $this->userRepository->getByStudentNumber($identifier);
        }

        if (!$user || !password_verify($password, $user['password'])) {
            http_response_code(401);
            return ['message' => 'Invalid credentials.'];
        }

        if ($user['registration_status'] === 'pending') {
            http_response_code(403);
            return ['message' => 'Your registration is still pending review.'];
        }

        if ($user['registration_status'] === 'rejected') {
            http_response_code(403);
            return ['message' => 'Your registration was rejected. You may register again.'];
        }

        if ($user['registration_status'] !== 'approved') {
            http_response_code(403);
            return ['message' => 'This account is not active.'];
        }

        unset($user['password']);
        SessionUtils::loginUser($user);

        return [
            'message' => 'Logged in successfully.',
            'user' => $user
        ];
    }

    public function logout(): array {
        SessionUtils::logoutUser();
        return ['message' => 'Logged out successfully.'];
    }

    public function getProfile(int $userId): array {
        $user = $this->userRepository->getById($userId);
        return RequestUtils::handleFindFailure($user) ?? $user;
    }

    public function requireApprovedStudent(): ?array {
        $userId = SessionUtils::currentUserId();

        if ($userId === null) {
            http_response_code(401);
            return ['message' => 'Student authentication required.'];
        }

        $user = $this->userRepository->getById($userId);

        if (!$user) {
            SessionUtils::logoutUser();
            http_response_code(401);
            return ['message' => 'Your session is no longer valid. Please log in again.'];
        }

        if ($user['registration_status'] !== 'approved') {
            SessionUtils::logoutUser();
            http_response_code(403);
            return ['message' => 'This account is not approved and cannot access student records.'];
        }

        return null;
    }

    public function getAllUsers(): array {
        return $this->userRepository->getAll();
    }

    public function getUserWithStudentId(int $userId): array {
        $user = $this->userRepository->getById($userId);
        $failure = RequestUtils::handleFindFailure($user);

        if ($failure) return $failure;

        $studentIdImage = $this->userRepository->getStudentIdImageWithId($userId);

        if ($studentIdImage) {
            $studentIdImage['url'] = '/api/admin/student-ids/images/' . $studentIdImage['student_id_image_id'];
            unset($studentIdImage['storage_key']);
        }

        $user['student_id_image'] = $studentIdImage ?: null;
        return $user;
    }

    public function updateProfile(int $userId, array $data): array {
        $user = $this->userRepository->getById($userId);
        if (!$user) {
            http_response_code(404);
            return ['message' => 'User not found.'];
        }

        $allowedFields = ['full_name', 'student_number', 'email', 'phone_number', 'default_contact_pref', 'password'];
        foreach (array_keys($data) as $field) {
            if (!in_array($field, $allowedFields, true) && !in_array($field, ['current_password', 'confirm_password'], true)) {
                http_response_code(400);
                return ['message' => "Unexpected field: $field"];
            }
        }

        $data = RequestUtils::normalizeContactFields($data);

        if (array_key_exists('student_number', $data)) {
            if (!is_string($data['student_number']) || trim($data['student_number']) === '') {
                http_response_code(400);
                return ['message' => 'Invalid student_number provided.'];
            }

            $data['student_number'] = trim($data['student_number']);

            if (
                $data['student_number'] !== $user['student_number'] &&
                $this->userRepository->studentNumberExists($data['student_number'])
            ) {
                http_response_code(409);
                return ['message' => 'That student number is already registered.'];
            }
        }

        if (array_key_exists('email', $data) && !empty($data['email'])) {
            if (!filter_var($data['email'], FILTER_VALIDATE_EMAIL)) {
                http_response_code(400);
                return ['message' => 'Invalid email provided.'];
            }

            if (
                $data['email'] !== $user['email'] &&
                $this->userRepository->emailExists($data['email'])
            ) {
                http_response_code(409);
                return ['message' => 'That email address is already registered.'];
            }
        }

        if (array_key_exists('phone_number', $data) && !empty($data['phone_number'])) {
            if (!preg_match('/^[0-9+\-]+$/', $data['phone_number'])) {
                http_response_code(400);
                return ['message' => 'Invalid phone number provided.'];
            }
        }

        $mergedContact = array_merge($user, $data);
        $contactPreference = $mergedContact['default_contact_pref'] ?? 'email';

        if (!in_array($contactPreference, ['email', 'sms'], true)) {
            http_response_code(400);
            return ['message' => 'Invalid default_contact_pref. Allowed values: email, sms.'];
        }

        if (empty($mergedContact['email']) && empty($mergedContact['phone_number'])) {
            http_response_code(400);
            return ['message' => 'Provide an email address or phone number.'];
        }

        if ($contactPreference === 'email' && empty($mergedContact['email'])) {
            http_response_code(400);
            return ['message' => 'An email address is required for email contact preference.'];
        }

        if ($contactPreference === 'sms' && empty($mergedContact['phone_number'])) {
            http_response_code(400);
            return ['message' => 'A phone number is required for SMS contact preference.'];
        }

        if (array_key_exists('password', $data) && $data['password'] !== null && $data['password'] !== '') {
            if (!is_string($data['password']) || strlen($data['password']) < 8) {
                http_response_code(400);
                return ['message' => 'The new password must be at least 8 characters.'];
            }

            $currentPassword = $data['current_password'] ?? null;
            $storedUser = $this->userRepository->getByStudentNumber($user['student_number']);

            if (!is_string($currentPassword) || !password_verify($currentPassword, $storedUser['password'])) {
                http_response_code(400);
                return ['message' => 'The current password is incorrect.'];
            }

            if (isset($data['confirm_password']) && $data['confirm_password'] !== $data['password']) {
                http_response_code(400);
                return ['message' => 'The new password confirmation does not match.'];
            }

            $data['password'] = password_hash($data['password'], PASSWORD_DEFAULT);
        } else {
            unset($data['password']);
        }

        unset($data['current_password'], $data['confirm_password']);

        if (empty($data)) {
            http_response_code(400);
            return ['message' => 'No profile changes provided.'];
        }

        $success = $this->userRepository->update($userId, $data);

        if (!$success) {
            return RequestUtils::handleUpdateFailure(false);
        }

        $updatedUser = $this->userRepository->getById($userId);

        if (isset($_SESSION['user_id'])) {
            SessionUtils::loginUser($updatedUser);
        }

        return [
            'message' => 'Profile updated successfully.',
            'user' => $updatedUser
        ];
    }

    public function uploadStudentId(int $userId, array $uploads): array {
        if (!$this->userRepository->getById($userId)) {
            http_response_code(404);
            return ['message' => 'User not found.'];
        }

        try {
            $validatedUploads = $this->imageService->validateUploads($uploads);
        } catch (InvalidArgumentException $error) {
            http_response_code(400);
            return ['message' => $error->getMessage()];
        }

        if (count($validatedUploads) !== 1) {
            http_response_code(400);
            return ['message' => 'Upload exactly one student ID image.'];
        }

        $existingImage = $this->userRepository->getStudentIdImage($userId);
        $savedStorageKeys = [];

        try {
            $this->connection->beginTransaction();
            $savedStorageKeys = $this->imageService->saveUploads('student-id', $userId, $validatedUploads);
            $this->connection->commit();
        } catch (Throwable $error) {
            if ($this->connection->inTransaction()) {
                $this->connection->rollBack();
            }

            $this->imageService->deleteStoredFiles($savedStorageKeys);
            error_log($error->getMessage());
            http_response_code(500);
            return ['message' => 'Failed to upload the student ID image.'];
        }

        if ($existingImage) {
            $this->imageService->deleteStoredFiles([$existingImage['storage_key']]);
        }

        return ['message' => 'Student ID image uploaded successfully.'];
    }

    public function getStudentIdImage(int $userId): array|false {
        return $this->userRepository->getStudentIdImage($userId);
    }

    private function validateRegistration(array $data): ?array {
        $requiredFields = ['full_name', 'student_number', 'password'];
        foreach ($requiredFields as $field) {
            if (!isset($data[$field]) || !is_string($data[$field]) || trim($data[$field]) === '') {
                http_response_code(400);
                return ['message' => "Missing required field: $field"];
            }
        }

        if (mb_strlen($data['full_name']) > 150) {
            http_response_code(400);
            return ['message' => 'full_name is too long (max: 150 characters).'];
        }

        if (mb_strlen($data['student_number']) > 50) {
            http_response_code(400);
            return ['message' => 'student_number is too long (max: 50 characters).'];
        }

        if (strlen($data['password']) < 8) {
            http_response_code(400);
            return ['message' => 'The password must be at least 8 characters.'];
        }

        if (isset($data['confirm_password']) && $data['confirm_password'] !== $data['password']) {
            http_response_code(400);
            return ['message' => 'The password confirmation does not match.'];
        }

        $data = RequestUtils::normalizeContactFields($data);
        $preference = $data['default_contact_pref'] ?? 'email';

        if (!in_array($preference, ['email', 'sms'], true)) {
            http_response_code(400);
            return ['message' => 'Invalid default_contact_pref. Allowed values: email, sms.'];
        }

        if (empty($data['email']) && empty($data['phone_number'])) {
            http_response_code(400);
            return ['message' => 'Provide an email address or phone number.'];
        }

        if (!empty($data['email']) && !filter_var($data['email'], FILTER_VALIDATE_EMAIL)) {
            http_response_code(400);
            return ['message' => 'Invalid email provided.'];
        }

        if (!empty($data['phone_number']) && !preg_match('/^[0-9+\-]+$/', $data['phone_number'])) {
            http_response_code(400);
            return ['message' => 'Invalid phone number provided.'];
        }

        if ($preference === 'email' && empty($data['email'])) {
            http_response_code(400);
            return ['message' => 'An email address is required for email contact preference.'];
        }

        if ($preference === 'sms' && empty($data['phone_number'])) {
            http_response_code(400);
            return ['message' => 'A phone number is required for SMS contact preference.'];
        }

        return null;
    }
}
