<?php

class PotentialMatchRepository {
    private PDO $connection;

    public function __construct(PDO $connection) {
        $this->connection = $connection;
    }

    public function getAll(): array {
        $stmt = $this->connection->query('SELECT * FROM potential_matches');
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function getById(int $id): array|false {
        $stmt = $this->connection->prepare('SELECT * FROM potential_matches WHERE match_id = :id');
        $stmt->execute(['id' => $id]);
        return $stmt->fetch(PDO::FETCH_ASSOC);
    }

    public function getByReportCode(string $reportCode): array {
        $stmt = $this->connection->prepare(
            "SELECT potential_matches.match_id, potential_matches.semantic_score,
                potential_matches.created_at,
                items.item_id, items.title, items.description, items.category_id,
                items.location_id, items.date_found, items.time_found,
                categories.name AS category_name,
                locations.name AS location_found
            FROM potential_matches
            INNER JOIN lost_reports ON potential_matches.report_id = lost_reports.lost_report_id
            INNER JOIN items ON potential_matches.item_id = items.item_id
            LEFT JOIN categories ON items.category_id = categories.category_id
            LEFT JOIN locations ON items.location_id = locations.location_id
            WHERE lost_reports.report_code = :reportCode
                AND lost_reports.status = 'active'
                AND items.status = 'unclaimed'
            ORDER BY potential_matches.semantic_score DESC, potential_matches.created_at DESC"
        );
        $stmt->execute(['reportCode' => $reportCode]);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function getByReportId(int $reportId): array {
        $stmt = $this->connection->prepare(
            "SELECT potential_matches.match_id, potential_matches.semantic_score,
                potential_matches.created_at,
                items.item_id, items.title, items.description, items.category_id,
                items.location_id, items.date_found, items.time_found,
                categories.name AS category_name,
                locations.name AS location_found
            FROM potential_matches
            INNER JOIN lost_reports ON potential_matches.report_id = lost_reports.lost_report_id
            INNER JOIN items ON potential_matches.item_id = items.item_id
            LEFT JOIN categories ON items.category_id = categories.category_id
            LEFT JOIN locations ON items.location_id = locations.location_id
            WHERE potential_matches.report_id = :reportId
                AND lost_reports.status = 'active'
                AND items.status = 'unclaimed'
            ORDER BY potential_matches.semantic_score DESC, potential_matches.created_at DESC"
        );
        $stmt->execute(['reportId' => $reportId]);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function create(int $reportId, int $itemId, float $semanticScore): bool {
        $stmt = $this->connection->prepare(
            'INSERT INTO potential_matches (report_id, item_id, semantic_score)
            VALUES (:reportId, :itemId, :semanticScore)
            ON CONFLICT (report_id, item_id)
            DO UPDATE SET semantic_score = EXCLUDED.semantic_score'
        );

        return $stmt->execute([
            'reportId' => $reportId,
            'itemId' => $itemId,
            'semanticScore' => $semanticScore
        ]);
    }

    public function deleteByIdAndReportCode(int $matchId, string $reportCode): bool {
        $stmt = $this->connection->prepare(
            'DELETE FROM potential_matches AS pm
             USING lost_reports AS lr
             WHERE pm.report_id = lr.lost_report_id
                AND lr.report_code = :reportCode
                AND pm.match_id = :matchId'
        );

        $stmt->execute([
            'reportCode' => $reportCode,
            'matchId' => $matchId
        ]);

        return $stmt->rowCount() > 0;
    }

    public function deleteByIdAndReportId(int $matchId, int $reportId): bool {
        $stmt = $this->connection->prepare(
            'DELETE FROM potential_matches
             WHERE match_id = :matchId AND report_id = :reportId'
        );

        $stmt->execute([
            'matchId' => $matchId,
            'reportId' => $reportId
        ]);

        return $stmt->rowCount() > 0;
    }

    public function deleteByReportId(int $reportId): bool {
        $stmt = $this->connection->prepare('DELETE FROM potential_matches WHERE report_id = :reportId');
        return $stmt->execute(['reportId' => $reportId]);
    }

    public function deleteByItemId(int $itemId): bool {
        $stmt = $this->connection->prepare('DELETE FROM potential_matches WHERE item_id = :itemId');
        return $stmt->execute(['itemId' => $itemId]);
    }
}
