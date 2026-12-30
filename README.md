# QueMailer PHP SDK

Official PHP SDK for [QueMailer](https://quemailer.com), a transactional email API.

- Zero dependencies — just the `curl` and `json` extensions.
- Single send, batch send, and message status.
- Clear exceptions with the HTTP status, error type, and field errors.

## Requirements

PHP 7.4+ with the `curl` and `json` extensions.

## Install

```bash
composer require quemailer/quemailer-php
```

## Usage

```php
use QueMailer\QueMailer;
use QueMailer\QueMailerException;

$qm = new QueMailer('your_api_key');

try {
    $res = $qm->send([
        'from'    => ['email' => 'hello@you.com', 'name' => 'Acme'],
        'to'      => [['email' => 'jane@example.com']],
        'subject' => 'Welcome',
        'html'    => '<p>Hello!</p>',
    ]);

    echo $res['message_id'];
} catch (QueMailerException $e) {
    echo $e->getMessage();        // human-readable
    echo $e->getStatusCode();     // HTTP status (0 on a network/timeout failure)
    echo $e->getErrorType();      // e.g. "validation_error"
    print_r($e->getErrors());     // field-level errors, when present
}
```

An address is `['email' => ..., 'name' => ... (optional)]`. Anywhere a list of
addresses is accepted (`to`, `cc`, `bcc`) you may pass a single address array
directly instead of wrapping it in a list.

### All send options

```php
$qm->send([
    'from'     => ['email' => 'hello@you.com', 'name' => 'Acme'],
    'to'       => [['email' => 'jane@example.com', 'name' => 'Jane']],
    'cc'       => [['email' => 'cc@example.com']],
    'bcc'      => [['email' => 'bcc@example.com']],
    'reply_to' => ['email' => 'support@you.com'],
    'subject'  => 'Welcome',
    'html'     => '<p>Hello!</p>',
    'text'     => 'Hello!',          // optional; generated from html when omitted
    'headers'  => ['X-Entity-Ref-ID' => 'abc'],
    'attachments' => [[
        'type'       => 'application/pdf',
        'name'       => 'invoice.pdf',
        'content'    => base64_encode($bytes),
        'content_id' => 'invoice',   // optional; for inline images via <img src="cid:invoice">
    ]],
]);
```

### Batch

Send 1–100 emails in one request. Each is validated and billed on its own, so
the call returns one result per email instead of throwing on a single bad one.

```php
$res = $qm->batch([
    ['from' => ['email' => 'hello@you.com'], 'to' => [['email' => 'a@example.com']], 'subject' => 'Hi', 'html' => '<p>1</p>'],
    ['from' => ['email' => 'hello@you.com'], 'to' => [['email' => 'b@example.com']], 'subject' => 'Hi', 'html' => '<p>2</p>'],
]);

foreach ($res['results'] as $i => $r) {
    // $r['status'] is "success", "error" or "spam"
    echo $r['status'] === 'success' ? $r['message_id'] : $r['message'];
}
```

Pass an idempotency key to make a retry safe — a repeat with the same key and
body returns the original response and sends nothing again:

```php
$qm->batch($emails, 'order-4815-confirmation');
```

### Message status

`send` accepts and bills a message; poll its status for the final
per-recipient outcome (keys are camelCase, as the API returns them):

```php
$status = $qm->getMessage('m_123');
echo $status['recipientCount'];
```

## License

[MIT](LICENSE)
