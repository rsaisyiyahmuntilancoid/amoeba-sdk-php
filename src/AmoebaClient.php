<?php

declare(strict_types=1);

namespace Amoeba\ServiceIntelligence;

use InvalidArgumentException;
use RuntimeException;

final class CircuitOpenException extends RuntimeException
{
}

final class AmoebaHttpException extends RuntimeException
{
    public function __construct(public readonly int $statusCode, public readonly string $responseBody)
    {
        parent::__construct("Amoeba control plane returned HTTP {$statusCode}: {$responseBody}");
    }
}

final class AmoebaClient
{
    private const SECRET_MARKERS = [
        'password', 'passwd', 'pwd', 'secret', 'private_key',
        'privkey', 'api_key', 'apikey', '_token', '.env',
    ];

    private string $baseUrl;
    private string $token;
    private int $requestTimeoutMs;
    private int $maxRetries;
    private int $retryBaseDelayMs;
    private int $discoveryCacheTtlMs;
    private int $circuitFailureThreshold;
    private int $circuitResetTimeoutMs;
    private bool $failOpenDiscovery;
    private string $consumerService;

    private string $serviceId = '';
    private string $leaseId = '';
    private string $lastHealth = 'healthy';
    private int $failures = 0;
    private float $circuitOpenedAt = 0.0;

    /** @var array<string, array{instances: array<int, array<string, mixed>>, expires_at: float}> */
    private array $cache = [];

    /**
     * @param array<string, mixed> $config
     */
    public function __construct(array $config)
    {
        if (empty($config['base_url'])) {
            throw new InvalidArgumentException('base_url is required');
        }
        $this->baseUrl = rtrim((string) $config['base_url'], '/');
        $this->token = (string) ($config['token'] ?? '');
        $this->requestTimeoutMs = (int) ($config['request_timeout_ms'] ?? 5000);
        $this->maxRetries = (int) ($config['max_retries'] ?? 2);
        $this->retryBaseDelayMs = (int) ($config['retry_base_delay_ms'] ?? 100);
        $this->discoveryCacheTtlMs = (int) ($config['discovery_cache_ttl_ms'] ?? 15000);
        $this->circuitFailureThreshold = max(1, (int) ($config['circuit_failure_threshold'] ?? 5));
        $this->circuitResetTimeoutMs = max(100, (int) ($config['circuit_reset_timeout_ms'] ?? 15000));
        $this->failOpenDiscovery = (bool) ($config['fail_open_discovery'] ?? false);
        $this->consumerService = (string) ($config['consumer_service'] ?? '');
    }

