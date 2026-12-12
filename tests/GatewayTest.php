<?php

declare(strict_types=1);

require_once __DIR__ . '/../src/Gateway.php';

use LlmGateway\Gateway;

function assertTrue(bool $cond, string $msg): void
{
    if (!$cond) {
        fwrite(STDERR, "FAIL: {$msg}\n");
        exit(1);
    }
}

$upstreamCalls = 0;
$mockTransport = function (string $url, array $payload, array $headers) use (&$upstreamCalls): array {
    $upstreamCalls++;
    return [
        'id' => 'chatcmpl-test-' . $upstreamCalls,
        'model' => $payload['model'],
        'choices' => [['message' => ['role' => 'assistant', 'content' => 'Hello from mock LLM!']]],
        'usage' => ['prompt_tokens' => 1000, 'completion_tokens' => 500],
    ];
};

$gw = new Gateway('sqlite::memory:', 3600, 0.01, $mockTransport);
$req = ['model' => 'gpt-4o', 'messages' => [['role' => 'user', 'content' => 'Explain MCP in 1 line']]];

// 1. First call misses cache & records cost
$r1 = $gw->chatCompletions($req, 'https://api.openai.com/v1/chat/completions', 'test-key', 'app-a');
assertTrue($r1['cache_hit'] === false, 'First call must be a cache MISS');
assertTrue($upstreamCalls === 1, 'Upstream should be called once');
assertTrue($r1['cost_usd'] > 0, 'Cost should be > 0 for gpt-4o');

// 2. Identical second call hits cache ($0, zero upstream call)
$r2 = $gw->chatCompletions($req, 'https://api.openai.com/v1/chat/completions', 'test-key', 'app-a');
assertTrue($r2['cache_hit'] === true, 'Second identical call must be a cache HIT');
assertTrue($upstreamCalls === 1, 'Upstream must not be called on cache HIT');

$stats = $gw->getStats();
assertTrue($stats['requests'] === 2 && $stats['cache_hits'] === 1 && $stats['hit_rate_pct'] === 50.0, 'Stats hit rate should be 50%');

// 3. Budget guard enforcement
$blocked = false;
try {
    $gw->chatCompletions(['model' => 'gpt-4o', 'messages' => [['role' => 'user', 'content' => 'Prompt 2']]], 'https://api.openai.com/v1/chat/completions', 'test-key', 'app-a');
    $gw->chatCompletions(['model' => 'gpt-4o', 'messages' => [['role' => 'user', 'content' => 'Prompt 3']]], 'https://api.openai.com/v1/chat/completions', 'test-key', 'app-a');
} catch (RuntimeException $e) {
    $blocked = str_contains($e->getMessage(), 'Budget limit exceeded');
}
assertTrue($blocked, 'Budget guard must block requests once client exceeds maxBudgetUsd');

echo "All llm-gateway-php tests passed.\n";
