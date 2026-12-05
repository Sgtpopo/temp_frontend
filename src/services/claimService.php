<?php

class ClaimService {
    private PDO $connection;
    private ClaimRepository $claimRepository;
    private ItemRepository $itemRepository;
    private SMSService $smsService;
    private EmailService $emailService;
    private ImageService $imageService;
    private NotificationService $notificationService;
    private ClaimEvidenceService $claimEvidenceService;
    private PotentialMatchService $potentialMatchService;

    public function __construct(PDO $connection) {
        $this->connection = $connection;
        $this->claimRepository = new ClaimRepository($connection);
        $this->itemRepository = new ItemRepository($connection);
        $this->smsService = new SMSService($connection);
        $this->emailService = new EmailService($connection);
        $this->imageService = new ImageService($connection);
        $this->notificationService = new NotificationService($connection);
        $this->claimEvidenceService = new ClaimEvidenceService($connection);
        $this->potentialMatchService = new PotentialMatchService($connection);
    }

    public function getAllClaims(): array {
        $claims = $this->claimRepository->getAll();
        return $this->imageService->attachImageUrls('claims', $claims, 'claim_id', 'admin');
    }

    public function getMyClaims(int $userId): array {
        $claims = $this->claimRepository->getByUserId($userId);
        return $this->imageService->attachImageUrls('claims', $claims, 'claim_id', 'public');
    }

    public function getClaimById(int $id, string $surface = 'admin', ?int $userId = null): array {
        $claim = $this->claimRepository->getById($id);

        if ($claim && $userId !== null && (int) $claim['user_id'] !== $userId) {
            http_response_code(404);
            return ['message' => 'Resource not found.'];
        }

        $failure = RequestUtils::handleFindFailure($claim);

        if ($failure) return $failure;

        $claim = $this->imageService->attachImageUrls('claims', [$claim], 'claim_id', $surface)[0];
        $claim['evidence'] = $this->claimEvidenceService->getEvidenceForClaim($id, $surface);
        return $claim;
    }

    public function updateClaim(int $claimId, array $data, ?int $reviewedBy = null): array {
        $claim = $this->claimRepository->getById($claimId);
        if (!$claim) {
            http_response_code(404);
            return ['message' => 'Claim not found.'];
        }

        $allowedFields = ['status'];
        foreach (array_keys($data) as $field) {
            if (!in_array($field, $allowedFields, true)) {
                http_response_code(400);
                return ['message' => "Unexpected field: $field"];
            }
        }

        if (array_key_exists('status', $data)) {
            $allowedStatuses = ['pending', 'approved', 'rejected'];
            if (!is_string($data['status']) || !in_array($data['status'], $allowedStatuses, true)) {
                http_response_code(400);
                return ['message' => 'Invalid status provided. Allowed values: pending, approved, rejected.'];
            }
        }

        if (empty($data)) {
            http_response_code(400);
            return ['message' => 'No changes provided.'];
        }

        if ($data['status'] !== 'pending') {
            $data['reviewed_by'] = $reviewedBy;
            $data['reviewed_at'] = date('Y-m-d H:i:s');
        } else {
            $data['reviewed_by'] = null;
            $data['reviewed_at'] = null;
        }

        $success = $this->claimRepository->update($claimId, $data);

        if (!$success) {
            return RequestUtils::handleUpdateFailure(false);
        }

        $updatedClaim = $this->claimRepository->getById($claimId);
        $statusChanged = array_key_exists('status', $data) && $data['status'] !== $claim['status'];

        if ($updatedClaim && $statusChanged) {
            if (in_array($updatedClaim['status'], ['approved', 'rejected'], true)) {
                $this->purgeStudentIdImage((int) $updatedClaim['user_id']);
            }

            $this->notifyClaimStatus($updatedClaim);

            if ($updatedClaim['status'] === 'approved' && !empty($updatedClaim['item_id'])) {
                $this->itemRepository->update((int) $updatedClaim['item_id'], ['status' => 'claimed']);
                $this->potentialMatchService->deleteByItemId((int) $updatedClaim['item_id']);
            }
        }

        return RequestUtils::handleUpdateFailure(true);
    }

