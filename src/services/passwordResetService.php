<?php

class PasswordResetService {
    private const TOKEN_TTL_MINUTES = 10;

    private PDO $connection;
    private UserRepository $userRepository;
    private PasswordResetRepository $passwordResetRepository;
    private EmailService $emailService;
    private SMSService $smsService;

    public function __construct(PDO $connection) {
        $this->connection = $connection;
        $this->userRepository = new UserRepository($connection);
        $this->passwordResetRepository = new PasswordResetRepository($connection);
        $this->emailService = new EmailService($connection);
        $this->smsService = new SMSService($connection);
    }

    public function requestReset(array $data): array {
        $identifier = $data['identifier'] ?? $data['email'] ?? $data['student_number'] ?? null;

        if (!is_string($identifier) || trim($identifier) === '') {
            http_response_code(400);
            return ['message' => 'Provide your email address or student number.'];
        }

        $identifier = trim($identifier);
        $genericResponse = [
            'message' => 'If an approved account matches that email or student number, a password reset code has been sent.'
        ];

        $user = $this->userRepository->getByEmail($identifier);

        if (!$user) {
            $user = $this->userRepository->getByStudentNumber($identifier);
        }

        // Keep the response identical for unknown, pending, and rejected
        // accounts so the endpoint cannot be used to enumerate students.
        if (!$user || $user['registration_status'] !== 'approved') {
            return $genericResponse;
        }

        $token = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        $tokenHash = hash('sha256', $token);
        $userId = (int) $user['user_id'];

        try {
            $this->connection->beginTransaction();
            $this->passwordResetRepository->invalidateActiveForUser($userId);

            if (!$this->passwordResetRepository->create($userId, $tokenHash, self::TOKEN_TTL_MINUTES)) {
                $this->connection->rollBack();
                http_response_code(500);
                return ['message' => 'Unable to start the password reset.'];
            }

            $this->connection->commit();
        } catch (Throwable $error) {
            if ($this->connection->inTransaction()) {
                $this->connection->rollBack();
            }

            error_log('Password reset request failed: ' . $error->getMessage());
            http_response_code(500);
            return ['message' => 'Unable to start the password reset.'];
        }

        $this->sendResetCode($user, $token);

        return $genericResponse;
    }

    public function resetPassword(array $data): array {
        $token = $data['token'] ?? $data['code'] ?? null;
        $password = $data['password'] ?? null;
        $confirmPassword = $data['confirm_password'] ?? null;

        if (!is_string($token) || trim($token) === '') {
            http_response_code(400);
            return ['message' => 'A password reset code is required.'];
        }

        if (!is_string($password) || strlen($password) < 8) {
            http_response_code(400);
            return ['message' => 'The new password must be at least 8 characters.'];
        }

        if ($confirmPassword !== null && $confirmPassword !== $password) {
            http_response_code(400);
            return ['message' => 'The new password confirmation does not match.'];
        }

        $tokenHash = hash('sha256', trim($token));
        $reset = $this->passwordResetRepository->getActiveByHash($tokenHash);

        if (!$reset) {
            http_response_code(400);
            return ['message' => 'Invalid or expired password reset code.'];
        }

        $user = $this->userRepository->getById((int) $reset['user_id']);

        if (!$user || $user['registration_status'] !== 'approved') {
            http_response_code(400);
            return ['message' => 'Invalid or expired password reset code.'];
        }

        $userId = (int) $user['user_id'];
        $tokenId = (int) $reset['password_reset_token_id'];

        try {
            $this->connection->beginTransaction();

            if (!$this->userRepository->update($userId, [
                'password' => password_hash($password, PASSWORD_DEFAULT)
            ])) {
                $this->connection->rollBack();
                return RequestUtils::handleUpdateFailure(false);
            }

            if (!$this->passwordResetRepository->markUsed($tokenId)) {
                $this->connection->rollBack();
                http_response_code(400);
                return ['message' => 'Invalid or expired password reset code.'];
            }

            // A successful reset invalidates every other outstanding code.
            $this->passwordResetRepository->invalidateActiveForUser($userId);

            $this->connection->commit();
        } catch (Throwable $error) {
            if ($this->connection->inTransaction()) {
                $this->connection->rollBack();
            }

            error_log('Password reset failed: ' . $error->getMessage());
            http_response_code(500);
            return ['message' => 'Unable to reset the password.'];
        }

        return [
            'message' => 'Password reset successfully. You can now log in with your new password.'
        ];
    }

    private function sendResetCode(array $user, string $token): void {
        $preference = $user['default_contact_pref'] ?? 'email';
        $channels = $preference === 'sms' ? ['sms', 'email'] : ['email', 'sms'];

        foreach ($channels as $channel) {
            if ($channel === 'email' && empty($user['email'])) {
                continue;
            }

            if ($channel === 'sms' && empty($user['phone_number'])) {
                continue;
            }

            try {
                $result = $channel === 'email'
                    ? $this->emailService->sendEmailPasswordReset($user, $token, self::TOKEN_TTL_MINUTES)
                    : $this->smsService->sendSMSPasswordReset($user, $token, self::TOKEN_TTL_MINUTES);

                error_log('Password reset notification response: ' . json_encode($result));

                if (!empty($result['success'])) {
                    return;
                }
            } catch (Throwable $error) {
                error_log('Password reset notification failed: ' . $error->getMessage());
            }
        }

        error_log('Password reset code was created but no notification channel delivered it for user ' . (int) $user['user_id']);
    }
}
