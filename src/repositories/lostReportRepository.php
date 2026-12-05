<?php

class LostReportRepository {
    private PDO $connection;

    private string $selectWithLookups = 'SELECT lost_reports.*,
            users.full_name,
            users.email,
            users.phone_number,
            users.default_contact_pref AS contact_preference,
            categories.name AS category_name,
            locations.name AS location_lost
        FROM lost_reports
        INNER JOIN users ON lost_reports.user_id = users.user_id
        LEFT JOIN categories ON lost_reports.category_id = categories.category_id
        LEFT JOIN locations ON lost_reports.location_id = locations.location_id';

    public function __construct(PDO $connection) {
        $this->connection = $connection;
    }

    public function getAll(): array {
        $stmt = $this->connection->prepare(
            $this->selectWithLookups . ' ORDER BY lost_reports.created_at DESC, lost_reports.lost_report_id DESC'
        );
        $stmt->execute();
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function getById(int $id): array|false {
        $stmt = $this->connection->prepare(
            $this->selectWithLookups . ' WHERE lost_reports.lost_report_id = :id'
        );
        $stmt->execute(['id' => $id]);
        return $stmt->fetch(PDO::FETCH_ASSOC);
    }

    public function getByCode(string $code): array|false {
        $stmt = $this->connection->prepare(
            $this->selectWithLookups . ' WHERE lost_reports.report_code = :code'
        );
        $stmt->execute(['code' => $code]);
        return $stmt->fetch(PDO::FETCH_ASSOC);
    }

    public function getByUserId(int $userId): array {
        $stmt = $this->connection->prepare(
            $this->selectWithLookups . ' WHERE lost_reports.user_id = :userId
                ORDER BY lost_reports.created_at DESC, lost_reports.lost_report_id DESC'
        );
        $stmt->execute(['userId' => $userId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function getByImageId(int $imageId): array|false {
        $stmt = $this->connection->prepare(
            'SELECT lost_reports.lost_report_id, lost_reports.user_id
            FROM lost_reports
            INNER JOIN lost_report_images
                ON lost_reports.lost_report_id = lost_report_images.report_id
            WHERE lost_report_images.lost_report_image_id = :imageId'
        );
        $stmt->execute(['imageId' => $imageId]);
        return $stmt->fetch(PDO::FETCH_ASSOC);
    }

    public function codeExists(string $code): bool {
        $stmt = $this->connection->prepare('SELECT 1 FROM lost_reports WHERE report_code = :code');
        $stmt->execute(['code' => $code]);
        return $stmt->fetchColumn() !== false;
    }

    public function update(int $reportId, array $data): bool {
        $updates = [];

        foreach ($data as $field => $value) {
            $updates[] = "$field = :$field";
        }

        if(empty($updates)) return false;

        $sql = 'UPDATE lost_reports SET ' . implode(', ', $updates) . ' WHERE lost_report_id = :reportId';
        $stmt = $this->connection->prepare($sql);

        return $stmt->execute([...$data, 'reportId' => $reportId]);
    }

    public function create(LostReport $report): array|false {
        $stmt = $this->connection->prepare(
            'INSERT INTO lost_reports (
                user_id, category_id, location_id, report_code, title, description,
                date_lost, time_lost
            ) VALUES (
                :userId, :categoryId, :locationId, :reportCode, :title, :description,
                :dateLost, :timeLost
            ) RETURNING *');

        $stmt->execute([
            'userId' => $report->getUserId(),
            'categoryId' => $report->getCategoryId(),
            'locationId' => $report->getLocationId(),
            'reportCode' => $report->getReportCode(),
            'title' => $report->getTitle(),
            'description' => $report->getDescription(),
            'dateLost' => $report->getDateLost(),
            'timeLost' => $report->getTimeLost()
        ]);

        $createdReport = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$createdReport) {
            return false;
        }

        return $this->getById((int) $createdReport['lost_report_id']);
    }

    public function getEligibleReports(string $dateFound): array {
        $stmt = $this->connection->prepare(
            $this->selectWithLookups . ' WHERE lost_reports.status = :status
                AND (lost_reports.date_lost IS NULL OR lost_reports.date_lost <= :dateFound)'
        );
        $stmt->execute(['status' => 'active', 'dateFound' => $dateFound]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function getAllActiveReports(): array {
        $stmt = $this->connection->prepare(
            $this->selectWithLookups . ' WHERE lost_reports.status = :status'
        );
        $stmt->execute(['status' => 'active']);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
}
