<?php

declare(strict_types=1);

$path = parse_url((string)($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
$file = is_string($path) ? __DIR__ . $path : '';
$liveMetadata = is_string($path) && preg_match('~/(?:sitemap\.xml|robots\.txt|llms\.txt)\z~', $path) === 1;
if (!$liveMetadata && $file !== '' && $path !== '/' && is_file($file)) {
    return false;
}
require __DIR__ . '/index.php';
