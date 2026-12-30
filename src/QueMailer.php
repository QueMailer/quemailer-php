<?php

declare(strict_types=1);

namespace QueMailer;

/**
 * QueMailer API client.
 *
 *     $qm = new QueMailer('your_api_key');
 *     $res = $qm->send([
 *         'from'    => ['email' => 'hello@you.com', 'name' => 'Acme'],
 *         'to'      => [['email' => 'jane@example.com']],
 *         'subject' => 'Hi',
 *         'html'    => '<p>hi</p>',
 *     ]);
 *     echo $res['message_id'];
 *
 * Addresses are ['email' => ..., 'name' => ... (optional)]. Anywhere a list of
 * addresses is accepted you may pass a single address array for convenience.
 */
class QueMailer
{
    public const VERSION = '0.1.0';

    /** The API base URL is fixed; there is deliberately no option to change it. */
    protected string $baseUrl = 'https://api.quemailer.com';

    private string $apiKey;

    private float $timeout;

    /**
     * @param string $apiKey  Your QueMailer API key.
     * @param float  $timeout Request timeout in seconds (default 30).
     */
    public function __construct(string $apiKey, float $timeout = 30.0)
    {
        $apiKey = trim($apiKey);
        if ($apiKey === '') {
            throw new QueMailerException('API key is required', 401, 'authentication_error');
        }
        if (!self::isPrintableAscii($apiKey)) {
            throw new QueMailerException('API key contains invalid characters', 401, 'authentication_error');
        }
        $this->apiKey = $apiKey;
        $this->timeout = $timeout;
    }

    /**
     * Send one message to up to 50 recipients across to/cc/bcc. A successful
     * return means the message was accepted and billed, not yet delivered.
     *
     * @param array<string,mixed> $email
     * @return array{message_id:string}
     */
    public function send(array $email): array
    {
        $email = $this->normalizeEmail($email);
        $this->validateSend($email);

        return $this->request('POST', '/v1/messages', $email);
    }

    /**
     * Send 1-100 emails in one request, each validated and billed on its own.
     * Returns ['results' => [...]] with one result per input email, in order;
     * inspect each result's 'status' ("success", "error" or "spam"). Throws only
     * on a whole-batch failure (auth, credit, malformed body, empty list).
     *
     * Pass $idempotencyKey (1-255 printable ASCII, no spaces) to make a retry
     * safe: a repeat with the same key and body returns the original response.
     *
     * @param array<int,array<string,mixed>> $emails
     * @return array{results:array<int,array<string,mixed>>}
     */
    public function batch(array $emails, ?string $idempotencyKey = null): array
    {
        if (count($emails) === 0) {
            throw new QueMailerException(
                'emails is required and cannot be empty',
                422,
                'validation_error',
                ['emails' => 'at least one email is required']
            );
        }

        $normalized = [];
        foreach ($emails as $email) {
            $normalized[] = $this->normalizeEmail($email);
        }

        $headers = [];
        if ($idempotencyKey !== null) {
            if ($idempotencyKey === '' || strlen($idempotencyKey) > 255
                || !self::isPrintableAscii($idempotencyKey) || strpos($idempotencyKey, ' ') !== false) {
                throw new QueMailerException(
                    'idempotency key must be 1-255 printable ASCII characters without spaces',
                    422,
                    'validation_error'
                );
            }
            $headers['Idempotency-Key'] = $idempotencyKey;
        }

        return $this->request('POST', '/v1/messages/batch', ['emails' => $normalized], $headers);
    }

    /**
     * Fetch the current status of a sent message. Send accepts and bills a
     * message; poll this for the final per-recipient outcome. Keys are as the
     * API returns them (camelCase: messageId, recipientCount, acceptedAt, ...).
     *
     * @return array<string,mixed>
     */
    public function getMessage(string $messageId): array
    {
        if (trim($messageId) === '') {
            throw new QueMailerException('message id is required', 422, 'validation_error');
        }

        return $this->request('GET', '/v1/messages/' . rawurlencode($messageId));
    }

    /**
     * @param array<string,mixed>  $body
     * @param array<string,string> $extraHeaders
     * @return array<string,mixed>
     */
    private function request(string $method, string $path, ?array $body = null, array $extraHeaders = []): array
    {
        $headers = array_merge([
            'Authorization' => 'Bearer ' . $this->apiKey,
            'Accept' => 'application/json',
            'User-Agent' => 'quemailer-php/' . self::VERSION,
        ], $extraHeaders);

        $payload = null;
        if ($body !== null) {
            $payload = json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            if ($payload === false) {
                throw new QueMailerException('failed to encode request body', 0, 'network_error');
            }
            $headers['Content-Type'] = 'application/json';
        }

        $response = $this->rawRequest($method, $this->baseUrl . $path, $payload, $headers);

        return $this->parseResponse($response);
    }

