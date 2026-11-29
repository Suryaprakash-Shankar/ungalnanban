<?php
declare(strict_types=1);

/**
 * Same-origin REST API gateway for the Admin Website (`admin/`).
 * Routes requests through `backend/app/bootstrap.php` so session cookies,
 * CSRF headers, role checks, and permission middleware are enforced seamlessly.
 */
require_once __DIR__ . '/includes/config.php';

/** @var \App\Services\Router $router */
$router = require dirname(__DIR__) . '/backend/app/bootstrap.php';

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$uri = $_GET['route'] ?? ($_SERVER['REQUEST_URI'] ?? '/api/admin/dashboard');

$router->dispatch($method, (string) $uri);
