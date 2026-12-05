<?php

class SecurityUtils {
    private static ?array $cachedEnv = null;

    public static function applyRuntimeHardening(): void {
        ini_set('display_errors', '0');
        ini_set('display_startup_errors', '0');
        ini_set('log_errors', '1');
        if (function_exists('header_remove')) {
            header_remove('X-Powered-By');
        }
    }

    public static function applyApiHeaders(): void {
        header('X-Content-Type-Options: nosniff');
        header('X-Frame-Options: DENY');
        header('Referrer-Policy: no-referrer');
        header('Permissions-Policy: camera=(), microphone=(), geolocation=()');
        header("Content-Security-Policy: default-src 'none'; frame-ancestors 'none'");
        header('Cache-Control: no-store, no-cache, must-revalidate');
        header('Pragma: no-cache');
    }

    public static function isDebugEnabled(): bool {
        $val = self::getEnvValue('APP_DEBUG');
        return is_string($val) && strtolower(trim($val)) === 'true';
    }

    public static function isAllowedAdminClient(): bool {
        $ip = self::getClientIp();
        if ($ip === '') {
            return false;
        }

        if ($ip === '127.0.0.1' || $ip === '::1') {
            return true;
        }

        // Allow private RFC1918 subnets (campus VPN / local LAN).
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            $long = ip2long($ip);
            if ($long !== false) {
                $privateRanges = [
                    ['10.0.0.0', '10.255.255.255'],
                    ['172.16.0.0', '172.31.255.255'],
                    ['192.168.0.0', '192.168.255.255'],
                    ['127.0.0.0', '127.255.255.255'],
                ];
                foreach ($privateRanges as [$start, $end]) {
                    $s = ip2long($start);
                    $e = ip2long($end);
                    if ($s !== false && $e !== false && $long >= $s && $long <= $e) {
                        return true;
                    }
                }
            }
        }

        $extra = self::getEnvValue('ADMIN_ALLOWED_IPS');
        if (is_string($extra) && trim($extra) !== '') {
            $allowed = array_filter(array_map('trim', explode(',', $extra)));
            if (in_array($ip, $allowed, true)) {
                return true;
            }
        }

        return false;
    }

    public static function enforceOriginAndCsrf(string $method, string $scope): ?array {
        $writeMethods = ['POST', 'PATCH', 'PUT', 'DELETE'];
        if (!in_array(strtoupper($method), $writeMethods, true)) {
            return null;
        }

        $host = strtolower(trim((string) ($_SERVER['HTTP_HOST'] ?? '')));
        $origin = trim((string) ($_SERVER['HTTP_ORIGIN'] ?? ''));
        $referer = trim((string) ($_SERVER['HTTP_REFERER'] ?? ''));
        $secFetchSite = strtolower(trim((string) ($_SERVER['HTTP_SEC_FETCH_SITE'] ?? '')));

        if ($secFetchSite === 'cross-site') {
            http_response_code(403);
            return ['message' => 'Cross-origin request blocked.'];
        }

        if ($origin !== '') {
            if (!self::matchesServerHost($origin, $host)) {
                http_response_code(403);
                return ['message' => 'Cross-origin request blocked.'];
            }
        } elseif ($referer !== '') {
            if (!self::matchesServerHost($referer, $host)) {
                http_response_code(403);
                return ['message' => 'Cross-origin request blocked.'];
            }
        }

        $headerToken = (string) ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
        $sessionToken = SessionUtils::getCsrfToken($scope);

        if ($headerToken === '' || !hash_equals($sessionToken, $headerToken)) {
            http_response_code(403);
            return [
                'message' => 'Security token expired or missing. Please refresh and try again.',
                'csrf_invalid' => true
            ];
        }

        return null;
    }

    public static function enforceRateLimit(string $bucketKey, int $maxAttempts, int $windowSeconds): ?array {
        $ip = self::getClientIp() ?: 'unknown';
        $file = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'pupspot_rl_' . hash('sha256', $bucketKey . '|' . $ip) . '.json';
        $now = time();
        $cutoff = $now - $windowSeconds;

        $handle = @fopen($file, 'c+');
        if ($handle === false) {
            return null;
        }

        $blocked = false;
        $retryAfter = $windowSeconds;

        if (flock($handle, LOCK_EX)) {
            $raw = stream_get_contents($handle);
            $timestamps = json_decode($raw ?: '[]', true);
            if (!is_array($timestamps)) {
                $timestamps = [];
            }

            $timestamps = array_values(array_filter($timestamps, static fn($ts) => is_int($ts) && $ts > $cutoff));

            if (count($timestamps) >= $maxAttempts) {
                $blocked = true;
                $oldest = min($timestamps);
                $retryAfter = max(1, ($oldest + $windowSeconds) - $now);
            } else {
                $timestamps[] = $now;
                ftruncate($handle, 0);
                rewind($handle);
                fwrite($handle, json_encode($timestamps));
                fflush($handle);
            }

            flock($handle, LOCK_UN);
        }

        fclose($handle);

        if ($blocked) {
            http_response_code(429);
            header('Retry-After: ' . $retryAfter);
            return ['message' => 'Too many attempts. Please wait a few minutes before trying again.'];
        }

        return null;
    }

    public static function getClientIp(): string {
        return trim((string) ($_SERVER['REMOTE_ADDR'] ?? ''));
    }

    private static function matchesServerHost(string $url, string $serverHost): bool {
        if ($serverHost === '') {
            return false;
        }
        $parts = parse_url($url);
        if (!is_array($parts) || empty($parts['host'])) {
            return false;
        }
        $originHost = strtolower($parts['host']);
        if (isset($parts['port'])) {
            $originHost .= ':' . $parts['port'];
        }
        return $originHost === $serverHost;
    }

    private static function getEnvValue(string $key): ?string {
        if (self::$cachedEnv === null) {
            $envPath = __DIR__ . '/../../.env';
            $parsed = file_exists($envPath) ? @parse_ini_file($envPath) : [];
            self::$cachedEnv = is_array($parsed) ? $parsed : [];
        }
        return self::$cachedEnv[$key] ?? null;
    }
}