    public function createClaim(
        array $data,
        array $uploads,
        array $evidenceUploads,
        int $userId
    ): array {
        $rawEvidence = $data['evidence'] ?? [];
        unset($data['evidence']);

        $validationError = RequestUtils::validateRequiredFields(
            $data,
            Claim::class,
            ['user_id', 'claim_code']
        );
        if ($validationError) return $validationError;

        try {
            $preparedEvidence = $this->claimEvidenceService->prepareEvidence($rawEvidence);
        } catch (InvalidArgumentException $error) {
            http_response_code(400);
            return ['message' => $error->getMessage()];
        }

        try {
            $validatedUploads = $this->imageService->validateUploads($uploads);
            $validatedEvidenceUploads = $this->imageService->validateUploads($evidenceUploads);
        } catch (InvalidArgumentException $error) {
            http_response_code(400);
            return ['message' => $error->getMessage()];
        }

        if (empty($preparedEvidence) && empty($validatedEvidenceUploads)) {
            http_response_code(400);
            return ['message' => 'Provide at least one ownership answer or a photo proof.'];
        }

        $item = $this->itemRepository->getById((int) $data['item_id']);
        if (!$item || $item['status'] !== 'unclaimed') {
            http_response_code(400);
            return ['message' => 'Item does not exist or is not eligible to be claimed.'];
        }

        if ($this->claimRepository->hasPendingClaim($userId, (int) $data['item_id'])) {
            http_response_code(409);
            return ['message' => 'You already have a pending claim for this item.'];
        }

        $claim = new Claim(
            user_id: $userId,
            item_id: (int) $data['item_id'],
            claim_code: $this->generateClaimCode()
        );

        $savedStorageKeys = [];

        try {
            $this->connection->beginTransaction();
            $success = $this->claimRepository->create($claim);

            if (!$success) {
                $this->connection->rollBack();
                return RequestUtils::handleCreateFailure(false);
            }

            $createdClaim = $this->claimRepository->getByCode($claim->getClaimCode());
            if (!$createdClaim) {
                throw new RuntimeException('Unable to retrieve the created claim.');
            }

            $savedStorageKeys = $this->imageService->saveUploads(
                'claims',
                (int) $createdClaim['claim_id'],
                $validatedUploads
            );

            $evidenceRows = $this->claimEvidenceService->saveEvidence(
                (int) $createdClaim['claim_id'],
                $preparedEvidence
            );

            $evidenceStorageKeys = $this->claimEvidenceService->saveEvidenceImages(
                (int) $createdClaim['claim_id'],
                $evidenceRows,
                $validatedEvidenceUploads
            );

            $savedStorageKeys = array_merge($savedStorageKeys, $evidenceStorageKeys);
            $this->connection->commit();
        } catch (Throwable $error) {
            if ($this->connection->inTransaction()) {
                $this->connection->rollBack();
            }

            $this->imageService->deleteStoredFiles($savedStorageKeys);
            error_log($error->getMessage());
            http_response_code(500);
            return ['message' => 'Failed to create claim and save its evidence.'];
        }

        $this->notifyClaimCreation($createdClaim);

        $response = RequestUtils::handleCreateFailure(true);
        $response['claim_code'] = $createdClaim['claim_code'];
        $response['claim'] = $this->getClaimById((int) $createdClaim['claim_id'], 'public');

        return $response;
    }

    public function getEvidenceQuestions(): array {
        return $this->claimEvidenceService->getQuestions();
    }

    public function getClaimImageFile(int $imageId, int $userId): array|false {
        $claim = $this->claimRepository->getByImageId($imageId);

        if (!$claim || (int) $claim['user_id'] !== $userId) {
            return false;
        }

        return $this->imageService->getImageFile('claims', $imageId);
    }

    public function getEvidenceImageFile(int $imageId, int $userId): array|false {
        $claim = $this->claimRepository->getByEvidenceImageId($imageId);

        if (!$claim || (int) $claim['user_id'] !== $userId) {
            return false;
        }

        return $this->imageService->getImageFile('claim-evidence', $imageId);
    }


    // Private helper methods --------------------------------
    private function generateClaimCode(): string {
        do {
            $code = 'CLM-' . date('Y') . '-' . random_int(100000, 999999);
        } while ($this->claimRepository->codeExists($code));
        return $code;
    }

    private function purgeStudentIdImage(int $userId): void {
        try {
            $this->imageService->purgeStudentIdImage($userId);
        } catch (Throwable $error) {
            error_log('Student ID purge failed after claim handling: ' . $error->getMessage());
        }
    }

    private function notifyClaimCreation(array $claim): void {
        $this->notificationService->notify(
            (int) $claim['user_id'],
            "Your claim {$claim['claim_code']} has been submitted and is pending review."
        );

        if ($claim['contact_preference'] === 'sms' && !empty($claim['phone_number'])) {
            $smsResult = $this->smsService->sendSMSClaimCreation($claim);
            error_log('TextBee claim creation response: ' . json_encode($smsResult));
        } elseif ($claim['contact_preference'] === 'email' && !empty($claim['email'])) {
            $emailResult = $this->emailService->sendEmailClaimCreation($claim);
            error_log('EmailJS claim creation response: ' . json_encode($emailResult));
        }
    }

    private function notifyClaimStatus(array $claim): void {
        $this->notificationService->notifyClaimStatus(
            (int) $claim['user_id'],
            $claim['claim_code'],
            $claim['status']
        );

        if ($claim['contact_preference'] === 'sms' && !empty($claim['phone_number'])) {
            if ($claim['status'] === 'approved') {
                $smsResult = $this->smsService->sendSMSClaimApproval($claim);
            } elseif ($claim['status'] === 'rejected') {
                $smsResult = $this->smsService->sendSMSClaimRejection($claim);
            } else {
                return;
            }

            error_log('TextBee claim status response: ' . json_encode($smsResult));
        } elseif ($claim['contact_preference'] === 'email' && !empty($claim['email'])) {
            if ($claim['status'] === 'approved') {
                $emailResult = $this->emailService->sendEmailClaimApproval($claim);
            } elseif ($claim['status'] === 'rejected') {
                $emailResult = $this->emailService->sendEmailClaimRejection($claim);
            } else {
                return;
            }

            error_log('EmailJS claim status response: ' . json_encode($emailResult));
        }
    }
}
