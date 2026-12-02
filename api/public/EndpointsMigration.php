<?php
use App\Services\MigrationService;

/** @var MigrationService $migration */

$api->addEndpoint('GET', '/', function () use ($migration) {
    header("Content-Type: text/html; charset=UTF-8");

    require __DIR__ . '/../admin/migrations.php';
});

$api->addEndpoint('POST', '/', function () use ($migration) {
    header("Content-Type: text/html; charset=UTF-8");

    try {
        $ran = (new MigrationService())->run();
        echo "<h3>Done</h3><p>Applied: " . htmlspecialchars(implode(', ', $ran)) . "</p>";
        echo "<p><a href=''>Reload</a></p>";
    } catch (Throwable $e) {
        http_response_code(500);
        echo "<h3>Migration failed</h3><pre>" . htmlspecialchars($e->getMessage()) . "</pre>";
    }
});