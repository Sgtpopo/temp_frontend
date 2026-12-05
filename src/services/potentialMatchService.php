<?php

class PotentialMatchService {
    private PotentialMatchRepository $potentialMatchRepository;
    private ItemRepository $itemRepository;
    private LostReportRepository $lostReportRepository;
    private SMSService $smsService;
    private EmailService $emailService;
    private ImageService $imageService;
    private NotificationService $notificationService;
    private SemanticMatchClient $semanticMatchClient;

    private const MATCH_THRESHOLD = 60;

    public function __construct(PDO $connection) {
        $this->potentialMatchRepository = new PotentialMatchRepository($connection);
        $this->itemRepository = new ItemRepository($connection);
        $this->lostReportRepository = new LostReportRepository($connection);
        $this->smsService = new SMSService($connection);
        $this->emailService = new EmailService($connection);
        $this->imageService = new ImageService($connection);
        $this->notificationService = new NotificationService($connection);
        $this->semanticMatchClient = new SemanticMatchClient($connection);
    }

    public function getAllPotentialMatches(): array {
        return $this->potentialMatchRepository->getAll();
    }

    public function getPotentialMatchById(int $id): array {
        $success = $this->potentialMatchRepository->getById($id);
        return RequestUtils::handleFindFailure($success) ?? $success;
    }

    public function getPotentialMatchesByReportCode(string $reportCode, ?int $userId = null, string $surface = 'admin'): array {
        $report = $this->lostReportRepository->getByCode($reportCode);
        $failure = RequestUtils::handleFindFailure($report);

        if ($failure) {
            return $failure;
        }

        if ($userId !== null && (int) $report['user_id'] !== $userId) {
            http_response_code(404);
            return ['message' => 'Resource not found.'];
        }

        $matches = $this->potentialMatchRepository->getByReportCode($reportCode);
        return $this->imageService->attachImageUrls('items', $matches, 'item_id', $surface);
    }

    public function deleteByReportCodeAndMatchId(string $reportCode, int $matchId, ?int $userId = null): array {
        $report = $this->lostReportRepository->getByCode($reportCode);
        $failure = RequestUtils::handleFindFailure($report);

        if ($failure) {
            return $failure;
        }

        if ($userId !== null && (int) $report['user_id'] !== $userId) {
            http_response_code(403);
            return ['message' => 'You do not have permission to change this lost report.'];
        }

        if (!$this->potentialMatchRepository->deleteByIdAndReportCode($matchId, $reportCode)) {
            return ['message' => 'Potential match not found.'];
        }

        return ['message' => 'Potential match removed successfully.'];
    }

    public function getPotentialMatchesByReportId(int $reportId, ?int $userId = null, string $surface = 'admin'): array {
        $report = $this->lostReportRepository->getById($reportId);
        $failure = RequestUtils::handleFindFailure($report);

        if ($failure) {
            return $failure;
        }

        if ($userId !== null && (int) $report['user_id'] !== $userId) {
            http_response_code(404);
            return ['message' => 'Resource not found.'];
        }

        $matches = $this->potentialMatchRepository->getByReportId($reportId);
        return $this->imageService->attachImageUrls('items', $matches, 'item_id', $surface);
    }

    public function deleteByReportIdAndMatchId(int $reportId, int $matchId, ?int $userId = null): array {
        $report = $this->lostReportRepository->getById($reportId);
        $failure = RequestUtils::handleFindFailure($report);

        if ($failure) {
            return $failure;
        }

        if ($userId !== null && (int) $report['user_id'] !== $userId) {
            http_response_code(404);
            return ['message' => 'Resource not found.'];
        }

        if (!$this->potentialMatchRepository->deleteByIdAndReportId($matchId, $reportId)) {
            return ['message' => 'Potential match not found.'];
        }

        return ['message' => 'Potential match removed successfully.'];
    }

    public function deleteByReportId(int $reportId): void {
        $this->potentialMatchRepository->deleteByReportId($reportId);
    }
    
    public function deleteByItemId(int $itemId): void {
        $this->potentialMatchRepository->deleteByItemId($itemId);
    }

