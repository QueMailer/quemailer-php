<?php

declare(strict_types=1);

namespace QueMailer\Tests;

use PHPUnit\Framework\TestCase;
use QueMailer\QueMailer;
use QueMailer\QueMailerException;

/**
 * A client that captures the request and returns a canned response instead of
 * hitting the network, so we test validation, request building and parsing.
 */
final class FakeQueMailer extends QueMailer
{
    /** @var array<string,mixed> */
    public array $lastRequest = [];

    public int $status = 200;

    public string $responseBody = '{}';

    public ?string $requestId = null;

    public ?int $retryAfterHeader = null;

    protected function rawRequest(string $method, string $url, ?string $payload, array $headers): array
    {
        $this->lastRequest = [
            'method' => $method,
            'url' => $url,
            'payload' => $payload,
            'headers' => $headers,
        ];

        return [
            'status' => $this->status,
            'body' => $this->responseBody,
            'request_id' => $this->requestId,
            'retry_after' => $this->retryAfterHeader,
        ];
    }
}

final class QueMailerTest extends TestCase
{
    private function client(): FakeQueMailer
    {
        return new FakeQueMailer('test_key');
    }

    public function testConstructorRejectsEmptyKey(): void
    {
        $this->expectException(QueMailerException::class);
        new QueMailer('   ');
    }

    public function testConstructorRejectsKeyWithWhitespace(): void
    {
        $this->expectException(QueMailerException::class);
        new QueMailer("bad\nkey");
    }

    public function testSendBuildsRequest(): void
    {
        $qm = $this->client();
        $qm->responseBody = '{"message_id":"m_123"}';

        $res = $qm->send([
            'from' => ['email' => 'hello@you.com', 'name' => 'Acme'],
            'to' => [['email' => 'jane@example.com']],
            'subject' => 'Hi',
            'html' => '<p>hi</p>',
        ]);

        $this->assertSame('m_123', $res['message_id']);
        $this->assertSame('POST', $qm->lastRequest['method']);
        $this->assertSame('https://api.quemailer.com/v1/messages', $qm->lastRequest['url']);
        $this->assertSame('Bearer test_key', $qm->lastRequest['headers']['Authorization']);
        $this->assertStringContainsString('quemailer-php/', $qm->lastRequest['headers']['User-Agent']);
        $this->assertStringContainsString('"subject":"Hi"', $qm->lastRequest['payload']);
    }

    public function testSendAcceptsLoneAddressForTo(): void
    {
        $qm = $this->client();
        $qm->responseBody = '{"message_id":"m_1"}';

        $qm->send([
            'from' => ['email' => 'hello@you.com'],
            'to' => ['email' => 'jane@example.com'],
            'subject' => 'Hi',
            'text' => 'hi',
        ]);

        $this->assertStringContainsString('"to":[{"email":"jane@example.com"}]', $qm->lastRequest['payload']);
    }

    public function testSendValidatesMissingFields(): void
    {
        $qm = $this->client();
        try {
            $qm->send(['to' => [['email' => 'jane@example.com']], 'subject' => 'Hi', 'html' => 'x']);
            $this->fail('expected validation error');
        } catch (QueMailerException $e) {
            $this->assertSame(422, $e->getStatusCode());
            $this->assertTrue($e->isValidationError());
            $this->assertArrayHasKey('from', $e->getErrors());
        }
    }

    public function testSendValidatesBodyRequired(): void
    {
        $qm = $this->client();
        $this->expectException(QueMailerException::class);
        $qm->send([
            'from' => ['email' => 'hello@you.com'],
            'to' => [['email' => 'jane@example.com']],
            'subject' => 'Hi',
        ]);
    }

    public function testBatchSendsIdempotencyKey(): void
    {
        $qm = $this->client();
        $qm->responseBody = '{"results":[{"status":"success","message_id":"m_1"}]}';

        $res = $qm->batch([[
            'from' => ['email' => 'hello@you.com'],
            'to' => [['email' => 'jane@example.com']],
            'subject' => 'Hi',
            'text' => 'hi',
        ]], 'batch-key-123');

        $this->assertSame('success', $res['results'][0]['status']);
        $this->assertSame('https://api.quemailer.com/v1/messages/batch', $qm->lastRequest['url']);
        $this->assertSame('batch-key-123', $qm->lastRequest['headers']['Idempotency-Key']);
        $this->assertStringStartsWith('{"emails":[', $qm->lastRequest['payload']);
    }

    public function testBatchRejectsEmpty(): void
    {
        $qm = $this->client();
        $this->expectException(QueMailerException::class);
        $qm->batch([]);
    }

    public function testBatchRejectsBadIdempotencyKey(): void
    {
        $qm = $this->client();
        $this->expectException(QueMailerException::class);
        $qm->batch([[
            'from' => ['email' => 'hello@you.com'],
            'to' => [['email' => 'jane@example.com']],
            'subject' => 'Hi',
            'text' => 'hi',
        ]], 'has space');
    }

    public function testGetMessageEncodesId(): void
    {
        $qm = $this->client();
        $qm->responseBody = '{"messageId":"m 1/2","recipientCount":1}';

        $res = $qm->getMessage('m 1/2');

        $this->assertSame('m 1/2', $res['messageId']);
        $this->assertSame('GET', $qm->lastRequest['method']);
        $this->assertSame('https://api.quemailer.com/v1/messages/m%201%2F2', $qm->lastRequest['url']);
        $this->assertNull($qm->lastRequest['payload']);
    }

    public function testErrorResponseThrowsWithEnvelope(): void
    {
        $qm = $this->client();
        $qm->status = 429;
        $qm->retryAfterHeader = 7;
        $qm->requestId = 'req_abc';
        $qm->responseBody = '{"status_code":429,"message":"slow down","error_type":"rate_limit_error","errors":{}}';

        try {
            $qm->send([
                'from' => ['email' => 'hello@you.com'],
                'to' => [['email' => 'jane@example.com']],
                'subject' => 'Hi',
                'text' => 'hi',
            ]);
            $this->fail('expected error');
        } catch (QueMailerException $e) {
            $this->assertSame(429, $e->getStatusCode());
            $this->assertTrue($e->isRateLimitError());
            $this->assertSame('slow down', $e->getMessage());
            $this->assertSame('rate_limit_error', $e->getErrorType());
            $this->assertSame(7, $e->getRetryAfter());
            $this->assertSame('req_abc', $e->getRequestId());
        }
    }

    public function testPartial207IsSuccess(): void
    {
        $qm = $this->client();
        $qm->status = 207;
        $qm->responseBody = '{"results":[{"status":"success"},{"status":"error"}]}';

        $res = $qm->batch([
            ['from' => ['email' => 'a@you.com'], 'to' => [['email' => 'x@example.com']], 'subject' => 'S', 'text' => 't'],
            ['from' => ['email' => 'a@you.com'], 'to' => [['email' => 'y@example.com']], 'subject' => 'S', 'text' => 't'],
        ]);

        $this->assertCount(2, $res['results']);
    }
}
