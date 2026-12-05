<?php

class IntegrationConfig {
    private ?PDO $connection;
    private static array $cache = [];

    public function __construct(?PDO $connection = null) {
        $this->connection = $connection;
    }

    public function get(string $settingKey, string $envKey, ?string $default = null): ?string {
        if (array_key_exists($envKey, self::$cache)) {
            return self::$cache[$envKey];
        }

        $value = null;

        if ($this->connection) {
            try {
                $stmt = $this->connection->prepare(
                    'SELECT settings_val FROM settings WHERE settings_key = :key'
                );
                $stmt->execute(['key' => $settingKey]);
                $storedValue = $stmt->fetchColumn();

                if (is_string($storedValue) && trim($storedValue) !== '') {
                    $value = $storedValue;
                }
            } catch (Throwable $error) {
                error_log('Unable to read integration settings: ' . $error->getMessage());
            }
        }

        if ($value === null) {
            $env = $this->readEnvFile();
            $envValue = $env[$envKey] ?? $default;

            if (is_string($envValue) && trim($envValue) !== '') {
                $value = $envValue;
            }
        }

        self::$cache[$envKey] = $value;
        return $value;
    }

    private function readEnvFile(): array {
        $envPath = __DIR__ . '/../../.env';

        if (!file_exists($envPath)) {
            return [];
        }

        $env = parse_ini_file($envPath);
        return is_array($env) ? $env : [];
    }
}
