<?php

class ClaimEvidence {
    private int $claim_id;
    private int $question_id;
    private ?string $answer;

    public function __construct(
        int $claim_id,
        int $question_id,
        ?string $answer
    ) {
        $this->claim_id = $claim_id;
        $this->question_id = $question_id;
        $this->answer = $answer;
    }

    public function getClaimId(): int {
        return $this->claim_id;
    }

    public function getQuestionId(): int {
        return $this->question_id;
    }

    public function getAnswer(): ?string {
        return $this->answer;
    }
}