    /**
     * @param array<string, mixed> $registration
     * @return array<string, mixed>
     */
    public function register(array $registration): array
    {
        $this->validateSafeMetadata($registration['metadata'] ?? []);
        $resp = $this->request('POST', '/api/v1/services/register', $registration);
        $this->serviceId = (string) ($resp['service_id'] ?? '');
        $this->leaseId = (string) ($resp['lease_id'] ?? '');
        if ($this->consumerService === '' && !empty($registration['service']['name'])) {
            $this->consumerService = (string) $registration['service']['name'];
        }
        return $resp;
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function heartbeat(array $payload = []): array
    {
        $this->validateSafeMetadata($payload['metadata'] ?? []);
        if ($this->serviceId === '') {
            throw new RuntimeException('service not registered');
        }
        $body = [
            'lease_id' => $payload['lease_id'] ?? $this->leaseId,
            'health_status' => $payload['health_status'] ?? $this->lastHealth,
        ];
        foreach (['version', 'dependencies', 'metadata'] as $field) {
            if (isset($payload[$field])) {
                $body[$field] = $payload[$field];
            }
        }
        $resp = $this->request('POST', '/api/v1/services/' . rawurlencode($this->serviceId) . '/heartbeat', $body);
        $this->leaseId = (string) ($resp['lease_id'] ?? $this->leaseId);
        $this->lastHealth = (string) $body['health_status'];
        return $resp;
    }

    /**
     * @return array<string, mixed>
     */
    public function reportHealth(string $status): array
    {
        return $this->heartbeat(['health_status' => $status]);
    }

    /**
     * @param array<string, string> $metadata
     * @param array<int, array<string, mixed>>|null $dependencies
     * @return array<string, mixed>
     */
    public function updateMetadata(array $metadata, ?array $dependencies = null): array
    {
        $payload = ['metadata' => $metadata];
        if ($dependencies !== null) {
            $payload['dependencies'] = $dependencies;
        }
        return $this->heartbeat($payload);
    }

    /**
     * @param array<string, mixed> $options
     * @return array<int, array<string, mixed>>
     */
    public function discover(string $serviceName, array $options = []): array
    {
        $env = (string) ($options['environment'] ?? '');
        $healthyOnly = array_key_exists('healthy_only', $options) ? (bool) $options['healthy_only'] : true;
        $cacheKey = "{$serviceName}|{$env}|" . ($healthyOnly ? '1' : '0');

        $nowMs = microtime(true) * 1000.0;
        if (isset($this->cache[$cacheKey]) && $nowMs < $this->cache[$cacheKey]['expires_at']) {
            return $this->cache[$cacheKey]['instances'];
        }

        $query = [
            'healthy_only' => $healthyOnly ? 'true' : 'false',
        ];
        if ($env !== '') {
            $query['env'] = $env;
        }
        if ($this->consumerService !== '') {
            $query['consumer'] = $this->consumerService;
        }

        try {
            $resp = $this->request(
                'GET',
                '/api/v1/discovery/services/' . rawurlencode($serviceName) . '?' . http_build_query($query)
            );
            $instances = is_array($resp['instances'] ?? null) ? $resp['instances'] : [];
            $this->cache[$cacheKey] = [
                'instances' => $instances,
                'expires_at' => (microtime(true) * 1000.0) + $this->discoveryCacheTtlMs,
            ];
            return $instances;
        } catch (\Throwable $e) {
            if ($this->failOpenDiscovery) {
                return $this->cache[$cacheKey]['instances'] ?? [];
            }
            throw $e;
        }
    }

    public function deregister(): void
    {
        if ($this->serviceId === '') {
            return;
        }
        $id = $this->serviceId;
        $this->serviceId = '';
        $this->request('DELETE', '/api/v1/services/' . rawurlencode($id) . '/registration');
    }

    public function close(): void
    {
        $this->deregister();
    }

    /**
     * @param array<mixed> $metadata
     */
    private function validateSafeMetadata(array $metadata): void
    {
        foreach ($metadata as $k => $_v) {
            $lk = strtolower(trim((string) $k));
            foreach (self::SECRET_MARKERS as $marker) {
                if (str_contains($lk, $marker)) {
                    throw new InvalidArgumentException("Metadata key '{$k}' violates ASI secret exclusion policy");
                }
            }
        }
    }

    /**
     * @param array<string, mixed>|null $body
     * @return array<string, mixed>
     */
    private function request(string $method, string $path, ?array $body = null): array
    {
        if ($this->failures >= $this->circuitFailureThreshold) {
            $elapsedMs = (microtime(true) * 1000.0) - $this->circuitOpenedAt;
            if ($elapsedMs < $this->circuitResetTimeoutMs) {
                throw new CircuitOpenException('Amoeba circuit breaker is open');
            }
        }

        $lastErr = null;
        for ($attempt = 0; $attempt <= $this->maxRetries; $attempt++) {
            if ($attempt > 0) {
                $jitter = random_int(0, max(1, intdiv($this->retryBaseDelayMs, 2)));
                $delayMs = ($this->retryBaseDelayMs * (2 ** ($attempt - 1))) + $jitter;
                usleep($delayMs * 1000);
            }

            try {
                [$status, $raw] = $this->executeCurl($method, $this->baseUrl . $path, $body);
                if ($status >= 200 && $status < 300) {
                    $this->failures = 0;
                    $this->circuitOpenedAt = 0.0;
                    if ($raw === '') {
                        return [];
                    }
                    $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
                    return is_array($decoded) ? $decoded : [];
                }
                $err = new AmoebaHttpException($status, $raw);
                if ($status < 500 && $status !== 429) {
                    $this->recordFailure();
                    throw $err;
                }
                $lastErr = $err;
            } catch (AmoebaHttpException $e) {
                if ($e->statusCode < 500 && $e->statusCode !== 429) {
                    throw $e;
                }
                $lastErr = $e;
            } catch (\Throwable $e) {
                $lastErr = $e;
            }
        }

        $this->recordFailure();
        throw $lastErr ?? new RuntimeException('Amoeba request failed');
    }

    private function recordFailure(): void
    {
        $this->failures++;
        if ($this->failures >= $this->circuitFailureThreshold && $this->circuitOpenedAt === 0.0) {
            $this->circuitOpenedAt = microtime(true) * 1000.0;
        }
    }

    /**
     * @param array<string, mixed>|null $body
     * @return array{int, string}
     */
    private function executeCurl(string $method, string $url, ?array $body): array
    {
        $ch = curl_init($url);
        if ($ch === false) {
            throw new RuntimeException('Failed to initialize cURL');
        }
        $headers = ['Accept: application/json'];
        if ($this->token !== '') {
            $headers[] = 'Authorization: Bearer ' . $this->token;
        }
        $payload = null;
        if ($body !== null) {
            $payload = json_encode($body, JSON_THROW_ON_ERROR);
            $headers[] = 'Content-Type: application/json';
        }

        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_TIMEOUT_MS => $this->requestTimeoutMs,
            CURLOPT_CONNECTTIMEOUT_MS => min($this->requestTimeoutMs, 2000),
        ]);
        if ($payload !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $payload);
        }

        $response = curl_exec($ch);
        if ($response === false) {
            $err = curl_error($ch);
            curl_close($ch);
            throw new RuntimeException("cURL error: {$err}");
        }
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        return [$status, (string) $response];
    }
}
