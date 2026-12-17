# Amoeba ASI SDK for PHP

Memerlukan PHP 8.1+, cURL, dan JSON. Tambahkan path repository lokal di `composer.json` aplikasi:

```json
{
  "repositories": [{"type": "path", "url": "../Amoeba RS/sdks/php", "options": {"symlink": true}}],
  "require": {"amoeba/service-intelligence-sdk": "*"}
}
```

Lalu jalankan `composer update amoeba/service-intelligence-sdk`. Untuk PHP-FPM, jadwalkan heartbeat dari worker/scheduler; jangan mengandalkan loop yang hidup di antara request. Adapter Laravel tersedia di `Amoeba\ServiceIntelligence\Laravel\AmoebaServiceProvider`. Packagist belum diterbitkan.