    public function findPotentialMatches(array $lostReport): int {
        $this->semanticMatchClient->assertAvailable();

        $dateLost = $lostReport['date_lost'] ?? null;

        if ($dateLost) {
            $items = $this->itemRepository->getEligibleItems($dateLost);
        } else {
            $items = $this->itemRepository->getAllUnclaimedItems();
        }

        $candidates = count($items);
        $qualifying = $this->scoreCandidates(
            $items,
            fn (array $item): float => $this->scorePair($lostReport, $item)
        );

        $matchesSaved = 0;

        foreach ($qualifying as $match) {
            $item = $match['candidate'];

            if ($this->potentialMatchRepository->create(
                    $lostReport['lost_report_id'],
                    $item['item_id'],
                    round($match['score'], 2)
                )) {
                $matchesSaved++;
                error_log(sprintf(
                    '[match] report=%d item=%d score=%.2f',
                    (int) $lostReport['lost_report_id'],
                    (int) $item['item_id'],
                    $match['score']
                ));
                $this->notifyPotentialMatch($lostReport, $item);
            }
        }

        error_log(sprintf(
            '[match] report=%d saved=%d candidates=%d',
            (int) $lostReport['lost_report_id'],
            $matchesSaved,
            $candidates
        ));

        return $matchesSaved;
    }

    public function findPotentialReports(array $item): int {
        $this->semanticMatchClient->assertAvailable();

        $dateFound = $item['date_found'] ?? null;

        if ($dateFound) {
            $reports = $this->lostReportRepository->getEligibleReports($dateFound);
        } else {
            $reports = $this->lostReportRepository->getAllActiveReports();
        }

        $candidates = count($reports);
        $qualifying = $this->scoreCandidates(
            $reports,
            fn (array $report): float => $this->scorePair($report, $item)
        );

        $matchesSaved = 0;

        foreach ($qualifying as $match) {
            $report = $match['candidate'];

            if ($this->potentialMatchRepository->create(
                    $report['lost_report_id'],
                    $item['item_id'],
                    round($match['score'], 2)
                )) {
                $matchesSaved++;
                error_log(sprintf(
                    '[match] item=%d report=%d score=%.2f',
                    (int) $item['item_id'],
                    (int) $report['lost_report_id'],
                    $match['score']
                ));
                $this->notifyPotentialMatch($report, $item);
            }
        }

        error_log(sprintf(
            '[match] item=%d saved=%d candidates=%d',
            (int) $item['item_id'],
            $matchesSaved,
            $candidates
        ));

        return $matchesSaved;
    }

    /**
     * Score every candidate before any row or notification is written, so a
     * mid-pass service failure cannot leave partial results behind.
     *
     * @return array<int, array{candidate: array, score: float}>
     */
    private function scoreCandidates(array $candidates, callable $score): array {
        $qualifying = [];

        foreach ($candidates as $candidate) {
            $candidateScore = $score($candidate);

            if ($candidateScore >= self::MATCH_THRESHOLD) {
                $qualifying[] = ['candidate' => $candidate, 'score' => $candidateScore];
            }
        }

        return $qualifying;
    }

    private function notifyPotentialMatch(array $lostReport, array $item): void {
        if (!empty($lostReport['user_id'])) {
            $this->notificationService->notifyPotentialMatch(
                (int) $lostReport['user_id'],
                $item['title'],
                $lostReport['report_code']
            );
        }

        $contactPreference = $lostReport['contact_preference'] ?? null;

        if ($contactPreference === 'sms' && !empty($lostReport['phone_number'])) {
            $result = $this->smsService->sendSMSPotentialMatchNotification($lostReport, $item);
            error_log('TextBee SMS response: ' . json_encode($result));
        } elseif ($contactPreference === 'email' && !empty($lostReport['email'])) {
            $result = $this->emailService->sendEmailPotentialMatchNotification($lostReport, $item);
            error_log('EmailJS response: ' . json_encode($result));
        }
    }

    public function hasMatchingFieldsChanged(array $data, array $existingData): bool {
        $matchingFields = [
            'title',
            'description',
            'category_id',
            'location_id',
            'date_lost',
            'date_found'
        ];

        foreach ($matchingFields as $field) {
            if (array_key_exists($field, $data) && $data[$field] != $existingData[$field]) {
                return true;
            }
        }
        return false;
    }


    // Private helper methods --------------------------------
    private function scorePair(array $lostReport, array $item): float {
        return $this->semanticMatchClient->score($lostReport, $item);
    }
}
