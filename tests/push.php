<?php
declare(strict_types=1);
define('KFP_APP', true);
require_once __DIR__ . '/../api.php';

function expect_payload(array $expected, string $message, string $title, string $messagePath, string $titlePath, string $id = '', string $idPath = 'id'): void {
    api_validate_push('POST', $messagePath, $titlePath, $idPath);
    $actual = api_push_payload($message, $title, $messagePath, $titlePath, $id, $idPath);
    if ($actual !== $expected) throw new RuntimeException('Unexpected push payload: ' . json_encode($actual, JSON_THROW_ON_ERROR));
}

expect_payload(['message' => 'Hello', 'title' => 'News'], 'Hello', 'News', 'message', 'title');
expect_payload(['notification' => ['message' => 'Hello', 'title' => 'News']], 'Hello', 'News', 'notification.message', 'notification.title');
expect_payload(['body' => ['text' => 'Hello'], 'heading' => ['text' => 'News']], 'Hello', 'News', 'body.text', 'heading.text');
expect_payload(['message' => '0', 'title' => '0'], '0', '0', 'message', 'title');
expect_payload(['message' => 'Hello', 'messageTitle' => 'News'], 'Hello', 'News', 'message', 'messageTitle');
expect_payload(['message' => str_repeat('m', 4000), 'title' => str_repeat('t', 200)], str_repeat('m', 4000), str_repeat('t', 200), 'message', 'title');
expect_payload(['message' => 'Hello', 'title' => 'News', 'id' => '0'], 'Hello', 'News', 'message', 'title', '0');
expect_payload(['notification' => ['message' => 'Hello', 'title' => 'News', 'deeplink' => ['id' => 'article-42']]], 'Hello', 'News', 'notification.message', 'notification.title', 'article-42', 'notification.deeplink.id');
expect_payload(['message' => 'Hello', 'title' => 'News'], 'Hello', 'News', 'message', 'title', " \t\n", 'deeplink.id');
expect_payload(['message' => 'Hello', 'title' => 'News', 'id' => str_repeat('i', 200)], 'Hello', 'News', 'message', 'title', str_repeat('i', 200));

try {
    api_push_payload('Hello', 'News', 'message', 'title', str_repeat('i', 201));
    throw new LogicException('An oversized ID was accepted.');
} catch (RuntimeException $e) {
}

foreach (['', 'deeplink..id', str_repeat('i', 201), 'message', 'message.id', 'notification.title', 'notification.title.id', 'notification'] as $idPath) {
    try {
        api_validate_push('POST', 'message', 'notification.title', $idPath);
    } catch (RuntimeException $e) {
        continue;
    }
    throw new RuntimeException('Invalid ID mapping was accepted.');
}

foreach ([
    ['https://example.com/push', 'general', 'https://example.com/push?topic=general'],
    ['https://example.com/push?', 'wekdienst', 'https://example.com/push?topic=wekdienst'],
    ['https://example.com/push?key=a%20b&flag', 'wekdienst', 'https://example.com/push?key=a%20b&flag&topic=wekdienst'],
    ['https://example.com/push?topic=old&key=a%2Bb&topic=other', 'general', 'https://example.com/push?key=a%2Bb&topic=general'],
    ['https://example.com/push?%74opic=old', 'wekdienst', 'https://example.com/push?topic=wekdienst'],
] as [$url, $topic, $expected]) {
    if (api_push_url($url, $topic) !== $expected) throw new RuntimeException('Unexpected push URL.');
}
foreach (['', 'Algemeen', 'Wekdienst', 'unknown', 'general&extra=value'] as $topic) {
    try {
        api_push_url('https://example.com/push', $topic);
    } catch (RuntimeException $e) {
        continue;
    }
    throw new RuntimeException('An invalid topic was accepted.');
}

foreach ([
    ['Hello', ''],
    ['Hello', " \t\n"],
    ['Hello', str_repeat('t', 201)],
    ['', 'News'],
    [" \t\n", 'News'],
    [str_repeat('m', 4001), 'News'],
] as [$message, $title]) {
    try {
        api_push_payload($message, $title, 'message', 'title');
    } catch (RuntimeException $e) {
        continue;
    }
    throw new RuntimeException('Invalid push title or message was accepted.');
}

foreach (['POST', 'PUT', 'PATCH', 'DELETE'] as $method) {
    api_validate_push($method, 'notification.message', 'notification.title');
}
api_validate_push('POST', str_repeat('m', 200), 'title');

foreach ([
    ['TRACE', 'message', 'title'],
    ["POST\r\nX-Injected: yes", 'message', 'title'],
    ['POST', '', 'title'],
    ['POST', 'message', ''],
    ['POST', 'message', 'notification..title'],
    ['POST', 'notification-message', 'title'],
    ['POST', 'message', str_repeat('t', 201)],
    ['POST', str_repeat('m', 201), 'title'],
    ['POST', 'notification', 'notification'],
    ['POST', 'notification', 'notification.title'],
    ['POST', 'notification.message', 'notification'],
] as [$method, $messagePath, $titlePath]) {
    try {
        api_validate_push($method, $messagePath, $titlePath);
    } catch (RuntimeException $e) {
        continue;
    }
    throw new RuntimeException('Invalid push configuration was accepted.');
}

echo "Push payload and configuration checks passed.\n";
