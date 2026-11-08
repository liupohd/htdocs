<?php
declare(strict_types=1);

/**
 * MistLand update bootstrap (C02).
 * Returns data only. Never sends Lua/PHP code to be executed by the game.
 *
 * Publish releases.json with the matching signed/reviewed release pipeline.
 * For now the zero-content development manifest has no download artifacts.
 */
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, max-age=0');
header('X-Content-Type-Options: nosniff');

function mistlandReply(int $status, array $body): void
{
    http_response_code($status);
    echo json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    header('Allow: GET');
    mistlandReply(405, ['error' => 'method_not_allowed']);
}

$platform = $_GET['platform'] ?? '';
if (!is_string($platform) ||
    !in_array($platform, ['windows', 'android', 'ios'], true)) {
    mistlandReply(400, ['error' => 'invalid_platform']);
}

$path = __DIR__ . '/releases.json';
$raw = @file_get_contents($path);
if ($raw === false) {
    mistlandReply(503, ['error' => 'manifest_unavailable']);
}

$manifest = json_decode($raw, true);
if (!is_array($manifest) ||
    ($manifest['schema'] ?? null) !== 1 ||
    ($manifest['service'] ?? null) !== 'mistland-updates' ||
    !isset($manifest['channel']) ||
    !is_string($manifest['channel']) ||
    !isset($manifest['platforms'][$platform]) ||
    !is_array($manifest['platforms'][$platform])) {
    mistlandReply(503, ['error' => 'invalid_manifest']);
}

$release = $manifest['platforms'][$platform];
foreach (['latest_client_version', 'minimum_client_version', 'content_version'] as $field) {
    if (!isset($release[$field]) || !is_string($release[$field]) ||
        $release[$field] === '') {
        mistlandReply(503, ['error' => 'invalid_manifest']);
    }
}

if (!array_key_exists('files', $release) || !is_array($release['files'])) {
    mistlandReply(503, ['error' => 'invalid_manifest']);
}

mistlandReply(200, [
    'schema' => 1,
    'service' => 'mistland-updates',
    'channel' => $manifest['channel'],
    'platform' => $platform,
    'latest_client_version' => $release['latest_client_version'],
    'minimum_client_version' => $release['minimum_client_version'],
    'content_version' => $release['content_version'],
    'files' => $release['files'],
]);
