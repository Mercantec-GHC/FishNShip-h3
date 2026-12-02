<?php
use App\Services\MigrationService;

/** @var MigrationService $migration */

$api->addEndpoint('GET', '/', function () use ($migration) {
    header("Content-Type: text/html; charset=UTF-8");

    require __DIR__ . '/../admin/migrations.php';
});

$api->addEndpoint('POST', '/', function () use ($migration) {
    header("Content-Type: text/html; charset=UTF-8");

    require __DIR__ . '/../admin/migrationsResponse.php';
});