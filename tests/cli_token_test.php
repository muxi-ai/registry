<?php

/**
 * Regression tests for CLI token lookup (Phase 3).
 *
 * cli_tokens.token_hash held Cypher(token). Cypher derives its IV from the key,
 * so that ciphertext is deterministic -- which is the only reason the old
 * "WHERE token_hash = ?" lookup worked. It also made the column reversible:
 * database plus TINY_CRYPTO_SECRET recovered every live token, and these tokens
 * never expire.
 *
 * Lookups now match on token_hmac = Cypher::index(token), an HMAC-SHA256 under
 * an HKDF subkey. Tokens issued before the column existed are still matched by
 * their legacy ciphertext and upgraded in place on first use.
 *
 * These tests mirror User::createCliToken() and User::getUserByCliToken()
 * against an in-memory SQLite database and the real Cypher helper, so they need
 * no framework bootstrap and no database server.
 *
 * Run:  php tests/cli_token_test.php
 */

declare(strict_types=1);

// The helper registers itself with the framework on load; stub that out.
if (!class_exists('tiny')) {
    class tiny
    {
        public static function registerHelper(string $name, callable $factory): void
        {
        }
    }
}
require_once dirname(__DIR__) . '/tiny/helpers/cypher.php';

$cypher = new Cypher();

if (!method_exists($cypher, 'index')) {
    fwrite(STDERR, "\nThis test needs Cypher::index(), added in ranaroussi/tiny#11.\n");
    fwrite(STDERR, "Bump the tiny submodule once that has merged, then re-run.\n\n");
    exit(1);
}

const CLI_TOKEN_CONTEXT = 'cli_token';
const SECRET = 'test-secret-not-a-real-one';

$pass = 0;
$fail = 0;
function check(string $name, bool $ok): void
{
    global $pass, $fail;
    if ($ok) {
        $pass++;
        echo "  PASS  $name\n";
    } else {
        $fail++;
        echo "  FAIL  $name\n";
    }
}

