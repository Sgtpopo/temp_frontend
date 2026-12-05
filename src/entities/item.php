<?php

class Item {
    private int $category_id;
    private ?int $location_id;
    private string $title;
    private ?string $description;
    private ?string $date_found;
    private ?string $time_found;
    private ?string $submitted_by;
    private ?int $logged_by;
    private string $status; // automatically set to "unclaimed" by PostgreSQL

    public function __construct(
        int $category_id,
        ?int $location_id,
        string $title,
        ?string $description,
        ?string $date_found,
        ?string $time_found,
        ?string $submitted_by = null,
        ?int $logged_by = null
    ) {
        $this->category_id = $category_id;
        $this->location_id = $location_id;
        $this->title = $title;
        $this->description = $description;
        $this->date_found = $date_found;
        $this->time_found = $time_found;
        $this->submitted_by = $submitted_by;
        $this->logged_by = $logged_by;
    }

    public function getCategoryId(): int {
        return $this->category_id;
    }

    public function getLocationId(): ?int {
        return $this->location_id;
    }

    public function getTitle(): string {
        return $this->title;
    }

    public function getDescription(): ?string {
        return $this->description;
    }

    public function getDateFound(): ?string {
        return $this->date_found;
    }

    public function getTimeFound(): ?string {
        return $this->time_found;
    }

    public function getSubmittedBy(): ?string {
        return $this->submitted_by;
    }

    public function getLoggedBy(): ?int {
        return $this->logged_by;
    }

    public function getStatus(): string {
        return $this->status;
    }
}
