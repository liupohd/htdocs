<?php
declare(strict_types=1);

/**
 * MistLand account identity API (site C03). The game LoginServer must
 * validate a web session before granting any world/character admission.
 *
 * POST JSON: ?action=register or ?action=login
 * No credentials in URL, cookies, files, debug logs or GET requests.
 */
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, max-age=0');
header('Pragma: no-cache');
header('X-Content-Type-Options: nosniff');

function reply(int $code, array $payload): void
{
    http_response_code($code);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');
    reply(405, ['ok' => false, 'code' => 'method_not_allowed']);
}

$remoteIp = (string)($_SERVER['REMOTE_ADDR'] ?? '');
$https = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
if (!$https && !in_array($remoteIp, ['127.0.0.1', '::1'], true)) {
    reply(403, ['ok' => false, 'code' => 'https_required']);
}

$contentType = (string)($_SERVER['CONTENT_TYPE'] ?? '');
if (stripos($contentType, 'application/json') !== 0) {
    reply(415, ['ok' => false, 'code' => 'json_required']);
}

$length = (int)($_SERVER['CONTENT_LENGTH'] ?? 0);
if ($length > 4096) {
    reply(413, ['ok' => false, 'code' => 'body_too_large']);
}
$raw = file_get_contents('php://input', false, null, 0, 4097);
if (!is_string($raw) || $raw === '' || strlen($raw) > 4096) {
    reply(400, ['ok' => false, 'code' => 'invalid_body']);
}
try {
    $body = json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
} catch (JsonException $ignored) {
    reply(400, ['ok' => false, 'code' => 'invalid_json']);
}
if (!is_array($body)) {
    reply(400, ['ok' => false, 'code' => 'invalid_json']);
}

$action = $_GET['action'] ?? '';
if (!is_string($action) || !in_array($action, ['register', 'login', 'refresh', 'logout'], true)) {
    reply(404, ['ok' => false, 'code' => 'unknown_action']);
}

// No database credentials are stored in Git. The optional local PHP file
// contains only a return statement, and its name is Git-ignored.
$config = [];
$localConfig = __DIR__ . '/accounts.local.php';
if (is_file($localConfig)) {
    $loaded = require $localConfig;
    if (is_array($loaded)) {
        $config = $loaded;
    }
}
// Dedicated account credentials: NEVER fall back to gameplay DB variables.
$dsn = (string)($config['dsn'] ?? getenv('MISTLAND_AUTH_DB_DSN') ?: '');
$user = (string)($config['user'] ?? getenv('MISTLAND_AUTH_DB_USER') ?: '');
$pass = (string)($config['password'] ?? getenv('MISTLAND_AUTH_DB_PASSWORD') ?: '');
if ($dsn === '' || $user === '' || !str_starts_with($dsn, 'mysql:')) {
    reply(503, ['ok' => false, 'code' => 'database_not_configured']);
}

