<?php

class TextBeeClient {
    private IntegrationConfig $config;

    public function __construct(?PDO $connection = null) {
        $this->config = new IntegrationConfig($connection);
    }

    private function request(string $method, string $endpoint, ?array $data = null): array {
        $apiKey = $this->config->get('textbee_api_key', 'TEXTBEE_API_KEY');
        $baseUrl = $this->config->get('textbee_base_url', 'TEXTBEE_BASE_URL');

        if (!$apiKey || !$baseUrl) {
            return [
                'success' => false,
                'status' => 0,
                'message' => 'TextBee is not configured.'
            ];
        }

        $ch = curl_init($baseUrl . $endpoint);

        $headers = [
            'x-api-key: ' . $apiKey,
            'Content-Type: application/json'
        ];

        $options = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_TIMEOUT => 10
        ];

        if ($data) {
            $options[CURLOPT_POSTFIELDS] = json_encode($data);
        }

        curl_setopt_array($ch, $options);

        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        
        if ($response === false) {
            return [
                'success' => false,
                'status' => 0,
                'message' => 'Unable to connect to TextBee.'
            ];
        }

        $responseData = json_decode($response, true);
        
        return [
            'success' => $httpCode >= 200 && $httpCode < 300,
            'status' => $httpCode,
            'response' => $responseData ?? $response
        ];
    }

    public function getGatewayStats(): array {
        return $this->request('GET', '/api/v1/gateway/stats');
    }

    public function getGatewayDevices(): array {
        return $this->request('GET', '/api/v1/gateway/devices');
    }

    public function sendSMS(string $message, string $recipient): array {
        $data = [
            'message' => $message,
            'recipients' => [$recipient] //Allows batch sending, but we only send to one recipient at a time here for now. maybe update in the future
        ];
        return $this->request('POST', '/api/v1/gateway/send-sms', $data);
    }
}
