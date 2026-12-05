<?php

class AccountReviewService {
    private UserRepository $userRepository;
    private NotificationService $notificationService;
    private EmailService $emailService;
    private SMSService $smsService;
    private ImageService $imageService;

    public function __construct(PDO $connection) {
        $this->userRepository = new UserRepository($connection);
        $this->notificationService = new NotificationService($connection);
        $this->emailService = new EmailService($connection);
        $this->smsService = new SMSService($connection);
        $this->imageService = new ImageService($connection);
    }

    public function getPendingRegistrations(): array {
        return $this->userRepository->getPending();
    }

    public function approve(int $userId, int $reviewerId): array {
        return $this->review($userId, 'approved', $reviewerId);
    }

    public function reject(int $userId, int $reviewerId): array {
        return $this->review($userId, 'rejected', $reviewerId);
    }

    private function review(int $userId, string $status, int $reviewerId): array {
        $user = $this->userRepository->getById($userId);
        $failure = RequestUtils::handleFindFailure($user);

        if ($failure) return $failure;

        if ($user['registration_status'] !== 'pending') {
            http_response_code(409);
            return ['message' => 'This registration has already been reviewed.'];
        }

        $conn = $this->userRepository->getConnection();
        $updatedUser = null;

        try {
            $conn->beginTransaction();

            if (!$this->userRepository->updateRegistrationStatus($userId, $status, $reviewerId)) {
                $conn->rollBack();
                return RequestUtils::handleUpdateFailure(false);
            }

            // Create in-app notification within the same transaction
            $this->notificationService->notify(
                $userId,
                $status === 'approved'
                    ? 'Your student registration has been approved.'
                    : 'Your student registration was rejected. You may register again.'
            );

            $conn->commit();
            $updatedUser = $this->userRepository->getById($userId);
        } catch (Throwable $error) {
            if ($conn->inTransaction()) {
                $conn->rollBack();
            }
            error_log('Account review transaction failed: ' . $error->getMessage());
            http_response_code(500);
            return ['message' => 'Failed to process the registration review.'];
        }

        if ($updatedUser) {
            $this->purgeStudentIdImage($userId);
            $this->notifyDecisionExternal($updatedUser, $status);
        }

        return [
            'message' => $status === 'approved'
                ? 'Student registration approved.'
                : 'Student registration rejected.',
            'user' => $updatedUser
        ];
    }

    private function purgeStudentIdImage(int $userId): void {
        try {
            $this->imageService->purgeStudentIdImage($userId);
        } catch (Throwable $error) {
            error_log('Student ID purge failed after account review: ' . $error->getMessage());
        }
    }

    private function notifyDecisionExternal(array $user, string $status): void {
        try {
            if ($user['default_contact_pref'] === 'sms' && !empty($user['phone_number'])) {
                $result = $status === 'approved'
                    ? $this->smsService->sendSMSAccountApproval($user)
                    : $this->smsService->sendSMSAccountRejection($user);
                error_log('TextBee account review response: ' . json_encode($result));
            } elseif ($user['default_contact_pref'] === 'email' && !empty($user['email'])) {
                $result = $status === 'approved'
                    ? $this->emailService->sendEmailAccountApproval($user)
                    : $this->emailService->sendEmailAccountRejection($user);
                error_log('EmailJS account review response: ' . json_encode($result));
            }
        } catch (Throwable $error) {
            error_log('Account review external notification failed: ' . $error->getMessage());
        }
    }
}
