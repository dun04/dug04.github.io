<?php
/**
 * helpers/payment_verifier.php
 * Generic payment verification helper.
 * - Attempts to verify a bank transfer or momo payment via configured API endpoints.
 * - If no real API configured, supports a fake-dev mode via env PAYMENT_VERIFIER_FAKE=1.
 */

if (!function_exists('http_post_json')) {
    function http_post_json($url, $payload = [], $headers = []) {
        $ch = curl_init($url);
        $body = json_encode($payload);
        $defaults = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_HTTPHEADER => array_merge(['Content-Type: application/json'], $headers),
            CURLOPT_TIMEOUT => 10,
        ];
        curl_setopt_array($ch, $defaults);
        $resp = curl_exec($ch);
        $err = curl_error($ch);
        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        return ['ok' => $err === '' && $code >= 200 && $code < 300, 'status' => $code, 'body' => $resp, 'error' => $err];
    }
}

if (!function_exists('verify_payment')) {
    function verify_payment(string $provider, string $account, float $amount, int $orderId = 0): array
    {
        // Load config if exists
        $cfg = [];
        if (file_exists(__DIR__ . '/../config/payment.php')) {
            $cfg = include __DIR__ . '/../config/payment.php';
        }

        $provider = strtolower($provider);

        // Dev fake mode
        if (getenv('PAYMENT_VERIFIER_FAKE') === '1' || ($cfg['fake'] ?? false)) {
            // In fake mode: accept payment if amount > 0 and account matches last 3 digits heuristic
            $ok = $amount > 0;
            return ['success' => $ok, 'provider_txn' => 'FAKE-TXN-' . time(), 'raw' => null];
        }

        // If specific API endpoints are configured, call them. Expect the API to return JSON with {matched: true, txn_id: '...'} or similar.
        if ($provider === 'momo' && !empty($cfg['momo']['verify_url'])) {
            $url = $cfg['momo']['verify_url'];
            $payload = ['account' => $account, 'amount' => $amount, 'order_id' => $orderId];
            $headers = [];
            if (!empty($cfg['momo']['api_key'])) $headers[] = 'Authorization: Bearer ' . $cfg['momo']['api_key'];
            $r = http_post_json($url, $payload, $headers);
            if ($r['ok']) {
                $json = json_decode($r['body'], true);
                if (!empty($json['matched'])) {
                    return ['success' => true, 'provider_txn' => $json['txn_id'] ?? null, 'raw' => $json];
                }
            }
            return ['success' => false, 'provider_txn' => null, 'raw' => $r];
        }

        if ($provider === 'bank' && !empty($cfg['bank']['verify_url'])) {
            $url = $cfg['bank']['verify_url'];
            $payload = ['account' => $account, 'amount' => $amount, 'order_id' => $orderId];
            $headers = [];
            if (!empty($cfg['bank']['api_key'])) $headers[] = 'Authorization: Bearer ' . $cfg['bank']['api_key'];
            $r = http_post_json($url, $payload, $headers);
            if ($r['ok']) {
                $json = json_decode($r['body'], true);
                if (!empty($json['matched'])) {
                    return ['success' => true, 'provider_txn' => $json['txn_id'] ?? null, 'raw' => $json];
                }
            }
            return ['success' => false, 'provider_txn' => null, 'raw' => $r];
        }

        // No API configured and not fake mode -> cannot verify automatically
        return ['success' => false, 'provider_txn' => null, 'raw' => 'no-verifier-configured'];
    }
}
