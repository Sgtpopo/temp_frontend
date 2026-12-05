<?php

class LostReportService {
    private PDO $connection;
    private LostReportRepository $lostReportRepository;
    private CategoryRepository $categoryRepository;
    private LocationRepository $locationRepository;

    private PotentialMatchService $potentialMatchService;
    private SMSService $smsService;
    private EmailService $emailService;
    private ImageService $imageService;
    private NotificationService $notificationService;

    public function __construct(PDO $connection) {
        $this->connection = $connection;
        $this->lostReportRepository = new LostReportRepository($connection);
        $this->categoryRepository = new CategoryRepository($connection);
        $this->locationRepository = new LocationRepository($connection);
        $this->potentialMatchService = new PotentialMatchService($connection);
        $this->smsService = new SMSService($connection);
        $this->emailService = new EmailService($connection);
        $this->imageService = new ImageService($connection);
        $this->notificationService = new NotificationService($connection);
    }

    public function getAllLostReports(): array {
        $reports = $this->lostReportRepository->getAll();
        return $this->imageService->attachImageUrls('lost-reports', $reports, 'lost_report_id', 'admin');
    }

    public function getMyLostReports(int $userId): array {
        $reports = $this->lostReportRepository->getByUserId($userId);
        return $this->imageService->attachImageUrls('lost-reports', $reports, 'lost_report_id', 'public');
    }

    public function getMyLostReportById(int $reportId, int $userId): array {
        $report = $this->lostReportRepository->getById($reportId);

        if (!$report || (int) $report['user_id'] !== $userId) {
            http_response_code(404);
            return ['message' => 'Lost report not found.'];
        }

        return $this->imageService->attachImageUrls('lost-reports', [$report], 'lost_report_id', 'public')[0];
    }

    public function getLostReportById(int $id): array {
        $success = $this->lostReportRepository->getById($id);
        $failure = RequestUtils::handleFindFailure($success);

        if ($failure) return $failure;

        return $this->imageService->attachImageUrls('lost-reports', [$success], 'lost_report_id', 'admin')[0];
    }

    public function updateLostReport(int $reportId, array $data): array {
        $report = $this->lostReportRepository->getById($reportId);
        if (!$report) {
            http_response_code(404);
            return ['message' => 'Lost report not found.'];
        }

        $allowedFields = [
            'category_id', 'location_id', 'title', 'description',
            'date_lost', 'time_lost', 'status'
        ];

        foreach (array_keys($data) as $field) {
            if (!in_array($field, $allowedFields, true)) {
                http_response_code(400);
                return ['message' => "Unexpected field: $field"];
            }
        }

        $validationError = RequestUtils::validateGeneralFields($data);
        if ($validationError) return $validationError;

        $validationError = RequestUtils::validateDateTimeFields($data);
        if ($validationError) return $validationError;

        $validationError = RequestUtils::validateNoFutureDateTimeFields($data, $report);
        if ($validationError) return $validationError;

        if (isset($data['category_id'])) {
            $category = $this->categoryRepository->getById((int) $data['category_id']);

            if (!$category) {
                http_response_code(400);
                return ['message' => 'Invalid category_id provided.'];
            }
        }

        if (isset($data['location_id'])) {
            $location = $this->locationRepository->getById((int) $data['location_id']);

            if (!$location) {
                http_response_code(400);
                return ['message' => 'Invalid location_id provided.'];
            }
        }

        if (array_key_exists('status', $data)) {
            $allowedStatuses = ['active', 'resolved', 'cancelled'];
            if (!is_string($data['status']) || !in_array($data['status'], $allowedStatuses, true)) {
                http_response_code(400);
                return ['message' => 'Invalid status provided. Allowed values: active, resolved, cancelled.'];
            }
        }

        try {
            $this->connection->beginTransaction();
            $success = $this->lostReportRepository->update($reportId, $data);
            $matchesRefreshed = 0;
            $matchesSaved = null;

            if ($success) {
                $updatedReport = $this->lostReportRepository->getById($reportId);

                if ($updatedReport) {
                    if (
                        $report['status'] !== 'cancelled' &&
                        $updatedReport['status'] === 'cancelled'
                    ) {
                        $this->notifyLostReportCancellation($updatedReport);
                    }

                    if ($updatedReport['status'] !== 'active') {
                        $this->potentialMatchService->deleteByReportId($reportId);
                        $matchesRefreshed = 2;
                    } elseif (
                        $report['status'] !== 'active' ||
                        $this->potentialMatchService->hasMatchingFieldsChanged($data, $report)
                    ) {
                        $this->potentialMatchService->deleteByReportId($reportId);
                        $matchesSaved = $this->potentialMatchService->findPotentialMatches($updatedReport);
                        $matchesRefreshed = 1;
                    }
                }
            }

            if ($success) {
                $this->connection->commit();
            } else {
                $this->connection->rollBack();
            }
        } catch (SemanticMatchException $error) {
            if ($this->connection->inTransaction()) {
                $this->connection->rollBack();
            }

            error_log('[semantic] ' . $error->getMessage());
            http_response_code(503);
            return ['message' => 'The matching service is unavailable, so the lost report was not updated. Please try again shortly.'];
        } catch (Throwable $error) {
            if ($this->connection->inTransaction()) {
                $this->connection->rollBack();
            }

            error_log($error->getMessage());
            http_response_code(500);
            return ['message' => 'Failed to update lost report.'];
        }

        return RequestUtils::handleUpdateFailure($success, $matchesRefreshed, $matchesSaved);
    }

