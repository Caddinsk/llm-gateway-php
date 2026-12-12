<?php

declare(strict_types=1);

namespace LlmGateway;

use PDO;
use RuntimeException;

final class Gateway
{
    private PDO $pdo;
    private int $cacheTtlSeconds;
    private float $maxBudgetUsd;

    /** @var callable(string, array<string, mixed>, array<string, string>): array<string, mixed> */
    private $transport;

    /** @var array<string, array{in: float, out: float}> USD per 1M tokens */
    private const PRICING = [
        'gpt-4o'             => ['in' => 2.50, 'out' => 10.00],
        'gpt-4o-mini'        => ['in' => 0.15, 'out' => 0.60],
        'gemini-2.5-flash'   => ['in' => 0.15, 'out' => 0.60],
        'claude-3-5-sonnet'  => ['in' => 3.00, 'out' => 15.00],
        'llama3'             => ['in' => 0.00, 'out' => 0.00],
    ];

    /**
     * @param callable|null $transport Optional custom HTTP transport for testing
     */
    public function __construct(
        string $dsn,
        int $cacheTtlSeconds = 3600,
        float $maxBudgetUsd = 25.0,
        ?callable $transport = null
    ) {
        $this->pdo = new PDO($dsn);
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $this->cacheTtlSeconds = $cacheTtlSeconds;
        $this->maxBudgetUsd = $maxBudgetUsd;
        $this->transport = $transport ?? [$this, 'defaultCurlTransport'];
        $this->migrate();
    }

