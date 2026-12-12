<?php

declare(strict_types=1);

require_once __DIR__ . '/../src/Gateway.php';

use LlmGateway\Gateway;

$dataDir = __DIR__ . '/../data';
if (!is_dir($dataDir)) {
    mkdir($dataDir, 0775, true);
}

$ttl = (int) (getenv('LLM_CACHE_TTL') ?: 3600);
$budget = (float) (getenv('LLM_MAX_BUDGET_USD') ?: 25.0);
$upstream = (string) (getenv('LLM_UPSTREAM_URL') ?: 'https://api.openai.com/v1/chat/completions');
$apiKey = (string) (getenv('LLM_API_KEY') ?: '');

$gateway = new Gateway('sqlite:' . $dataDir . '/gateway.sqlite', $ttl, $budget);
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$path = trim((string) parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH), '/');

// OpenAI-compatible endpoint: POST /v1/chat/completions
if ($path === 'v1/chat/completions' && $method === 'POST') {
    header('Content-Type: application/json; charset=utf-8');
    $payload = json_decode((string) file_get_contents('php://input'), true);
    if (!is_array($payload)) {
        http_response_code(400);
        echo json_encode(['error' => ['message' => 'Invalid JSON payload']]);
        exit;
    }
    $clientId = (string) ($_SERVER['HTTP_X_CLIENT_ID'] ?? 'default');
    try {
        $result = $gateway->chatCompletions($payload, $upstream, $apiKey, $clientId);
        header('X-Cache: ' . ($result['cache_hit'] ? 'HIT' : 'MISS'));
        header('X-Gateway-Cost-USD: ' . number_format($result['cost_usd'], 6, '.', ''));
        echo json_encode($result['response'], JSON_UNESCAPED_SLASHES);
    } catch (\Throwable $e) {
        http_response_code(502);
        echo json_encode(['error' => ['message' => $e->getMessage()]]);
    }
    exit;
}

if ($path === 'api/stats') {
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($gateway->getStats());
    exit;
}

$stats = $gateway->getStats();
$logs = $gateway->getRecentLogs(15);
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <title>llm-gateway-php — Noir AI Proxy Dashboard</title>
  <style>
    * { box-sizing: border-box; font-family: 'Segoe UI', system-ui, sans-serif; }
    body { margin: 0; background: #050507; color: #e4e4e9; padding: 40px 18px; display: flex; justify-content: center; }
    .wrap { width: 100%; max-width: 820px; }
    h1 { margin: 0 0 6px; color: #fff; font-size: 32px; letter-spacing: -0.5px; }
    .sub { color: #848490; margin: 0 0 24px; font-size: 14px; }
    .grid { display: grid; grid-template-columns: repeat(4, 1fr); gap: 12px; margin-bottom: 18px; }
    .tile { background: #0c0c0f; border: 1px solid #1f1f26; border-radius: 12px; padding: 14px; }
    .k { font-size: 11px; color: #7a7a86; text-transform: uppercase; }
    .v { font-size: 22px; font-weight: 700; color: #fff; margin-top: 4px; }
    .cyan { color: #00d4ff; }
    .card { background: #0c0c0f; border: 1px solid #1f1f26; border-radius: 14px; padding: 18px; }
    table { width: 100%; border-collapse: collapse; font-size: 13px; }
    th, td { text-align: left; padding: 10px 8px; border-bottom: 1px solid #18181f; }
    th { color: #7a7a86; font-size: 11px; text-transform: uppercase; }
    .pill { display: inline-block; padding: 2px 8px; border-radius: 99px; font-size: 11px; font-weight: 600; }
    .hit { background: #07222b; color: #00d4ff; }
    .miss { background: #191922; color: #9a9aa8; }
  </style>
</head>
<body>
  <div class="wrap">
    <h1>llm-gateway-php.</h1>
    <p class="sub">OpenAI-compatible AI proxy, response cache &amp; token cost ledger in pure PHP 8 + SQLite.</p>

    <div class="grid">
      <div class="tile"><div class="k">Requests</div><div class="v"><?= (int) $stats['requests'] ?></div></div>
      <div class="tile"><div class="k">Cache Hit Rate</div><div class="v cyan"><?= number_format((float) $stats['hit_rate_pct'], 1) ?>%</div></div>
      <div class="tile"><div class="k">Total Spent</div><div class="v">$<?= number_format((float) $stats['total_cost_usd'], 4) ?></div></div>
      <div class="tile"><div class="k">Saved by Cache</div><div class="v cyan">$<?= number_format((float) $stats['saved_usd'], 4) ?></div></div>
    </div>

    <div class="card">
      <table>
        <thead><tr><th>Client</th><th>Model</th><th>Tokens (In/Out)</th><th>Cost</th><th>Cache</th><th>UTC</th></tr></thead>
        <tbody>
          <?php if (empty($logs)): ?>
            <tr><td colspan="6" style="color:#6c6c78">Send a POST request to <code>/v1/chat/completions</code> to see live usage.</td></tr>
          <?php else: foreach ($logs as $l): ?>
            <tr>
              <td><?= htmlspecialchars((string) $l['client_id']) ?></td>
              <td><?= htmlspecialchars((string) $l['model']) ?></td>
              <td><?= (int) $l['prompt_tokens'] ?> / <?= (int) $l['completion_tokens'] ?></td>
              <td>$<?= number_format((float) $l['cost_usd'], 5) ?></td>
              <td><span class="pill <?= $l['cache_hit'] ? 'hit' : 'miss' ?>"><?= $l['cache_hit'] ? 'HIT' : 'MISS' ?></span></td>
              <td style="color:#6c6c78"><?= htmlspecialchars((string) $l['created_at']) ?></td>
            </tr>
          <?php endforeach; endif; ?>
        </tbody>
      </table>
    </div>
  </div>
</body>
</html>
