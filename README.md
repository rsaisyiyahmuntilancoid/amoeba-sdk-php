# Amoeba ASI SDK for PHP

SDK PHP untuk Amoeba Service Intelligence (ASI). Mendukung PHP web process, PHP-FPM, worker, dan Laravel.

## Persyaratan

- PHP 8.1+
- ekstensi `curl`
- ekstensi `json`
- Credential `asi_*` khusus service
- Registry Amoeba yang dapat dijangkau

## Instalasi lokal

Tambahkan path repository ke `composer.json` aplikasi:

```json
{
  "repositories": [
    {
      "type": "path",
      "url": "../amoeba/SDKs/php",
      "options": {"symlink": true}
    }
  ],
  "require": {
    "amoeba/service-intelligence-sdk": "*"
  }
}
```

```sh
composer update amoeba/service-intelligence-sdk
```

Paket belum dipublikasikan ke Packagist.

## Konfigurasi

```dotenv
AMOEBA_REGISTRY_URL=http://192.168.30.121:8080
AMOEBA_CREDENTIAL=asi_xxx
AMOEBA_SERVICE_NAME=orders-api
AMOEBA_SERVICE_ID=orders-api-prod-01
AMOEBA_ENVIRONMENT=production
AMOEBA_VERSION=1.0.0
AMOEBA_HOST_ID=host-orders-01
AMOEBA_ADVERTISED_ADDRESS=192.168.30.240
AMOEBA_PORT=9696
```

Jangan commit credential.

## Penggunaan

```php
use Amoeba\ServiceIntelligence\AmoebaClient;

$client = new AmoebaClient([
    'base_url' => getenv('AMOEBA_REGISTRY_URL'),
    'token' => getenv('AMOEBA_CREDENTIAL'),
    'fail_open_discovery' => true,
]);

$client->register([
    'service' => [
        'id' => getenv('AMOEBA_SERVICE_ID'),
        'name' => getenv('AMOEBA_SERVICE_NAME'),
        'environment' => getenv('AMOEBA_ENVIRONMENT'),
        'version' => getenv('AMOEBA_VERSION'),
    ],
    'runtime' => [
        'language' => 'php',
        'language_version' => PHP_VERSION,
    ],
    'network' => [
        'host_id' => getenv('AMOEBA_HOST_ID'),
        'address' => getenv('AMOEBA_ADVERTISED_ADDRESS'),
        'port' => (int) getenv('AMOEBA_PORT'),
        'protocol' => 'http',
    ],
    'health' => [
        'liveness' => '/health/live',
        'readiness' => '/health/ready',
    ],
]);

$client->heartbeat();
```

SDK tidak menyediakan loop berbasis thread. Untuk PHP-FPM, kirim heartbeat dari cron, queue worker, atau scheduled task yang tetap hidup.

Saat shutdown worker:

```php
$client->close();
```

## API

- `register(array)`
- `heartbeat(array)`
- `reportHealth(status)`
- `updateMetadata(metadata, dependencies)`
- `discover(name, options)`
- `deregister()`
- `close()`

## Laravel

Package menyediakan `AmoebaServiceProvider` dengan route health contoh:

- `GET /health/live`
- `GET /health/ready`

Daftarkan package melalui Composer/auto-discovery, lalu integrasikan client dengan lifecycle aplikasi atau worker.

## Heartbeat dan discovery

```php
$client->reportHealth('degraded');

$instances = $client->discover('payment-api', [
    'environment' => 'production',
    'healthy_only' => true,
]);
```

Status valid: `healthy`, `degraded`, `unhealthy`. Kunci metadata rahasia ditolak.

## Troubleshooting

- `401`: credential salah atau tidak dikirim sebagai `Bearer`.
- `403`: nama service/environment tidak sesuai identity.
- `400 network.host_id is required`: field host ID kosong.
- Instance expired: hanya heartbeat sekali tidak cukup; PHP-FPM memerlukan scheduler/worker berkala.
- `composer` tidak menemukan package: cek repository path dan jalankan `composer dump-autoload`.

Test:

```sh
cd SDKs/php
composer test
```