try {
    $db = new PDO($dsn, $user, $pass, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
        PDO::ATTR_TIMEOUT => 5,
    ]);

    // Fail closed if an old accounts.local.php or environment variable still
    // points at the gameplay database. This prevents new credentials from
    // silently being created in mistland instead of mistland_auth.
    $selectedDatabase = $db->query('SELECT DATABASE()')->fetchColumn();
    if ($selectedDatabase !== 'mistland_auth') {
        reply(503, ['ok' => false, 'code' => 'auth_database_misconfigured']);
    }

    // Refresh tokens have a separate incremental migration (003). Detect a
    // missing table before a login creates any short-lived web session, and
    // report a precise public error code rather than exposing SQL details.
    $needsRefreshSchema = $action === 'refresh' || $action === 'logout' ||
        ($action === 'login' && ($body['remember'] ?? false) === true);
    if ($needsRefreshSchema) {
        try {
            $db->query('SELECT 1 FROM mistland_auth_refresh LIMIT 0');
        } catch (PDOException $ex) {
            if ((string)$ex->getCode() === '42S02') {
                reply(503, ['ok' => false, 'code' => 'auth_migration_required']);
            }
            throw $ex;
        }
    }

    // Atomic database-backed per-IP limit, including requests for nonexistent
    // users. No dependence on client headers such as X-Forwarded-For.
    $limitKey = hash('sha256', $action . '|' . $remoteIp);
    $stmt = $db->prepare(
        'INSERT INTO mistland_auth_rate (key_sha256, attempts, started_at)
         VALUES (?, 1, UTC_TIMESTAMP())
         ON DUPLICATE KEY UPDATE
            attempts = IF(started_at < DATE_SUB(UTC_TIMESTAMP(), INTERVAL 15 MINUTE),
                1, LEAST(attempts + 1, 65535)),
            started_at = IF(started_at < DATE_SUB(UTC_TIMESTAMP(), INTERVAL 15 MINUTE),
                UTC_TIMESTAMP(), started_at)'
    );
    $stmt->execute([$limitKey]);
    $stmt = $db->prepare('SELECT attempts FROM mistland_auth_rate WHERE key_sha256 = ?');
    $stmt->execute([$limitKey]);
    if ((int)$stmt->fetchColumn() > 12) {
        header('Retry-After: 900');
        reply(429, ['ok' => false, 'code' => 'too_many_attempts']);
    }

    // Rotating 30-day credential. This is only a WEB identity session.
    // No game character / world admission is granted by this endpoint.
    if ($action === 'refresh' || $action === 'logout') {
        $credential = $body['refresh_token'] ?? null;
        if (!is_string($credential) ||
            !preg_match('/^[a-f0-9]{64}$/D', $credential)) {
            reply(401, ['ok' => false, 'code' => 'invalid_refresh']);
        }
        $credentialHash = hash('sha256', $credential);

        if ($action === 'logout') {
            $stmt = $db->prepare(
                'DELETE FROM mistland_auth_refresh WHERE token_sha256 = ?'
            );
            $stmt->execute([$credentialHash]);
            reply(200, ['ok' => true, 'code' => 'logged_out']);
        }

        $db->beginTransaction();
        $stmt = $db->prepare(
            'SELECT r.account_id, a.username, a.is_active
             FROM mistland_auth_refresh r
             INNER JOIN mistland_account a ON a.id = r.account_id
             WHERE r.token_sha256 = ?
               AND r.expires_at > UTC_TIMESTAMP()
             FOR UPDATE'
        );
        $stmt->execute([$credentialHash]);
        $existing = $stmt->fetch();
        if (!$existing || (int)$existing['is_active'] !== 1) {
            $db->rollBack();
            reply(401, ['ok' => false, 'code' => 'invalid_refresh']);
        }

        // Delete the old credential under row lock and issue a replacement
        // inside the same transaction. A stolen/replayed old token cannot
        // be renewed after the first successful rotation.
        $stmt = $db->prepare(
            'DELETE FROM mistland_auth_refresh WHERE token_sha256 = ?'
        );
        $stmt->execute([$credentialHash]);
        $nextRefreshToken = bin2hex(random_bytes(32));
        $stmt = $db->prepare(
            'INSERT INTO mistland_auth_refresh
              (token_sha256, account_id, expires_at)
             VALUES (?, ?, DATE_ADD(UTC_TIMESTAMP(), INTERVAL 30 DAY))'
        );
        $stmt->execute([hash('sha256', $nextRefreshToken), $existing['account_id']]);

        $sessionToken = bin2hex(random_bytes(32));
        $stmt = $db->prepare(
            'INSERT INTO mistland_auth_session
              (token_sha256, account_id, expires_at)
             VALUES (?, ?, DATE_ADD(UTC_TIMESTAMP(), INTERVAL 1 HOUR))'
        );
        $stmt->execute([hash('sha256', $sessionToken), $existing['account_id']]);

        $stmt = $db->prepare('DELETE FROM mistland_auth_rate WHERE key_sha256 = ?');
        $stmt->execute([$limitKey]);
        $db->commit();

        reply(200, [
            'ok' => true,
            'code' => 'authenticated',
            'username' => (string)$existing['username'],
            'session_token' => $sessionToken,
            'expires_in_seconds' => 3600,
            'refresh_token' => $nextRefreshToken,
            'refresh_expires_in_seconds' => 2592000,
            'scope' => 'web-account',
        ]);
    }

    if ($action === 'register') {
        $username = $body['username'] ?? null;
        $email = $body['email'] ?? null;
        $password = $body['password'] ?? null;
        if (!is_string($username) || !is_string($email) || !is_string($password)) {
            reply(422, ['ok' => false, 'code' => 'invalid_fields']);
        }
        $username = trim($username);
        $email = strtolower(trim($email));
        $passBytes = strlen($password);
        if (!preg_match('/^[A-Za-z0-9_]{3,24}$/D', $username) ||
            strlen($email) > 254 ||
            !filter_var($email, FILTER_VALIDATE_EMAIL) ||
            $passBytes < 8 || $passBytes > 72) {
            reply(422, ['ok' => false, 'code' => 'invalid_fields']);
        }

        $hash = password_hash($password, PASSWORD_DEFAULT);
        $stmt = $db->prepare(
            'INSERT INTO mistland_account (username, email, password_hash)
             VALUES (?, ?, ?)'
        );
        try {
            $stmt->execute([$username, $email, $hash]);
        } catch (PDOException $ex) {
            if ($ex->getCode() === '23000') {
                reply(409, ['ok' => false, 'code' => 'registration_unavailable']);
            }
            throw $ex;
        }
        reply(201, ['ok' => true, 'code' => 'registered']);
    }

    $identifier = $body['identifier'] ?? null;
    $password = $body['password'] ?? null;
    $remember = $body['remember'] ?? false;
    if (!is_bool($remember)) {
        reply(422, ['ok' => false, 'code' => 'invalid_fields']);
    }
    if (!is_string($identifier) || !is_string($password)) {
        reply(422, ['ok' => false, 'code' => 'invalid_fields']);
    }
    $identifier = trim($identifier);
    if ($identifier === '' || strlen($identifier) > 254 ||
        strlen($password) < 8 || strlen($password) > 72) {
        reply(422, ['ok' => false, 'code' => 'invalid_fields']);
    }

    $stmt = $db->prepare(
        'SELECT id, username, password_hash, is_active
         FROM mistland_account WHERE username = ? OR email = ? LIMIT 1'
    );
    $stmt->execute([$identifier, strtolower($identifier)]);
    $account = $stmt->fetch();
    // Avoid a fast path for unknown usernames on public authentication.
    $checkHash = $account ? (string)$account['password_hash']
        : password_hash('mistland-no-such-account', PASSWORD_DEFAULT);
    $valid = password_verify($password, $checkHash);
    if (!$account || !$valid || (int)$account['is_active'] !== 1) {
        reply(401, ['ok' => false, 'code' => 'invalid_credentials']);
    }

    if (password_needs_rehash((string)$account['password_hash'], PASSWORD_DEFAULT)) {
        $newHash = password_hash($password, PASSWORD_DEFAULT);
        $rehash = $db->prepare('UPDATE mistland_account SET password_hash = ? WHERE id = ?');
        $rehash->execute([$newHash, $account['id']]);
    }

    // The raw token is sent to the client once and never stored in plaintext.
    // It authorizes a web-account session, NOT admission to an Unreal world.
    $token = bin2hex(random_bytes(32));
    $tokenHash = hash('sha256', $token);
    $stmt = $db->prepare(
        'INSERT INTO mistland_auth_session
            (token_sha256, account_id, expires_at)
         VALUES (?, ?, DATE_ADD(UTC_TIMESTAMP(), INTERVAL 1 HOUR))'
    );
    $stmt->execute([$tokenHash, $account['id']]);
    $stmt = $db->prepare('UPDATE mistland_account SET last_login_at = UTC_TIMESTAMP() WHERE id = ?');
    $stmt->execute([$account['id']]);
    $reply = [
        'ok' => true,
        'code' => 'authenticated',
        'username' => (string)$account['username'],
        'session_token' => $token,
        'expires_in_seconds' => 3600,
        'scope' => 'web-account',
    ];

    // Only explicitly remembered accounts receive a long-lived refresh
    // token. Passwords are never stored by the game client.
    if ($remember) {
        $refresh = bin2hex(random_bytes(32));
        $stmt = $db->prepare(
            'INSERT INTO mistland_auth_refresh
                (token_sha256, account_id, expires_at)
             VALUES (?, ?, DATE_ADD(UTC_TIMESTAMP(), INTERVAL 30 DAY))'
        );
        $stmt->execute([hash('sha256', $refresh), $account['id']]);
        $reply['refresh_token'] = $refresh;
        $reply['refresh_expires_in_seconds'] = 2592000;
    }

    $stmt = $db->prepare('DELETE FROM mistland_auth_rate WHERE key_sha256 = ?');
    $stmt->execute([$limitKey]);

    reply(200, $reply);
} catch (Throwable $ex) {
    // Never print SQL DSNs, stack traces, hashes or request bodies to clients.
    error_log('MistLand accounts: database or application error (' . get_class($ex) . ')');
    reply(503, ['ok' => false, 'code' => 'service_unavailable']);
}