$db = new PDO('sqlite::memory:');
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$db->exec('
    CREATE TABLE users (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        github_username TEXT
    );
    CREATE TABLE cli_tokens (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        user_id INTEGER NOT NULL,
        token_hash TEXT,
        token_hmac TEXT,
        name TEXT,
        expires_at TEXT,
        created_at TEXT,
        last_used_at TEXT
    );
    CREATE UNIQUE INDEX cli_tokens_token_hmac ON cli_tokens (token_hmac);
');
$db->exec("INSERT INTO users (id, github_username) VALUES (1, 'octocat')");
$db->exec("INSERT INTO users (id, github_username) VALUES (2, 'hubot')");

$NEVER = '2099-12-31 23:59:59';

// --- helpers mirroring the patched model exactly ---

function newToken(): string
{
    return 'mxr_' . bin2hex(random_bytes(30));
}

function createCliToken(PDO $db, Cypher $cypher, int $userId, string $name = 'CLI Token'): string
{
    $token = newToken();
    $stmt = $db->prepare('
        INSERT INTO cli_tokens (user_id, token_hash, token_hmac, name, expires_at, created_at, last_used_at)
        VALUES (?, ?, ?, ?, ?, ?, NULL)
    ');
    $stmt->execute([
        $userId,
        $cypher->encrypt($token, SECRET),
        $cypher->index($token, SECRET, CLI_TOKEN_CONTEXT),
        $name,
        '2099-12-31 23:59:59',
        date('Y-m-d H:i:s'),
    ]);
    return $token;
}

function findByColumn(PDO $db, string $column, string $value, string $now): ?array
{
    if ($column !== 'token_hmac' && $column !== 'token_hash') {
        throw new InvalidArgumentException('Unsupported CLI token column: ' . $column);
    }
    $stmt = $db->prepare('
        SELECT u.*, c.id as token_id, c.name as token_name
        FROM users u
        LEFT JOIN cli_tokens c ON u.id = c.user_id
        WHERE c.' . $column . ' = ? AND c.expires_at > ?
    ');
    $stmt->execute([$value, $now]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row ?: null;
}

/** @param array<string,bool> $probe Receives which path matched, for assertions. */
function getUserByCliToken(PDO $db, Cypher $cypher, string $token, ?array &$probe = null): ?array
{
    $now = date('Y-m-d H:i:s');
    $hmac = $cypher->index($token, SECRET, CLI_TOKEN_CONTEXT);

    $needsUpgrade = false;
    $user = findByColumn($db, 'token_hmac', $hmac, $now);

    if (!$user) {
        $legacy = $cypher->encrypt($token, SECRET);
        $user = findByColumn($db, 'token_hash', $legacy, $now);
        $needsUpgrade = (bool) $user;
    }

    $probe = ['matched_legacy' => $needsUpgrade, 'matched' => (bool) $user];

    if (!$user) {
        return null;
    }

    if ($needsUpgrade) {
        $stmt = $db->prepare('UPDATE cli_tokens SET last_used_at = ?, token_hmac = ? WHERE id = ?');
        $stmt->execute([$now, $hmac, $user['token_id']]);
    } else {
        $stmt = $db->prepare('UPDATE cli_tokens SET last_used_at = ? WHERE id = ?');
        $stmt->execute([$now, $user['token_id']]);
    }

    return $user;
}

function row(PDO $db, int $tokenId): array
{
    $stmt = $db->prepare('SELECT * FROM cli_tokens WHERE id = ?');
    $stmt->execute([$tokenId]);
    return $stmt->fetch(PDO::FETCH_ASSOC);
}

// --- newly issued tokens ---

echo "\nnew tokens\n";

$token = createCliToken($db, $cypher, 1);
$user = getUserByCliToken($db, $cypher, $token, $probe);

check('a fresh token authenticates', $user !== null);
check('it resolves to the right user', ($user['id'] ?? null) === 1);
check('it matched on the HMAC, not the legacy ciphertext', $probe['matched_legacy'] === false);

$stored = row($db, (int) $user['token_id']);
check('token_hmac is 64 lowercase hex chars', (bool) preg_match('/^[0-9a-f]{64}$/', (string) $stored['token_hmac']));
check('token_hmac equals index(token)', $stored['token_hmac'] === $cypher->index($token, SECRET, CLI_TOKEN_CONTEXT));
check('last_used_at was stamped', $stored['last_used_at'] !== null);

check('the token itself is nowhere in the HMAC', !str_contains((string) $stored['token_hmac'], substr($token, 4)));
check('the HMAC is not decryptable back to the token', $cypher->decrypt((string) $stored['token_hmac'], SECRET) !== $token);

// --- rejection ---

echo "\nrejection\n";

check('an unknown token is rejected', getUserByCliToken($db, $cypher, newToken()) === null);
check('a truncated token is rejected', getUserByCliToken($db, $cypher, substr($token, 0, -1)) === null);
check('the empty string is rejected', getUserByCliToken($db, $cypher, '') === null);

$expiredToken = newToken();
$stmt = $db->prepare('
    INSERT INTO cli_tokens (user_id, token_hash, token_hmac, name, expires_at, created_at, last_used_at)
    VALUES (2, ?, ?, ?, ?, ?, NULL)
');
$stmt->execute([
    $cypher->encrypt($expiredToken, SECRET),
    $cypher->index($expiredToken, SECRET, CLI_TOKEN_CONTEXT),
    'Expired',
    '2020-01-01 00:00:00',
    '2019-12-01 00:00:00',
]);
check('an expired token is rejected', getUserByCliToken($db, $cypher, $expiredToken) === null);

// --- legacy rows: dual-read and lazy upgrade ---

echo "\nlegacy rows\n";

$legacyToken = newToken();
$stmt = $db->prepare('
    INSERT INTO cli_tokens (user_id, token_hash, token_hmac, name, expires_at, created_at, last_used_at)
    VALUES (2, ?, NULL, ?, ?, ?, NULL)
');
$stmt->execute([$cypher->encrypt($legacyToken, SECRET), 'Legacy CLI Token', $NEVER, '2026-01-01 00:00:00']);
$legacyId = (int) $db->lastInsertId();

check('a legacy row starts with no HMAC', row($db, $legacyId)['token_hmac'] === null);

$user = getUserByCliToken($db, $cypher, $legacyToken, $probe);
check('a legacy token still authenticates', $user !== null);
check('it resolves to the right user', ($user['id'] ?? null) === 2);
check('it matched on the legacy ciphertext', $probe['matched_legacy'] === true);

$upgraded = row($db, $legacyId);
check('its HMAC was written on first use', $upgraded['token_hmac'] === $cypher->index($legacyToken, SECRET, CLI_TOKEN_CONTEXT));
check('its legacy ciphertext was left intact', $upgraded['token_hash'] === $cypher->encrypt($legacyToken, SECRET));

$user = getUserByCliToken($db, $cypher, $legacyToken, $probe);
check('the second use matches on the HMAC', $probe['matched_legacy'] === false);

// Phase 4 drops token_hash; prove the upgraded row no longer needs it.
$db->prepare('UPDATE cli_tokens SET token_hash = NULL WHERE id = ?')->execute([$legacyId]);
$user = getUserByCliToken($db, $cypher, $legacyToken, $probe);
check('an upgraded token works with token_hash cleared', $user !== null && $probe['matched_legacy'] === false);
check('once cleared, nothing in the row decrypts to the token', $cypher->decrypt((string) row($db, $legacyId)['token_hmac'], SECRET) !== $legacyToken);

// --- key separation ---

echo "\nkey separation\n";

check('the HMAC is deterministic', $cypher->index($token, SECRET, CLI_TOKEN_CONTEXT) === $cypher->index($token, SECRET, CLI_TOKEN_CONTEXT));
check('different tokens give different HMACs', $cypher->index($token, SECRET, CLI_TOKEN_CONTEXT) !== $cypher->index($legacyToken, SECRET, CLI_TOKEN_CONTEXT));
check('a different secret gives a different HMAC', $cypher->index($token, SECRET . 'x', CLI_TOKEN_CONTEXT) !== $cypher->index($token, SECRET, CLI_TOKEN_CONTEXT));
check('a different context gives a different HMAC', $cypher->index($token, SECRET, 'github_oauth_token') !== $cypher->index($token, SECRET, CLI_TOKEN_CONTEXT));

$thrown = false;
try {
    findByColumn($db, 'name', 'CLI Token', date('Y-m-d H:i:s'));
} catch (InvalidArgumentException $e) {
    $thrown = true;
}
check('the lookup column is restricted to the two it owns', $thrown);

echo "\n$pass passed, $fail failed\n\n";
exit($fail === 0 ? 0 : 1);
