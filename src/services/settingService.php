<?php

class SettingService {
    private SettingRepository $settingRepository;

    private array $publicKeys = [
        'textbee_api_key',
        'textbee_base_url',
        'emailjs_base_url',
        'emailjs_service_id',
        'emailjs_template_id',
        'emailjs_public_key'
    ];

    private array $maskKeys = [
        'textbee_api_key',
        'emailjs_public_key'
    ];

    public function __construct(PDO $connection) {
        $this->settingRepository = new SettingRepository($connection);
    }

    public function getAllSettings(?int $adminId = null): array {
        $rows = $this->settingRepository->getAll();
        $dbSettings = [];

        foreach ($rows as $row) {
            $dbSettings[$row['settings_key']] = $row;
        }

        $result = [];
        foreach ($this->publicKeys as $key) {
            $value = null;
            if (isset($dbSettings[$key])) {
                $value = $dbSettings[$key]['settings_val'];
            } else {
                $value = $this->getEnvFallback($key);
            }

            $result[] = [
                'key' => $key,
                'value' => $this->maskValue($key, $value),
                'is_set' => $value !== null && $value !== '',
                'source' => isset($dbSettings[$key]) ? 'database' : ($value !== null && $value !== '' ? 'environment' : 'unset'),
                'updated_by' => $dbSettings[$key]['updated_by'] ?? null,
                'updated_at' => $dbSettings[$key]['updated_at'] ?? null
            ];
        }

        return $result;
    }

    public function getSettingValue(string $key): ?string {
        $setting = $this->settingRepository->getByKey($key);
        if ($setting && $setting['settings_val'] !== null && $setting['settings_val'] !== '') {
            return $setting['settings_val'];
        }

        return $this->getEnvFallback($key);
    }

    public function updateSettings(array $data, int $adminId): array {
        if (!is_int($adminId) || $adminId <= 0) {
            http_response_code(401);
            return ['message' => 'Admin authentication required.'];
        }

        foreach (array_keys($data) as $key) {
            if (!in_array($key, $this->publicKeys, true)) {
                http_response_code(400);
                return ['message' => 'Unexpected setting key: ' . $key];
            }
        }

        if (empty($data)) {
            http_response_code(400);
            return ['message' => 'No settings provided.'];
        }

        foreach ($data as $key => $value) {
            if ($value !== null && !is_string($value)) {
                http_response_code(400);
                return ['message' => 'Setting values must be strings or null.'];
            }

            if ($value === '') {
                $value = null;
            }

            $this->settingRepository->upsert($key, $value, $adminId);
        }

        return ['message' => 'Settings updated successfully.'];
    }

    private function maskValue(string $key, ?string $value): ?string {
        if ($value === null || $value === '') {
            return null;
        }

        if (!in_array($key, $this->maskKeys, true)) {
            return $value;
        }

        if (strlen($value) <= 8) {
            return '********';
        }

        return substr($value, 0, 4) . '********' . substr($value, -4);
    }

    private function getEnvFallback(string $key): ?string {
        $envMap = [
            'textbee_api_key' => 'TEXTBEE_API_KEY',
            'textbee_base_url' => 'TEXTBEE_BASE_URL',
            'emailjs_base_url' => 'EMAILJS_BASE_URL',
            'emailjs_service_id' => 'EMAILJS_SERVICE_ID',
            'emailjs_template_id' => 'EMAILJS_TEMPLATE_ID',
            'emailjs_public_key' => 'EMAILJS_PUBLIC_KEY'
        ];

        if (!isset($envMap[$key])) {
            return null;
        }

        $envPath = __DIR__ . '/../../.env';
        if (!file_exists($envPath)) {
            return null;
        }

        $env = parse_ini_file($envPath);
        if (!is_array($env)) {
            return null;
        }

        $value = $env[$envMap[$key]] ?? null;
        if (is_string($value) && trim($value) !== '') {
            return $value;
        }

        return null;
    }
}
