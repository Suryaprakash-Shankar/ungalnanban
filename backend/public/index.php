<?php
declare(strict_types=1);

/** @var \App\Services\Router $router */
$router = require dirname(__DIR__) . '/app/bootstrap.php';

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$uri = $_SERVER['REQUEST_URI'] ?? '/api/health';

$router->dispatch($method, $uri);