    public function createLostReport(array $data, array $uploads, int $userId): array {
        $validationError = RequestUtils::validateRequiredFields(
            $data,
            LostReport::class,
            ['user_id', 'report_code', 'description', 'date_lost', 'time_lost']
        );
        if ($validationError) return $validationError;

        $validationError = RequestUtils::validateGeneralFields($data);
        if ($validationError) return $validationError;

        $validationError = RequestUtils::validateDateTimeFields($data);
        if ($validationError) return $validationError;

        $validationError = RequestUtils::validateNoFutureDateTimeFields($data);
        if ($validationError) return $validationError;

        try {
            $validatedUploads = $this->imageService->validateUploads($uploads);
        } catch (InvalidArgumentException $error) {
            http_response_code(400);
            return ['message' => $error->getMessage()];
        }

        if (!$this->categoryRepository->getById((int) $data['category_id'])) {
            http_response_code(400);
            return ['message' => 'Invalid category_id provided.'];
        }

        if (!$this->locationRepository->getById((int) $data['location_id'])) {
            http_response_code(400);
            return ['message' => 'Invalid location_id provided.'];
        }

        $report = new LostReport(
            user_id: $userId,
            category_id: (int) $data['category_id'],
            location_id: (int) $data['location_id'],
            report_code: $this->generateReportCode(),
            title: $data['title'],
            description: ($data['description'] ?? '') === '' ? null : $data['description'],
            date_lost: ($data['date_lost'] ?? '') === '' ? null : $data['date_lost'],
            time_lost: ($data['time_lost'] ?? '') === '' ? null : $data['time_lost']
        );

        $savedStorageKeys = [];

        try {
            $this->connection->beginTransaction();
            $createdReport = $this->lostReportRepository->create($report);

            if (!$createdReport) {
                $this->connection->rollBack();
                return RequestUtils::handleCreateFailure(false);
            }

            $savedStorageKeys = $this->imageService->saveUploads(
                'lost-reports',
                (int) $createdReport['lost_report_id'],
                $validatedUploads
            );

            $matchesSaved = $this->potentialMatchService->findPotentialMatches($createdReport);

            $this->connection->commit();
        } catch (SemanticMatchException $error) {
            if ($this->connection->inTransaction()) {
                $this->connection->rollBack();
            }

            $this->imageService->deleteStoredFiles($savedStorageKeys);
            error_log('[semantic] ' . $error->getMessage());
            http_response_code(503);
            return ['message' => 'The matching service is unavailable, so the lost report was not saved. Please try again shortly.'];
        } catch (Throwable $error) {
            if ($this->connection->inTransaction()) {
                $this->connection->rollBack();
            }

            $this->imageService->deleteStoredFiles($savedStorageKeys);
            error_log($error->getMessage());
            http_response_code(500);
            return ['message' => 'Failed to create lost report and save its images.'];
        }

        $this->notifyLostReportCreation($createdReport);

        $response = RequestUtils::handleCreateFailure(true, $matchesSaved);
        $response['report_code'] = $createdReport['report_code'];
        $response['lost_report'] = $this->imageService->attachImageUrls(
            'lost-reports',
            [$createdReport],
            'lost_report_id',
            'public'
        )[0];

        return $response;
    }
    
    public function getLostReportImageFile(int $imageId, int $userId): array|false {
        $report = $this->lostReportRepository->getByImageId($imageId);

        if (!$report || (int) $report['user_id'] !== $userId) {
            return false;
        }

        return $this->imageService->getImageFile('lost-reports', $imageId);
    }

    public function cancelLostReportById(int $reportId, int $userId): array {
        $report = $this->lostReportRepository->getById($reportId);

        if (
            !$report ||
            $report['status'] !== 'active' ||
            (int) $report['user_id'] !== $userId
        ) {
            http_response_code(404);
            return ['message' => 'Active lost report not found.'];
        }

        return $this->updateLostReport($reportId, ['status' => 'cancelled']);
    }


    // Private helper methods --------------------------------
    private function generateReportCode(): string {
        do {
            $code = 'LR-' . date('Y') . '-' . random_int(100000, 999999);
        } while ($this->lostReportRepository->codeExists($code));
        return $code;
    }

    private function notifyLostReportCreation(array $report): void {
        $this->notificationService->notify(
            (int) $report['user_id'],
            "Your lost report {$report['report_code']} has been created."
        );

        if ($report['contact_preference'] === 'sms' && !empty($report['phone_number'])) {
            $smsResult = $this->smsService->sendSMSLostReportCreation($report);
            error_log('TextBee lost-report creation response: ' . json_encode($smsResult));
        } elseif ($report['contact_preference'] === 'email' && !empty($report['email'])) {
            $emailResult = $this->emailService->sendEmailLostReportCreation($report);
            error_log('EmailJS lost-report creation response: ' . json_encode($emailResult));
        }
    }

    private function notifyLostReportCancellation(array $report): void {
        $this->notificationService->notify(
            (int) $report['user_id'],
            "Your lost report {$report['report_code']} has been cancelled."
        );

        if ($report['contact_preference'] === 'sms' && !empty($report['phone_number'])) {
            $smsResult = $this->smsService->sendSMSLostReportCancellation($report);
            error_log('TextBee lost-report cancellation response: ' . json_encode($smsResult));
        } elseif ($report['contact_preference'] === 'email' && !empty($report['email'])) {
            $emailResult = $this->emailService->sendEmailLostReportCancellation($report);
            error_log('EmailJS lost-report cancellation response: ' . json_encode($emailResult));
        }
    }
}