    private function migrate(): void
    {
        $this->pdo->exec(
            'CREATE TABLE IF NOT EXISTS response_cache (
                cache_key TEXT PRIMARY KEY,
                model TEXT NOT NULL,
                response_json TEXT NOT NULL,
                estimated_cost_usd REAL NOT NULL DEFAULT 0,
                expires_at INTEGER NOT NULL
            )'
        );
        $this->pdo->exec(
            'CREATE TABLE IF NOT EXISTS usage_ledger (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                client_id TEXT NOT NULL,
                model TEXT NOT NULL,
                prompt_tokens INTEGER NOT NULL,
                completion_tokens INTEGER NOT NULL,
                cost_usd REAL NOT NULL,
                saved_usd REAL NOT NULL DEFAULT 0,
                cache_hit INTEGER NOT NULL DEFAULT 0,
                created_at TEXT NOT NULL
            )'
        );
    }

    public static function estimateCostUsd(string $model, int $promptTokens, int $completionTokens): float
    {
        $key = strtolower($model);
        $rates = ['in' => 0.50, 'out' => 1.50];
        foreach (self::PRICING as $prefix => $r) {
            if (str_contains($key, $prefix)) {
                $rates = $r;
                break;
            }
        }
        $cost = ($promptTokens / 1_000_000.0) * $rates['in']
              + ($completionTokens / 1_000_000.0) * $rates['out'];
        return round($cost, 6);
    }

    /**
     * @param array<string, mixed> $payload OpenAI-compatible chat completions payload
     * @return array{response: array<string, mixed>, cache_hit: bool, cost_usd: float}
     */
    public function chatCompletions(
        array $payload,
        string $upstreamUrl,
        string $apiKey,
        string $clientId = 'default'
    ): array {
        $model = (string) ($payload['model'] ?? 'gpt-4o-mini');
        $cacheKey = hash('sha256', json_encode([
            'upstream' => $upstreamUrl,
            'model' => $model,
            'temperature' => $payload['temperature'] ?? 1.0,
            'messages' => $payload['messages'] ?? [],
        ]));

        // 1. Check response cache (instant 0ms, $0 hit!)
        $nowTs = time();
        $stmt = $this->pdo->prepare('SELECT response_json, estimated_cost_usd FROM response_cache WHERE cache_key = :k AND expires_at > :now LIMIT 1');
        $stmt->execute([':k' => $cacheKey, ':now' => $nowTs]);
        $cached = $stmt->fetch();
        if ($cached) {
            $decoded = json_decode((string) $cached['response_json'], true) ?: [];
            $saved = (float) $cached['estimated_cost_usd'];
            $this->recordUsage($clientId, $model, 0, 0, 0.0, $saved, true);
            return ['response' => $decoded, 'cache_hit' => true, 'cost_usd' => 0.0];
        }

        // 2. Enforce client budget guard before hitting upstream API
        $spent = $this->getClientSpentUsd($clientId);
        if ($spent >= $this->maxBudgetUsd) {
            throw new RuntimeException(sprintf('Budget limit exceeded for client "%s" ($%.4f / $%.2f).', $clientId, $spent, $this->maxBudgetUsd));
        }

        // 3. Call upstream provider
        $headers = [
            'Content-Type' => 'application/json',
            'Authorization' => 'Bearer ' . $apiKey,
        ];
        $response = ($this->transport)($upstreamUrl, $payload, $headers);

        $usage = $response['usage'] ?? [];
        $inTok = (int) ($usage['prompt_tokens'] ?? 0);
        $outTok = (int) ($usage['completion_tokens'] ?? 0);
        $cost = self::estimateCostUsd($model, $inTok, $outTok);

        // 4. Store in cache & ledger
        if ($this->cacheTtlSeconds > 0 && empty($payload['stream'])) {
            $ins = $this->pdo->prepare(
                'INSERT OR REPLACE INTO response_cache (cache_key, model, response_json, estimated_cost_usd, expires_at)
                 VALUES (:k, :m, :r, :c, :exp)'
            );
            $ins->execute([
                ':k' => $cacheKey,
                ':m' => $model,
                ':r' => json_encode($response, JSON_UNESCAPED_SLASHES),
                ':c' => $cost,
                ':exp' => $nowTs + $this->cacheTtlSeconds,
            ]);
        }

        $this->recordUsage($clientId, $model, $inTok, $outTok, $cost, 0.0, false);
        return ['response' => $response, 'cache_hit' => false, 'cost_usd' => $cost];
    }

    public function getClientSpentUsd(string $clientId): float
    {
        $stmt = $this->pdo->prepare('SELECT COALESCE(SUM(cost_usd), 0) AS total FROM usage_ledger WHERE client_id = :c');
        $stmt->execute([':c' => $clientId]);
        return (float) ($stmt->fetch()['total'] ?? 0.0);
    }

    /** @return array<string, mixed> */
    public function getStats(): array
    {
        $row = $this->pdo->query(
            'SELECT
                COUNT(*) AS requests,
                COALESCE(SUM(cache_hit), 0) AS cache_hits,
                COALESCE(SUM(prompt_tokens + completion_tokens), 0) AS total_tokens,
                COALESCE(SUM(cost_usd), 0) AS total_cost_usd,
                COALESCE(SUM(saved_usd), 0) AS saved_usd
             FROM usage_ledger'
        )->fetch();

        $reqs = (int) ($row['requests'] ?? 0);
        $hits = (int) ($row['cache_hits'] ?? 0);
        return [
            'requests' => $reqs,
            'cache_hits' => $hits,
            'hit_rate_pct' => $reqs > 0 ? round(($hits / $reqs) * 100.0, 1) : 0.0,
            'total_tokens' => (int) ($row['total_tokens'] ?? 0),
            'total_cost_usd' => round((float) ($row['total_cost_usd'] ?? 0.0), 6),
            'saved_usd' => round((float) ($row['saved_usd'] ?? 0.0), 6),
        ];
    }

    /** @return array<int, array<string, mixed>> */
    public function getRecentLogs(int $limit = 15): array
    {
        $stmt = $this->pdo->prepare('SELECT client_id, model, prompt_tokens, completion_tokens, cost_usd, cache_hit, created_at FROM usage_ledger ORDER BY id DESC LIMIT :lim');
        $stmt->bindValue(':lim', max(1, min(100, $limit)), PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll();
    }

    private function recordUsage(string $clientId, string $model, int $inTok, int $outTok, float $cost, float $saved, bool $hit): void
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO usage_ledger (client_id, model, prompt_tokens, completion_tokens, cost_usd, saved_usd, cache_hit, created_at)
             VALUES (:c, :m, :in, :out, :cost, :saved, :hit, :now)'
        );
        $stmt->execute([
            ':c' => $clientId,
            ':m' => $model,
            ':in' => $inTok,
            ':out' => $outTok,
            ':cost' => $cost,
            ':saved' => $saved,
            ':hit' => $hit ? 1 : 0,
            ':now' => gmdate('Y-m-d H:i:s'),
        ]);
    }

    /**
     * @param array<string, mixed> $payload
     * @param array<string, string> $headers
     * @return array<string, mixed>
     */
    private function defaultCurlTransport(string $url, array $payload, array $headers): array
    {
        $ch = curl_init($url);
        if ($ch === false) {
            throw new RuntimeException('Failed to initialize cURL.');
        }
        $hdrLines = [];
        foreach ($headers as $k => $v) {
            $hdrLines[] = $k . ': ' . $v;
        }
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => $hdrLines,
            CURLOPT_POSTFIELDS => json_encode($payload),
            CURLOPT_TIMEOUT => 60,
        ]);
        $raw = curl_exec($ch);
        $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);

        if ($raw === false || $httpCode >= 400) {
            throw new RuntimeException('Upstream error (' . $httpCode . '): ' . ($err ?: (string) $raw));
        }
        return json_decode((string) $raw, true) ?: [];
    }
}
