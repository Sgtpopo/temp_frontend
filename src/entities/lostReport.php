<?php

class LostReport {
    private int $user_id;
    private int $category_id;
    private ?int $location_id;
    private string $report_code;
    private string $title;
    private ?string $description;
    private ?string $date_lost;
    private ?string $time_lost;
    private string $status; // automatically set to "active" by PostgreSQL

    public function __construct(
        int $user_id,
        int $category_id,
        ?int $location_id,
        string $report_code,
        string $title,
        ?string $description,
        ?string $date_lost,
        ?string $time_lost
    ) {
        $this->user_id = $user_id;
        $this->category_id = $category_id;
        $this->location_id = $location_id;
        $this->report_code = $report_code;
        $this->title = $title;
        $this->description = $description;
        $this->date_lost = $date_lost;
        $this->time_lost = $time_lost;
    }

    public function getUserId(): int {
        return $this->user_id;
    }

    public function getCategoryId(): int {
        return $this->category_id;
    }

    public function getLocationId(): ?int {
        return $this->location_id;
    }

    public function getReportCode(): string {
        return $this->report_code;
    }

    public function getTitle(): string {
        return $this->title;
    }

    public function getDescription(): ?string {
        return $this->description;
    }

    public function getDateLost(): ?string {
        return $this->date_lost;
    }

    public function getTimeLost(): ?string {
        return $this->time_lost;
    }

    public function getStatus(): string {
        return $this->status;
    }
}
