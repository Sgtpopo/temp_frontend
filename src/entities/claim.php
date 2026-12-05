<?php

class Claim {
    private int $user_id;
    private int $item_id;
    private string $claim_code;
    private string $status; // automatically set to "pending" by PostgreSQL

    public function __construct(
        int $user_id,
        int $item_id,
        string $claim_code
    ) {
        $this->user_id = $user_id;
        $this->item_id = $item_id;
        $this->claim_code = $claim_code;
    }

    public function getUserId(): int {
        return $this->user_id;
    }

    public function getItemId(): int {
        return $this->item_id;
    }

    public function getClaimCode(): string {
        return $this->claim_code;
    }

    public function getStatus(): string {
        return $this->status;
    }
}
