<?php

/**
 * Regression tests for CLI token lookup (Phases 3 and 5).
 *
 * cli_tokens.token_hash held Cypher(token). Cypher derives its IV from the key,
 * so that ciphertext is deterministic -- which is the only reason the old
 * "WHERE token_hash = ?" lookup worked. It also made the column reversible:
 * database plus TINY_CRYPTO_SECRET recovered every live token, and these tokens
 * never expire.
 *
 * Phase 3 moved lookups to token_hmac = Cypher::index(token), an HMAC-SHA256
 * under an HKDF subkey, and kept token_hash so that tokens issued before the
 * column existed could be matched by their ciphertext and upgraded in place.
 *
 * Phase 5 removed that fallback and dropped the column. Every token now carries
 * an HMAC, so there is nothing to fall back to, and the row holds no reversible
 * copy of the token at all. These tests pin that: the HMAC is the only stored
 * representation, and a token the HMAC does not match cannot authenticate by
 * any other route.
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

// Post-Phase-5 schema: no token_hash, and token_hmac is NOT NULL because with
// the ciphertext gone it is the only identifier a token has. Mirrors
// migrations/2026-12-04-drop-cli-token-hash.sqlite.sql.
$db->exec('
    CREATE TABLE users (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        github_username TEXT
    );
    CREATE TABLE cli_tokens (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        user_id INTEGER NOT NULL,
        token_hmac TEXT NOT NULL,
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
        INSERT INTO cli_tokens (user_id, token_hmac, name, expires_at, created_at, last_used_at)
        VALUES (?, ?, ?, ?, ?, NULL)
    ');
    $stmt->execute([
        $userId,
        $cypher->index($token, SECRET, CLI_TOKEN_CONTEXT),
        $name,
        '2099-12-31 23:59:59',
        date('Y-m-d H:i:s'),
    ]);
    return $token;
}

// One statement, one column, no interpolation -- the column is no longer a
// parameter, which is what removing the fallback bought.
function findByCliToken(PDO $db, string $hmac, string $now): ?array
{
    $stmt = $db->prepare('
        SELECT u.*, c.id as token_id, c.name as token_name
        FROM users u
        LEFT JOIN cli_tokens c ON u.id = c.user_id
        WHERE c.token_hmac = ? AND c.expires_at > ?
    ');
    $stmt->execute([$hmac, $now]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row ?: null;
}

function getUserByCliToken(PDO $db, Cypher $cypher, string $token): ?array
{
    $now = date('Y-m-d H:i:s');
    $hmac = $cypher->index($token, SECRET, CLI_TOKEN_CONTEXT);

    $user = findByCliToken($db, $hmac, $now);
    if (!$user) {
        return null;
    }

    $stmt = $db->prepare('UPDATE cli_tokens SET last_used_at = ? WHERE id = ?');
    $stmt->execute([$now, $user['token_id']]);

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
$user = getUserByCliToken($db, $cypher, $token);

check('a fresh token authenticates', $user !== null);
check('it resolves to the right user', ($user['id'] ?? null) === 1);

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
    INSERT INTO cli_tokens (user_id, token_hmac, name, expires_at, created_at, last_used_at)
    VALUES (2, ?, ?, ?, ?, NULL)
');
$stmt->execute([
    $cypher->index($expiredToken, SECRET, CLI_TOKEN_CONTEXT),
    'Expired',
    '2020-01-01 00:00:00',
    '2019-12-01 00:00:00',
]);
check('an expired token is rejected', getUserByCliToken($db, $cypher, $expiredToken) === null);

// --- no reversible copy, and no fallback ---

echo "\nno fallback\n";

// The column the old lookup read is gone from the schema, not merely unused.
$columns = [];
$probe = $db->query('SELECT * FROM cli_tokens LIMIT 0');
for ($i = 0; $i < $probe->columnCount(); $i++) {
    $columns[] = $probe->getColumnMeta($i)['name'];
}
check('the table has no token_hash column', !in_array('token_hash', $columns, true));
check('the only token-derived column is token_hmac', in_array('token_hmac', $columns, true));

// A token whose HMAC does not match has no second route in. Under Phase 3 this
// row would have been found by its legacy ciphertext and upgraded; now it is
// simply unknown.
$orphanToken = newToken();
$stmt = $db->prepare('
    INSERT INTO cli_tokens (user_id, token_hmac, name, expires_at, created_at, last_used_at)
    VALUES (2, ?, ?, ?, ?, NULL)
');
$stmt->execute([
    // An HMAC under a different secret: the row is well-formed, but it does not
    // correspond to $orphanToken under the secret the lookup uses.
    $cypher->index($orphanToken, SECRET . '-rotated', CLI_TOKEN_CONTEXT),
    'Stale HMAC',
    $NEVER,
    '2026-01-01 00:00:00',
]);
$orphanId = (int) $db->lastInsertId();

check('a token whose HMAC was derived under another secret is rejected', getUserByCliToken($db, $cypher, $orphanToken) === null);
check('and the row is not repaired behind the scenes', row($db, $orphanId)['token_hmac'] === $cypher->index($orphanToken, SECRET . '-rotated', CLI_TOKEN_CONTEXT));
check('nothing in that row decrypts to the token', $cypher->decrypt((string) row($db, $orphanId)['token_hmac'], SECRET) !== $orphanToken);

// The legacy ciphertext is no longer a credential: even holding it, and the
// secret, there is no column to match it against.
$legacyCiphertext = $cypher->encrypt($token, SECRET);
$stmt = $db->prepare('SELECT COUNT(*) FROM cli_tokens WHERE token_hmac = ?');
$stmt->execute([$legacyCiphertext]);
check('a legacy ciphertext matches no row', (int) $stmt->fetchColumn() === 0);

// --- key separation ---

echo "\nkey separation\n";

check('the HMAC is deterministic', $cypher->index($token, SECRET, CLI_TOKEN_CONTEXT) === $cypher->index($token, SECRET, CLI_TOKEN_CONTEXT));
check('different tokens give different HMACs', $cypher->index($token, SECRET, CLI_TOKEN_CONTEXT) !== $cypher->index($orphanToken, SECRET, CLI_TOKEN_CONTEXT));
check('a different secret gives a different HMAC', $cypher->index($token, SECRET . 'x', CLI_TOKEN_CONTEXT) !== $cypher->index($token, SECRET, CLI_TOKEN_CONTEXT));
check('a different context gives a different HMAC', $cypher->index($token, SECRET, 'github_oauth_token') !== $cypher->index($token, SECRET, CLI_TOKEN_CONTEXT));

echo "\n$pass passed, $fail failed\n\n";
exit($fail > 0 ? 1 : 0);
