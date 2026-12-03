<?php

/**
 * Regression tests for the stored GitHub tokens (Phase 4).
 *
 * users.github_oauth_token and users.github_refresh_token held
 * base64url(AES-256-CBC(token)) under md5(TINY_CRYPTO_SECRET), with the IV
 * derived from that same key: unauthenticated, and deterministic, so equal
 * tokens produced equal ciphertexts. They are now sealed with AES-256-GCM under
 * an HKDF subkey, with the column's context label as associated data.
 *
 * These tests mirror User::createOrUpdateUser() and
 * User::getGitHubAccessTokenByUserId(), plus the backfill in
 * migrations/2026-12-03-seal-github-tokens.php, against an in-memory SQLite
 * database and the real Cypher helper -- no framework bootstrap, no database
 * server.
 *
 * Run:  php tests/github_token_test.php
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

foreach (['seal', 'open', 'isSealed'] as $needed) {
    if (!method_exists($cypher, $needed)) {
        fwrite(STDERR, "\nThis test needs Cypher::$needed(), added in ranaroussi/tiny#11.\n");
        fwrite(STDERR, "Bump the tiny submodule once that has merged, then re-run.\n\n");
        exit(1);
    }
}

const OAUTH_CONTEXT = 'github_oauth_token';
const REFRESH_CONTEXT = 'github_refresh_token';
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
        github_id INTEGER,
        github_oauth_token TEXT,
        github_refresh_token TEXT
    );
');

// Shapes of real GitHub credentials, without being real ones.
$oauthToken = 'gho_' . str_repeat('A1b2', 9);
$refreshToken = 'ghr_' . str_repeat('C3d4', 18);

// --- helpers mirroring the patched model exactly ---

function storeUser(PDO $db, Cypher $cypher, int $githubId, string $oauth, string $refresh = ''): int
{
    $columns = ['github_id', 'github_oauth_token'];
    $values = [$githubId, $cypher->seal($oauth, SECRET, OAUTH_CONTEXT)];

    if ($refresh !== '') {
        $columns[] = 'github_refresh_token';
        $values[] = $cypher->seal($refresh, SECRET, REFRESH_CONTEXT);
    }

    $stmt = $db->prepare(
        'INSERT INTO users (' . implode(', ', $columns) . ') VALUES ('
        . implode(', ', array_fill(0, count($columns), '?')) . ')'
    );
    $stmt->execute($values);
    return (int) $db->lastInsertId();
}

function readAccessToken(PDO $db, Cypher $cypher, int $userId): ?string
{
    $stmt = $db->prepare('SELECT github_oauth_token FROM users WHERE id = ?');
    $stmt->execute([$userId]);
    $result = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$result || ($result['github_oauth_token'] ?? '') === '') {
        return null;
    }

    $token = $cypher->open($result['github_oauth_token'], SECRET, OAUTH_CONTEXT);

    return $token === false ? null : $token;
}

function storedValue(PDO $db, int $userId, string $column): ?string
{
    $stmt = $db->prepare("SELECT $column FROM users WHERE id = ?");
    $stmt->execute([$userId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row ? $row[$column] : null;
}

// --- round trip ---

echo "\nround trip\n";

$id = storeUser($db, $cypher, 1001, $oauthToken, $refreshToken);

check('the access token reads back intact', readAccessToken($db, $cypher, $id) === $oauthToken);
check('the stored value is sealed', $cypher->isSealed((string) storedValue($db, $id, 'github_oauth_token')));
check('the stored value carries the v2 prefix', str_starts_with((string) storedValue($db, $id, 'github_oauth_token'), 'v2:'));
check('the refresh token is sealed too', $cypher->isSealed((string) storedValue($db, $id, 'github_refresh_token')));
check('the plaintext is not in the stored value', !str_contains((string) storedValue($db, $id, 'github_oauth_token'), substr($oauthToken, 4)));
check('the refresh token opens with its own context', $cypher->open((string) storedValue($db, $id, 'github_refresh_token'), SECRET, REFRESH_CONTEXT) === $refreshToken);

// --- non-determinism, the whole point ---

echo "\nnon-determinism\n";

$id2 = storeUser($db, $cypher, 1002, $oauthToken);
check('the same token seals to two different values', storedValue($db, $id, 'github_oauth_token') !== storedValue($db, $id2, 'github_oauth_token'));
check('both still open to the same token', readAccessToken($db, $cypher, $id2) === $oauthToken);
check('the legacy cipher was deterministic, for contrast', $cypher->encrypt($oauthToken, SECRET) === $cypher->encrypt($oauthToken, SECRET));

// --- legacy rows read transparently ---

echo "\nlegacy rows\n";

$stmt = $db->prepare('INSERT INTO users (github_id, github_oauth_token, github_refresh_token) VALUES (?, ?, ?)');
$stmt->execute([1003, $cypher->encrypt($oauthToken, SECRET), $cypher->encrypt($refreshToken, SECRET)]);
$legacyId = (int) $db->lastInsertId();

check('a legacy row is not sealed', !$cypher->isSealed((string) storedValue($db, $legacyId, 'github_oauth_token')));
check('a legacy row still reads back intact', readAccessToken($db, $cypher, $legacyId) === $oauthToken);

// --- rejection ---

echo "\nrejection\n";

$db->prepare('INSERT INTO users (github_id, github_oauth_token) VALUES (?, ?)')->execute([1004, null]);
$nullId = (int) $db->lastInsertId();
check('a NULL column reads as null', readAccessToken($db, $cypher, $nullId) === null);

$db->prepare('INSERT INTO users (github_id, github_oauth_token) VALUES (?, ?)')->execute([1005, '']);
$emptyId = (int) $db->lastInsertId();
check('an empty column reads as null', readAccessToken($db, $cypher, $emptyId) === null);

check('a missing user reads as null', readAccessToken($db, $cypher, 999999) === null);

$sealed = (string) storedValue($db, $id, 'github_oauth_token');
$tampered = substr($sealed, 0, -2) . (str_ends_with($sealed, 'AA') ? 'BB' : 'AA');
$db->prepare('UPDATE users SET github_oauth_token = ? WHERE id = ?')->execute([$tampered, $emptyId]);
check('a tampered value reads as null, not garbage', readAccessToken($db, $cypher, $emptyId) === null);

$db->prepare('UPDATE users SET github_oauth_token = ? WHERE id = ?')->execute(['v2:not-base64-at-all!!', $emptyId]);
check('a malformed sealed value reads as null', readAccessToken($db, $cypher, $emptyId) === null);

// The old reader returned decrypt()'s false straight out of a ?string method.
check('an unreadable value gives null, never false', readAccessToken($db, $cypher, $emptyId) !== false);

// --- context separation: the columns cannot be swapped ---

echo "\ncontext separation\n";

$oauthSealed = (string) storedValue($db, $id, 'github_oauth_token');
$refreshSealed = (string) storedValue($db, $id, 'github_refresh_token');

check('an oauth value will not open as a refresh value', $cypher->open($oauthSealed, SECRET, REFRESH_CONTEXT) === false);
check('a refresh value will not open as an oauth value', $cypher->open($refreshSealed, SECRET, OAUTH_CONTEXT) === false);

$db->prepare('UPDATE users SET github_oauth_token = ? WHERE id = ?')->execute([$refreshSealed, $emptyId]);
check('moving a refresh value into the oauth column reads as null', readAccessToken($db, $cypher, $emptyId) === null);

check('a different secret will not open it', $cypher->open($oauthSealed, SECRET . 'x', OAUTH_CONTEXT) === false);

// --- the empty string is a plaintext, not a failure ---

echo "\nempty plaintext\n";

$sealedEmpty = $cypher->seal('', SECRET, OAUTH_CONTEXT);
check('the empty string seals', $cypher->isSealed($sealedEmpty));
check('and opens back as the empty string, not false', $cypher->open($sealedEmpty, SECRET, OAUTH_CONTEXT) === '');

// --- backfill, mirroring the migration script ---

echo "\nbackfill\n";

function backfill(PDO $db, Cypher $cypher, bool $apply): array
{
    $columns = ['github_oauth_token' => OAUTH_CONTEXT, 'github_refresh_token' => REFRESH_CONTEXT];
    $where = [];
    foreach (array_keys($columns) as $column) {
        $where[] = "($column IS NOT NULL AND $column <> '' AND $column NOT LIKE 'v2:%')";
    }

    $rows = $db->query(
        'SELECT id, ' . implode(', ', array_keys($columns))
        . ' FROM users WHERE ' . implode(' OR ', $where) . ' ORDER BY id'
    )->fetchAll(PDO::FETCH_ASSOC);

    $sealedCount = 0;
    $unreadable = 0;
    $written = 0;

    foreach ($rows as $row) {
        $changes = [];
        foreach ($columns as $column => $context) {
            $stored = (string) ($row[$column] ?? '');
            if ($stored === '' || $cypher->isSealed($stored)) {
                continue;
            }
            $plain = $cypher->decrypt($stored, SECRET);
            if ($plain === false || $plain === '') {
                $unreadable++;
                continue;
            }
            $new = $cypher->seal($plain, SECRET, $context);
            if ($cypher->open($new, SECRET, $context) !== $plain) {
                throw new RuntimeException('sealed value did not open back identically');
            }
            $changes[$column] = ['old' => $stored, 'new' => $new];
            $sealedCount++;
        }

        if (!$changes || !$apply) {
            continue;
        }

        $set = [];
        $params = [];
        foreach ($changes as $column => $pair) {
            $set[] = "$column = ?";
            $params[] = $pair['new'];
        }
        $guard = [];
        foreach ($changes as $column => $pair) {
            $guard[] = "$column = ?";
            $params[] = $pair['old'];
        }
        $params[] = $row['id'];

        $stmt = $db->prepare(
            'UPDATE users SET ' . implode(', ', $set)
            . ' WHERE ' . implode(' AND ', $guard) . ' AND id = ?'
        );
        $stmt->execute($params);
        $written += $stmt->rowCount();
    }

    return ['rows' => count($rows), 'sealed' => $sealedCount, 'unreadable' => $unreadable, 'written' => $written];
}

// One legacy row ($legacyId, two columns) plus one unreadable value planted below.
$db->prepare('INSERT INTO users (github_id, github_oauth_token) VALUES (?, ?)')->execute([1006, 'not-a-cypher-value']);
$brokenId = (int) $db->lastInsertId();

$dry = backfill($db, $cypher, false);
check('the dry run finds the legacy rows', $dry['rows'] === 2);
check('the dry run writes nothing', $dry['written'] === 0);
check('the dry run leaves the legacy row legacy', !$cypher->isSealed((string) storedValue($db, $legacyId, 'github_oauth_token')));

$run = backfill($db, $cypher, true);
check('the backfill seals both columns of the legacy row', $run['sealed'] === 2);
check('it wrote one row', $run['written'] === 1);
check('it counted the undecryptable value', $run['unreadable'] === 1);
check('the converted oauth token is sealed', $cypher->isSealed((string) storedValue($db, $legacyId, 'github_oauth_token')));
check('the converted refresh token is sealed', $cypher->isSealed((string) storedValue($db, $legacyId, 'github_refresh_token')));
check('the converted token still reads back intact', readAccessToken($db, $cypher, $legacyId) === $oauthToken);
check('the undecryptable value was left untouched', storedValue($db, $brokenId, 'github_oauth_token') === 'not-a-cypher-value');

$again = backfill($db, $cypher, true);
check('a second pass has nothing left to seal', $again['sealed'] === 0);
check('a second pass writes nothing', $again['written'] === 0);
check('a second pass still reports the undecryptable value', $again['unreadable'] === 1);

echo "\n$pass passed, $fail failed\n\n";
exit($fail === 0 ? 0 : 1);
