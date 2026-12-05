<?php

class ClaimEvidenceService {
    public const QUESTIONS = [
        1 => 'Describe the item.',
        2 => 'Describe its physical characteristics.',
        3 => 'What was inside the item?',
        4 => 'List any unique identifiers.',
        5 => 'Do you have a receipt or other document? Describe it.',
        6 => 'Photo proof'
    ];

    private ClaimEvidenceRepository $claimEvidenceRepository;
    private ImageService $imageService;

    public function __construct(PDO $connection) {
        $this->claimEvidenceRepository = new ClaimEvidenceRepository($connection);
        $this->imageService = new ImageService($connection);
    }

    public function getQuestions(): array {
        $questions = [];

        foreach (self::QUESTIONS as $questionId => $label) {
            $questions[] = [
                'question_id' => $questionId,
                'label' => $label
            ];
        }

        return $questions;
    }

    public function getEvidenceForClaim(int $claimId, string $surface = 'admin'): array {
        $evidence = $this->claimEvidenceRepository->getByClaimId($claimId);

        foreach ($evidence as &$row) {
            $row['question'] = self::QUESTIONS[$row['question_id']] ?? null;
            $row['images'] = $this->imageService->getImageUrls(
                'claim-evidence',
                (int) $row['evidence_id'],
                $surface
            );
        }
        unset($row);

        return $evidence;
    }

    public function prepareEvidence(mixed $rawEvidence): array {
        if ($rawEvidence === null || $rawEvidence === '') {
            return [];
        }

        if (is_string($rawEvidence)) {
            $rawEvidence = json_decode($rawEvidence, true);
        }

        if (!is_array($rawEvidence)) {
            throw new InvalidArgumentException('evidence must be a JSON array.');
        }

        $prepared = [];
        $seenQuestionIds = [];

        foreach ($rawEvidence as $item) {
            if (!is_array($item)) {
                throw new InvalidArgumentException('Each evidence entry must be an object.');
            }

            $questionId = $item['question_id'] ?? null;
            $answer = $item['answer'] ?? null;

            if (!is_int($questionId) && !(is_string($questionId) && ctype_digit($questionId))) {
                throw new InvalidArgumentException('Each evidence entry needs a numeric question_id.');
            }

            $questionId = (int) $questionId;

            if (!array_key_exists($questionId, self::QUESTIONS)) {
                throw new InvalidArgumentException("Unknown evidence question_id: $questionId.");
            }

            if (isset($seenQuestionIds[$questionId])) {
                throw new InvalidArgumentException('Each evidence question can only be answered once.');
            }
            $seenQuestionIds[$questionId] = true;

            if ($answer !== null && !is_string($answer)) {
                throw new InvalidArgumentException('Evidence answers must be strings.');
            }

            if (is_string($answer)) {
                $answer = trim($answer);
            }

            if ($answer === '') {
                $answer = null;
            }

            if ($answer === null && $questionId !== 6) {
                throw new InvalidArgumentException('Evidence answers cannot be empty.');
            }

            if ($answer !== null && mb_strlen($answer) > 2000) {
                throw new InvalidArgumentException('An evidence answer is too long (max: 2000 characters).');
            }

            $prepared[] = [
                'question_id' => $questionId,
                'answer' => $answer
            ];
        }

        return $prepared;
    }

    public function saveEvidence(int $claimId, array $preparedEvidence): array {
        $savedRows = [];

        foreach ($preparedEvidence as $item) {
            $row = $this->claimEvidenceRepository->create(
                new ClaimEvidence(
                    claim_id: $claimId,
                    question_id: $item['question_id'],
                    answer: $item['answer']
                )
            );

            if (!$row) {
                throw new RuntimeException('Unable to save claim evidence.');
            }

            $savedRows[(int) $row['question_id']] = $row;
        }

        return $savedRows;
    }

    public function saveEvidenceImages(int $claimId, array $savedRows, array $validatedUploads): array {
        if (empty($validatedUploads)) {
            return [];
        }

        $photoRow = $savedRows[6] ?? null;

        if (!$photoRow) {
            $photoRow = $this->claimEvidenceRepository->create(
                new ClaimEvidence(
                    claim_id: $claimId,
                    question_id: 6,
                    answer: null
                )
            );

            if (!$photoRow) {
                throw new RuntimeException('Unable to save the photo evidence entry.');
            }

            $savedRows[6] = $photoRow;
        }

        return $this->imageService->saveUploads(
            'claim-evidence',
            (int) $photoRow['evidence_id'],
            $validatedUploads
        );
    }
}
