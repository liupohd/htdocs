<?php
declare(strict_types=1);

/**
 * MistLand C48: game-character list/create/select gateway, separate auth/game DBs.
 * This endpoint authenticates a web session before touching game characters.
 * NOT an authority for joining the Unreal WorldServer.
 */
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, max-age=0');
header('X-Content-Type-Options: nosniff');

function characterReply(int $status, array $payload): void
{
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');
    characterReply(405, ['ok' => false, 'code' => 'method_not_allowed']);
}
$ip = (string)($_SERVER['REMOTE_ADDR'] ?? '');
$https = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
if (!$https && !in_array($ip, ['127.0.0.1', '::1'], true)) {
    characterReply(403, ['ok' => false, 'code' => 'https_required']);
}
if (stripos((string)($_SERVER['CONTENT_TYPE'] ?? ''), 'application/json') !== 0) {
    characterReply(415, ['ok' => false, 'code' => 'json_required']);
}
if ((int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 4096) {
    characterReply(413, ['ok' => false, 'code' => 'body_too_large']);
}
$raw = file_get_contents('php://input', false, null, 0, 4097);
if (!is_string($raw) || $raw === '' || strlen($raw) > 4096) {
    characterReply(400, ['ok' => false, 'code' => 'invalid_body']);
}
try {
    $body = json_decode($raw, true, 16, JSON_THROW_ON_ERROR);
} catch (JsonException $ex) {
    characterReply(400, ['ok' => false, 'code' => 'invalid_json']);
}
if (!is_array($body)) {
    characterReply(400, ['ok' => false, 'code' => 'invalid_json']);
}
$action = $_GET['action'] ?? '';
if (!is_string($action) || !in_array($action, ['list', 'create', 'select'], true)) {
    characterReply(404, ['ok' => false, 'code' => 'unknown_action']);
}
$token = $body['session_token'] ?? null;
if (!is_string($token) ||
    !preg_match('/^[0-9a-f]{64}$/D', $token)) {
    characterReply(401, ['ok' => false, 'code' => 'invalid_session']);
}

function dbSettings(string $file, string $prefix): array
{
    $loaded = [];
    if (is_file(__DIR__ . '/' . $file)) {
        $value = require __DIR__ . '/' . $file;
        if (is_array($value)) {
            $loaded = $value;
        }
    }
    $dsn = (string)($loaded['dsn'] ?? getenv($prefix . '_DSN') ?: '');
    $user = (string)($loaded['user'] ?? getenv($prefix . '_USER') ?: '');
    $pass = (string)($loaded['password'] ?? getenv($prefix . '_PASSWORD') ?: '');
    if ($dsn === '' || $user === '' || !str_starts_with($dsn, 'mysql:')) {
        $code = $file === 'characters.local.php'
            ? 'game_database_not_configured' : 'auth_database_not_configured';
        characterReply(503, ['ok' => false, 'code' => $code]);
    }
    return [$dsn, $user, $pass];
}

function openCharacterDatabase(array $connection, string $expected): PDO
{
    $db = new PDO($connection[0], $connection[1], $connection[2], [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
        PDO::ATTR_TIMEOUT => 5,
    ]);
    // Reject silently connected authentication DB as a game DB or vice versa.
    if ($db->query('SELECT DATABASE()')->fetchColumn() !== $expected) {
        characterReply(503, ['ok' => false, 'code' =>
            $expected === 'mistland'
                ? 'game_database_wrong_schema' : 'auth_database_wrong_schema']);
    }
    return $db;
}

function characterPayload(array $row): array
{
    return [
        'role_id' => (string)$row['role_id'],
        'slot' => (int)$row['slot_index'],
        'name' => (string)$row['name'],
        'class_id' => (int)$row['class_id'],
        'body_type' => (int)$row['body_type'],
        'level' => (int)$row['level'],
    ];
}

try {
    // Scope: identity DB only. Never accept account_id supplied by the client.
    $auth = openCharacterDatabase(
        dbSettings('accounts.local.php', 'MISTLAND_AUTH_DB'),
        'mistland_auth');
    $check = $auth->prepare(
        'SELECT a.id
         FROM mistland_auth_session s
         INNER JOIN mistland_account a ON a.id = s.account_id
         WHERE s.token_sha256 = ?
           AND s.expires_at > UTC_TIMESTAMP()
           AND a.is_active = 1
         LIMIT 1'
    );
    $check->execute([hash('sha256', $token)]);
    $accountId = $check->fetchColumn();
    if ($accountId === false) {
        characterReply(401, ['ok' => false, 'code' => 'invalid_session']);
    }

    // Scope: game DB only. Characters and their slots never live in auth DB.
    try {
        $game = openCharacterDatabase(
            dbSettings('characters.local.php', 'MISTLAND_GAME_DB'),
            'mistland');
    } catch (PDOException $ex) {
        // Never expose DSN or MySQL error messages to the public client.
        error_log('MistLand characters: game DB connection failed');
        characterReply(503, ['ok' => false, 'code' => 'game_database_connection_failed']);
    }

    // Both actions require the gameplay migration. Distinguish its absence
    // from missing credentials, rather than leaving all four free slots stuck
    // behind a generic error.
    try {
        $game->query('SELECT account_id, vip_slots_unlocked
                      FROM mistland_character_slots LIMIT 0');
        $game->query('SELECT role_id, account_id, slot_index, name, level
                      FROM mistland_character LIMIT 0');
    } catch (PDOException $ex) {
        if ((string)$ex->getCode() === '42S02' ||
            (int)($ex->errorInfo[1] ?? 0) === 1146) {
            characterReply(503, ['ok' => false, 'code' => 'character_migration_required']);
        }
        throw $ex;
    }

    if ($action === 'list') {
        $caps = $game->prepare(
            'SELECT vip_slots_unlocked
             FROM mistland_character_slots WHERE account_id = ?'
        );
        $caps->execute([$accountId]);
        $vip = $caps->fetchColumn();
        $unlockedVip = $vip === false ? 0 : min(3, max(0, (int)$vip));

        $stmt = $game->prepare(
            'SELECT role_id, slot_index, name, class_id, body_type, level
             FROM mistland_character WHERE account_id = ?
             ORDER BY slot_index ASC LIMIT 7'
        );
        $stmt->execute([$accountId]);
        $rows = [];
        while ($record = $stmt->fetch()) {
            $rows[] = characterPayload($record);
        }
        characterReply(200, [
            'ok' => true,
            'code' => 'characters',
            'free_slots' => 4,
            'vip_slots_unlocked' => $unlockedVip,
            'characters' => $rows,
        ]);
    }

    if ($action === 'select') {
        // Revalidate account ownership at the moment of selection. A role_id
        // sent by a client is NEVER sufficient to authorize inventory or world
        // admission; the native LoginServer must independently authorize both.
        $roleId = $body['role_id'] ?? null;
        if (!is_string($roleId) ||
            !preg_match('/^[1-9][0-9]{0,19}$/D', $roleId)) {
            characterReply(422, ['ok' => false, 'code' => 'invalid_character']);
        }
        $stmt = $game->prepare(
            'SELECT role_id, slot_index, name, class_id, body_type, level
             FROM mistland_character
             WHERE account_id = ? AND role_id = ?
             LIMIT 1'
        );
        $stmt->execute([$accountId, $roleId]);
        $character = $stmt->fetch();
        if ($character === false) {
            // Same response whether absent or owned by somebody else.
            characterReply(404, ['ok' => false, 'code' => 'character_not_found']);
        }
        characterReply(200, [
            'ok' => true,
            'code' => 'selected',
            'character' => characterPayload($character),
        ]);
    }

    $slot = $body['slot'] ?? null;
    $name = $body['name'] ?? null;
    $class = $body['class_id'] ?? null;
    $bodyType = $body['body_type'] ?? null;
    if (!is_int($slot) || $slot < 0 || $slot > 6 ||
        !is_string($name) || !preg_match('/^[A-Za-z][A-Za-z0-9_]{2,23}$/D', $name) ||
        !is_int($class) || $class < 0 || $class > 4 ||
        !is_int($bodyType) || $bodyType < 0 || $bodyType > 1) {
        characterReply(422, ['ok' => false, 'code' => 'invalid_character']);
    }

    $game->beginTransaction();
    // Serialize all concurrent creates for one account before checking slots.
    $lock = $game->prepare(
        'INSERT IGNORE INTO mistland_character_slots (account_id) VALUES (?)'
    );
    $lock->execute([$accountId]);
    $lock = $game->prepare(
        'SELECT vip_slots_unlocked FROM mistland_character_slots
         WHERE account_id = ? FOR UPDATE'
    );
    $lock->execute([$accountId]);
    $vipSlots = min(3, max(0, (int)$lock->fetchColumn()));
    if ($slot >= 4 && $slot >= 4 + $vipSlots) {
        $game->rollBack();
        characterReply(403, ['ok' => false, 'code' => 'slot_locked']);
    }

    // Name uniqueness and account+slot uniqueness are backed by SQL keys.
    $insert = $game->prepare(
        'INSERT INTO mistland_character
         (account_id, slot_index, name, class_id, body_type, level)
         VALUES (?, ?, ?, ?, ?, 1)'
    );
    try {
        $insert->execute([$accountId, $slot, $name, $class, $bodyType]);
    } catch (PDOException $ex) {
        $game->rollBack();
        if ((string)$ex->getCode() === '23000') {
            characterReply(409, ['ok' => false, 'code' => 'character_conflict']);
        }
        throw $ex;
    }
    $roleId = $game->lastInsertId();
    $game->commit();

    characterReply(201, [
        'ok' => true,
        'code' => 'created',
        'character' => [
            'role_id' => (string)$roleId,
            'slot' => $slot,
            'name' => $name,
            'class_id' => $class,
            'body_type' => $bodyType,
            'level' => 1,
        ],
    ]);
} catch (Throwable $ex) {
    // Do not echo SQL, connection secrets or bearer tokens to clients/logs.
    error_log('MistLand character API failure: ' . get_class($ex));
    characterReply(503, ['ok' => false, 'code' => 'character_service_unavailable']);
}
