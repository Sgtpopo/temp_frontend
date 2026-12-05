<?php

/**
 * Client for the local semantic matching service in semantic_service/.
 *
 * The service loads intfloat/multilingual-e5-small and returns a final
 * 0-100 score for a lost report and found item pair. Matching requires the
 * service, so failures throw SemanticMatchException instead of silently
 * falling back to another algorithm. The base URL defaults to the local
 * service and can be overridden with SEMANTIC_SERVICE_URL.
 */
class SemanticMatchClient {
    private const DEFAULT_BASE_URL = 'http://127.0.0.1:8100';

    private ?PDO $connection;
    private ?string $baseUrl = null;
    private bool $initialized = false;

    public function __construct(?PDO $connection = null) {
        $this->connection = $connection;
    }

    private function initialize(): void {
        if ($this->initialized) {
            return;
        }

        $this->initialized = true;
        $config = new IntegrationConfig($this->connection);
        $baseUrl = $config->get('semantic_service_url', 'SEMANTIC_SERVICE_URL', self::DEFAULT_BASE_URL);

        $this->baseUrl = $baseUrl !== null && trim($baseUrl) !== ''
            ? rtrim($baseUrl, '/')
            : self::DEFAULT_BASE_URL;
    }

    public function isEnabled(): bool {
        $this->initialize();
        return $this->baseUrl !== null && $this->baseUrl !== '';
    }

    public function isHealthy(): bool {
        if (!$this->isEnabled()) {
            return false;
        }

        $ch = curl_init($this->baseUrl . '/health');
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 1,
            CURLOPT_TIMEOUT => 2
        ]);

        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $error = curl_error($ch);

        if ($response === false || $httpCode < 200 || $httpCode >= 300) {
            error_log(sprintf(
                '[semantic] health check failed: http=%d error=%s',
                $httpCode,
                $error !== '' ? $error : 'none'
            ));
            return false;
        }

        $data = json_decode($response, true);
        return is_array($data) && ($data['status'] ?? null) === 'ok';
    }

    /**
     * Fail fast before a matching pass starts.
     *
     * @throws SemanticMatchException when the service is not configured or unhealthy.
     */
    public function assertAvailable(): void {
        if (!$this->isEnabled()) {
            throw new SemanticMatchException('Semantic matching service URL is not configured.');
        }

        if (!$this->isHealthy()) {
            throw new SemanticMatchException('Semantic matching service is unavailable.');
        }
    }

    /**
     * @throws SemanticMatchException when the service cannot return a valid score.
     */
    public function score(array $lostReport, array $item): float {
        if (!$this->isEnabled()) {
            throw new SemanticMatchException('Semantic matching service URL is not configured.');
        }

        $payload = [
            'lost_report' => [
                'title' => $lostReport['title'] ?? '',
                'description' => $lostReport['description'] ?? '',
                'category_id' => $lostReport['category_id'] ?? null,
                'location_id' => $lostReport['location_id'] ?? null,
                'date_lost' => $lostReport['date_lost'] ?? null
            ],
            'item' => [
                'title' => $item['title'] ?? '',
                'description' => $item['description'] ?? '',
                'category_id' => $item['category_id'] ?? null,
                'location_id' => $item['location_id'] ?? null,
                'date_found' => $item['date_found'] ?? null
            ]
        ];

        $ch = curl_init($this->baseUrl . '/score');
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
            CURLOPT_POSTFIELDS => json_encode($payload),
            CURLOPT_CONNECTTIMEOUT => 1,
            CURLOPT_TIMEOUT => 5
        ]);

        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $error = curl_error($ch);

        if ($response === false || $httpCode < 200 || $httpCode >= 300) {
            $message = sprintf(
                'Semantic matching service request failed: http=%d error=%s',
                $httpCode,
                $error !== '' ? $error : 'none'
            );
            error_log('[semantic] ' . $message);
            throw new SemanticMatchException($message);
        }

        $data = json_decode($response, true);

        if (!is_array($data) || !isset($data['score']) || !is_numeric($data['score'])) {
            $message = 'Semantic matching service returned an invalid response.';
            error_log('[semantic] ' . $message);
            throw new SemanticMatchException($message);
        }

        return max(0, min(100, (float) $data['score']));
    }
}
