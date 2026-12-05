<?php

class ClaimRepository {
    private PDO $connection;

    private string $selectWithLookups = 'SELECT claims.*,
            users.full_name,
            users.student_number,
            users.email,
            users.phone_number,
            users.default_contact_pref AS contact_preference,
            items.title AS item_title,
            items.description AS item_description,
            items.location_id,
            locations.name AS item_location
        FROM claims
        INNER JOIN users ON claims.user_id = users.user_id
        LEFT JOIN items ON claims.item_id = items.item_id
        LEFT JOIN locations ON items.location_id = locations.location_id';

    public function __construct(PDO $connection) {
        $this->connection = $connection;
    }

    public function getAll(): array {
        $stmt = $this->connection->prepare(
            $this->selectWithLookups . ' ORDER BY claims.created_at DESC, claims.claim_id DESC'
        );
        $stmt->execute();
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function getById(int $id): array|false {
        $stmt = $this->connection->prepare(
            $this->selectWithLookups . ' WHERE claims.claim_id = :id'
        );
        $stmt->execute(['id' => $id]);
        return $stmt->fetch(PDO::FETCH_ASSOC);
    }

    public function getByCode(string $code): array|false {
        $stmt = $this->connection->prepare(
            $this->selectWithLookups . ' WHERE claims.claim_code = :code'
        );
        $stmt->execute(['code' => $code]);
        return $stmt->fetch(PDO::FETCH_ASSOC);
    }

    public function getByUserId(int $userId): array {
        $stmt = $this->connection->prepare(
            $this->selectWithLookups . ' WHERE claims.user_id = :userId
                ORDER BY claims.created_at DESC, claims.claim_id DESC'
        );
        $stmt->execute(['userId' => $userId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function getByImageId(int $imageId): array|false {
        $stmt = $this->connection->prepare(
            'SELECT claims.claim_id, claims.user_id
            FROM claims
            INNER JOIN claim_images ON claims.claim_id = claim_images.claim_id
            WHERE claim_images.claim_image_id = :imageId'
        );
        $stmt->execute(['imageId' => $imageId]);
        return $stmt->fetch(PDO::FETCH_ASSOC);
    }

    public function getByEvidenceImageId(int $imageId): array|false {
        $stmt = $this->connection->prepare(
            'SELECT claims.claim_id, claims.user_id
            FROM claims
            INNER JOIN claim_evidence ON claims.claim_id = claim_evidence.claim_id
            INNER JOIN claim_evidence_images
                ON claim_evidence.evidence_id = claim_evidence_images.evidence_id
            WHERE claim_evidence_images.ev_image_id = :imageId'
        );
        $stmt->execute(['imageId' => $imageId]);
        return $stmt->fetch(PDO::FETCH_ASSOC);
    }

    public function codeExists(string $code): bool {
        $stmt = $this->connection->prepare('SELECT 1 FROM claims WHERE claim_code = :code');
        $stmt->execute(['code' => $code]);
        return $stmt->fetchColumn() !== false;
    }

    public function hasPendingClaim(int $userId, int $itemId): bool {
        $stmt = $this->connection->prepare(
            'SELECT 1 FROM claims
            WHERE user_id = :userId AND item_id = :itemId AND status = :status'
        );
        $stmt->execute(['userId' => $userId, 'itemId' => $itemId, 'status' => 'pending']);
        return $stmt->fetchColumn() !== false;
    }

    public function create(Claim $claim): bool {
        $stmt = $this->connection->prepare(
            'INSERT INTO claims (claim_code, user_id, item_id)
            SELECT :claimCode, :userId, item_id
            FROM items WHERE item_id = :itemId AND status = :status');

        $success = $stmt->execute([
            'claimCode' => $claim->getClaimCode(),
            'userId' => $claim->getUserId(),
            'itemId' => $claim->getItemId(),
            'status' => 'unclaimed'
        ]);

        return $success && $stmt->rowCount() === 1;
    }

    public function update(int $claimId, array $data): bool {
        $updates = [];

        foreach ($data as $field => $value) {
            $updates[] = "$field = :$field";
        }

        if(empty($updates)) return false;

        $sql = 'UPDATE claims SET ' . implode(', ', $updates) . ' WHERE claim_id = :claimId';
        $stmt = $this->connection->prepare($sql);

        return $stmt->execute([...$data, 'claimId' => $claimId]);
    }
}