    /**
     * Perform the HTTP request. Returns ['status' => int, 'body' => string,
     * 'request_id' => ?string, 'retry_after' => ?int]. Isolated so tests can
     * stub transport without a network. status 0 means a transport failure.
     *
     * @param array<string,string> $headers
     * @return array{status:int,body:string,request_id:?string,retry_after:?int}
     */
    protected function rawRequest(string $method, string $url, ?string $payload, array $headers): array
    {
        $ch = curl_init();
        $headerLines = [];
        foreach ($headers as $name => $value) {
            $headerLines[] = $name . ': ' . $value;
        }

        $requestId = null;
        $retryAfter = null;

        curl_setopt_array($ch, [
            CURLOPT_URL => $url,
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false, // never resend the Authorization header on a redirect
            CURLOPT_TIMEOUT_MS => (int) round($this->timeout * 1000),
            CURLOPT_CONNECTTIMEOUT_MS => (int) round($this->timeout * 1000),
            CURLOPT_HTTPHEADER => $headerLines,
            CURLOPT_HEADERFUNCTION => function ($ch, string $line) use (&$requestId, &$retryAfter): int {
                $parts = explode(':', $line, 2);
                if (count($parts) === 2) {
                    $key = strtolower(trim($parts[0]));
                    $val = trim($parts[1]);
                    if ($key === 'x-request-id') {
                        $requestId = $val;
                    } elseif ($key === 'retry-after' && is_numeric($val)) {
                        $retryAfter = (int) $val;
                    }
                }

                return strlen($line);
            },
        ]);
        if ($payload !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $payload);
        }

        $body = curl_exec($ch);
        if ($body === false) {
            $errno = curl_errno($ch);
            $message = curl_error($ch);
            curl_close($ch);
            // Map a timeout to 408 so callers can treat it like the API would.
            if ($errno === CURLE_OPERATION_TIMEDOUT) {
                throw new QueMailerException('request timed out', 408, 'timeout');
            }
            throw new QueMailerException($message !== '' ? $message : 'network error', 0, 'network_error');
        }

        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);

        return [
            'status' => $status,
            'body' => (string) $body,
            'request_id' => $requestId,
            'retry_after' => $retryAfter,
        ];
    }

    /**
     * @param array{status:int,body:string,request_id:?string,retry_after:?int} $response
     * @return array<string,mixed>
     */
    private function parseResponse(array $response): array
    {
        $status = $response['status'];
        $decoded = $response['body'] !== '' ? json_decode($response['body'], true) : [];
        if (!is_array($decoded)) {
            $decoded = [];
        }

        // 2xx is success. Batch's 207 (partial) is a success envelope too.
        if ($status >= 200 && $status < 300) {
            return $decoded;
        }

        $message = isset($decoded['message']) && is_string($decoded['message'])
            ? $decoded['message']
            : 'request failed with status ' . $status;
        $errorType = isset($decoded['error_type']) && is_string($decoded['error_type'])
            ? $decoded['error_type']
            : self::errorTypeForStatus($status);
        $errors = isset($decoded['errors']) && is_array($decoded['errors']) ? $decoded['errors'] : [];

        throw new QueMailerException(
            $message,
            $status,
            $errorType,
            $errors,
            $response['request_id'],
            $response['retry_after']
        );
    }

    /**
     * Accept a lone address array where a list is expected, so callers can write
     * 'to' => ['email' => ...] as well as 'to' => [['email' => ...]].
     *
     * @param array<string,mixed> $email
     * @return array<string,mixed>
     */
    private function normalizeEmail(array $email): array
    {
        foreach (['to', 'cc', 'bcc'] as $field) {
            if (isset($email[$field]) && is_array($email[$field]) && isset($email[$field]['email'])) {
                $email[$field] = [$email[$field]];
            }
        }

        return $email;
    }

    /**
     * Lightweight client-side check so obvious mistakes fail before a round
     * trip. Kept no stricter than the server.
     *
     * @param array<string,mixed> $email
     */
    private function validateSend(array $email): void
    {
        $errors = [];

        $fromEmail = isset($email['from']['email']) ? (string) $email['from']['email'] : '';
        if ($fromEmail === '') {
            $errors['from'] = '"from" is required';
        } elseif (!self::isEmail($fromEmail)) {
            $errors['from'] = '"from" is not a valid address';
        }

        $hasValidTo = false;
        if (isset($email['to']) && is_array($email['to'])) {
            foreach ($email['to'] as $recipient) {
                if (is_array($recipient) && isset($recipient['email']) && self::isEmail((string) $recipient['email'])) {
                    $hasValidTo = true;
                    break;
                }
            }
        }
        if (!$hasValidTo) {
            $errors['to'] = '"to" must contain at least one valid recipient';
        }

        if (!isset($email['subject']) || (string) $email['subject'] === '') {
            $errors['subject'] = '"subject" is required';
        }

        $html = isset($email['html']) ? (string) $email['html'] : '';
        $text = isset($email['text']) ? (string) $email['text'] : '';
        if ($html === '' && $text === '') {
            $errors['body'] = 'either "html" or "text" is required';
        }

        if (count($errors) === 0) {
            return;
        }

        $message = 'validation failed';
        foreach (['from', 'to', 'subject', 'body'] as $key) {
            if (isset($errors[$key])) {
                $message = $errors[$key];
                break;
            }
        }

        throw new QueMailerException($message, 422, 'validation_error', $errors);
    }

    private static function isEmail(string $value): bool
    {
        return (bool) preg_match('/^[^\s@]+@[^\s@]+\.[^\s@]+$/', $value);
    }

    private static function isPrintableAscii(string $value): bool
    {
        return (bool) preg_match('/^[\x21-\x7e]+$/D', $value);
    }

    private static function errorTypeForStatus(int $status): string
    {
        $map = [
            400 => 'validation_error',
            401 => 'authentication_error',
            402 => 'payment_required',
            403 => 'authentication_error',
            404 => 'not_found',
            409 => 'conflict',
            422 => 'validation_error',
            429 => 'rate_limit_error',
        ];
        if (isset($map[$status])) {
            return $map[$status];
        }

        return $status >= 500 ? 'server_error' : 'api_error';
    }
}
