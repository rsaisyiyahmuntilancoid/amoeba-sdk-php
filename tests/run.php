<?php

declare(strict_types=1);

require_once __DIR__ . '/../src/AmoebaClient.php';

use Amoeba\ServiceIntelligence\AmoebaClient;
use Amoeba\ServiceIntelligence\CircuitOpenException;

$fixtures = json_decode(file_get_contents(__DIR__ . '/../../contract-fixtures.json'), true, 512, JSON_THROW_ON_ERROR);

$tmpRouter = tempnam(sys_get_temp_dir(), 'amoeba_php_mock_');
$countFile = tempnam(sys_get_temp_dir(), 'amoeba_php_cnt_');
$failFile = tempnam(sys_get_temp_dir(), 'amoeba_php_fail_');
file_put_contents($countFile, '0');
file_put_contents($failFile, '0');

$routerCode = <<<'PHP'
<?php
$cntFile = getenv('MOCK_CNT_FILE');
$failFile = getenv('MOCK_FAIL_FILE');
$cnt = (int) file_get_contents($cntFile) + 1;
file_put_contents($cntFile, (string) $cnt);
$fixtures = json_decode(file_get_contents(getenv('MOCK_FIXTURES')), true);
if (file_get_contents($failFile) === '1') {
    http_response_code(503);
    echo 'down';
    exit;
}
header('Content-Type: application/json');
$method = $_SERVER['REQUEST_METHOD'];
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if ($method === 'POST' && $path === '/api/v1/services/register') {
    echo json_encode($fixtures['registration_response']);
} elseif ($method === 'POST' && str_ends_with($path, '/heartbeat')) {
    echo json_encode($fixtures['registration_response']);
} elseif ($method === 'GET' && str_starts_with($path, '/api/v1/discovery/services/payment-service')) {
    echo json_encode($fixtures['discovery_response']);
} elseif ($method === 'DELETE' && str_ends_with($path, '/registration')) {
    echo json_encode(['status' => 'deregistered']);
} else {
    http_response_code(404);
    echo '{}';
}
PHP;
file_put_contents($tmpRouter, $routerCode);

// Find free port
$sock = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
$name = stream_socket_get_name($sock, false);
fclose($sock);

$env = array_merge($_ENV, [
    'MOCK_CNT_FILE' => $countFile,
    'MOCK_FAIL_FILE' => $failFile,
    'MOCK_FIXTURES' => realpath(__DIR__ . '/../../contract-fixtures.json'),
]);
$proc = proc_open(
    ['php', '-S', $name, $tmpRouter],
    [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
    $pipes,
    null,
    $env
);
usleep(250000);

try {
    $client = new AmoebaClient([
        'base_url' => "http://{$name}",
        'token' => 'asi_php_tok',
        'discovery_cache_ttl_ms' => 5000,
        'max_retries' => 1,
        'retry_base_delay_ms' => 10,
        'circuit_failure_threshold' => 1,
        'circuit_reset_timeout_ms' => 60000,
    ]);

    $reg = $client->register($fixtures['registration_request']);
    if ($reg['lease_id'] !== 'lease-abc12345') {
        throw new RuntimeException('Expected lease-abc12345');
    }
    $client->reportHealth('degraded');
    $client->updateMetadata(['zone' => 'ap-1']);

    $d1 = $client->discover('payment-service', ['environment' => 'production']);
    if (count($d1) !== 1 || (int) $d1[0]['port'] !== 3001) {
        throw new RuntimeException('Discover mismatch');
    }
    $callsBeforeCache = (int) file_get_contents($countFile);
    $d2 = $client->discover('payment-service', ['environment' => 'production']);
    if (count($d2) !== 1 || (int) file_get_contents($countFile) !== $callsBeforeCache) {
        throw new RuntimeException('TTL cache check failed');
    }
    $client->close();

    // Secret exclusion guard
    $threw = false;
    try {
        $bad = $fixtures['registration_request'];
        $bad['metadata'] = ['db_password' => 'secret'];
        $client->register($bad);
    } catch (InvalidArgumentException) {
        $threw = true;
    }
    if (!$threw) {
        throw new RuntimeException('Expected InvalidArgumentException on secret metadata');
    }

    // Circuit breaker & fail-open
    file_put_contents($failFile, '1');
    $strict = new AmoebaClient([
        'base_url' => "http://{$name}",
        'max_retries' => 0,
        'circuit_failure_threshold' => 1,
        'circuit_reset_timeout_ms' => 60000,
        'fail_open_discovery' => false,
    ]);
    $firstFailed = false;
    try {
        $strict->discover('svc');
    } catch (\Throwable) {
        $firstFailed = true;
    }
    $circuitOpened = false;
    try {
        $strict->discover('svc');
    } catch (CircuitOpenException) {
        $circuitOpened = true;
    }
    if (!$firstFailed || !$circuitOpened) {
        throw new RuntimeException('Circuit breaker failed to open');
    }

    $failOpen = new AmoebaClient([
        'base_url' => "http://{$name}",
        'max_retries' => 0,
        'circuit_failure_threshold' => 1,
        'fail_open_discovery' => true,
    ]);
    if ($failOpen->discover('svc') !== []) {
        throw new RuntimeException('Fail-open did not return empty list');
    }

    echo "PHP SDK tests passed (requests served={$callsBeforeCache})\n";
} finally {
    proc_terminate($proc);
    proc_close($proc);
    @unlink($tmpRouter);
    @unlink($countFile);
    @unlink($failFile);
}
