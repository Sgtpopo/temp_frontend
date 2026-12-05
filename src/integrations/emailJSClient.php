<?php

class EmailJSClient {
    private IntegrationConfig $config;

    public function __construct(?PDO $connection = null) {
        $this->config = new IntegrationConfig($connection);
    }

    private function request(string $method, string $endpoint, ?array $postData = null): array {
        $baseUrl = $this->config->get('emailjs_base_url', 'EMAILJS_BASE_URL');
        $serviceId = $this->config->get('emailjs_service_id', 'EMAILJS_SERVICE_ID');
        $templateId = $this->config->get('emailjs_template_id', 'EMAILJS_TEMPLATE_ID');
        $publicKey = $this->config->get('emailjs_public_key', 'EMAILJS_PUBLIC_KEY');

        if (!$baseUrl || !$serviceId || !$templateId || !$publicKey) {
            return [
                'success' => false,
                'status' => 0,
                'message' => 'EmailJS is not configured.'
            ];
        }

        $ch = curl_init($baseUrl . $endpoint);

        $data = [
            'service_id' => $serviceId,
            'template_id' => $templateId,
            'user_id' => $publicKey,
        ];

        if ($postData) {
            $data = array_merge($data, $postData);
        }

        $headers = [
            'Content-Type: application/json'
        ];

        $options = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_POSTFIELDS => json_encode($data),
            CURLOPT_TIMEOUT => 10
        ];

        curl_setopt_array($ch, $options);

        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);

        if ($response === false) {
            return [
                'success' => false,
                'status' => 0,
                'message' => 'Unable to connect to EmailJS.'
            ];
        }

        $responseData = json_decode($response, true);

        return [
            'success' => $httpCode >= 200 && $httpCode < 300,
            'status' => $httpCode,
            'response' => $responseData ?? $response
        ];
    }

    public function sendEmail(array $data): array {
        return $this->request('POST', '/api/v1.0/email/send', $data);
    }
}
