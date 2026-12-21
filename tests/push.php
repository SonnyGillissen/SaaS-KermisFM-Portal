<?php
declare(strict_types=1);
define('KFP_APP', true);
require_once __DIR__ . '/../api.php';

function expect_payload(array $expected, string $message, string $title, string $messagePath, string $titlePath): void {
    api_validate_push('POST', $messagePath, $titlePath);
    $actual = api_push_payload($message, $title, $messagePath, $titlePath);
    if ($actual !== $expected) throw new RuntimeException('Unexpected push payload: ' . json_encode($actual, JSON_THROW_ON_ERROR));
}

expect_payload(['message' => 'Hello', 'title' => 'News'], 'Hello', 'News', 'message', 'title');
expect_payload(['notification' => ['message' => 'Hello', 'title' => 'News']], 'Hello', 'News', 'notification.message', 'notification.title');
expect_payload(['body' => ['text' => 'Hello'], 'heading' => ['text' => 'News']], 'Hello', 'News', 'body.text', 'heading.text');
expect_payload(['message' => '0', 'title' => '0'], '0', '0', 'message', 'title');
expect_payload(['message' => 'Hello', 'messageTitle' => 'News'], 'Hello', 'News', 'message', 'messageTitle');
expect_payload(['message' => str_repeat('m', 4000), 'title' => str_repeat('t', 200)], str_repeat('m', 4000), str_repeat('t', 200), 'message', 'title');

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
