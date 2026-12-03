<?php

/**
 * Regression tests for session integrity (Phase 1).
 *
 * Web sessions used to live entirely in the cookie: `setSession()` set
 * cookie('user')['hash'] to Cypher::encrypt($userId) and recorded nothing, and
 * this repo had no sessions table at all. Because Cypher derives its IV from
 * the key, that value is a constant -- the same string on every login -- so the
 * cookie could not be rotated, there was nothing to revoke, and expiry was
 * enforced only by the browser. A leaked cookie was a permanent credential.
 *
 * These tests pin the fixed behaviour. They mirror User::setSession(),
 * getSession() and destroySession() against an in-memory SQLite database, so
 * they need no framework bootstrap and no database server.
 *
 * Note: this suite does NOT depend on ranaroussi/tiny#11 -- Phase 1 adds no new
 * crypto. It only loads the Cypher helper to prove that an old-style cookie
 * value stops authenticating, and skips that one check if the submodule is
 * absent.
 *
 * Run:  php tests/session_test.php
 */

declare(strict_types=1);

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
    CREATE TABLE sessions (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        user_id INTEGER NOT NULL,
        session_hash TEXT NOT NULL,
        created_at TEXT NOT NULL,
        expires_at TEXT NOT NULL
    );
    CREATE UNIQUE INDEX sessions_session_hash ON sessions (session_hash);
    CREATE INDEX sessions_user_id ON sessions (user_id);
    CREATE INDEX sessions_expires_at ON sessions (expires_at);
');
$db->exec("INSERT INTO users (id, github_username) VALUES (1, 'octocat')");
$db->exec("INSERT INTO users (id, github_username) VALUES (2, 'hubot')");

const SESSION_DURATION = 2592000;

// --- helpers mirroring the patched model exactly ---

function sessionDuration(?int $cookieTtl = null): int
{
    $ttl = (int)($cookieTtl ?: 0);
    return $ttl > 0 ? $ttl : SESSION_DURATION;
}

function setSession(PDO $db, int $userId, ?int $cookieTtl = null): array
{
    $hash = bin2hex(random_bytes(32));
    $expiry = time() + sessionDuration($cookieTtl);

    $stmt = $db->prepare('
        INSERT INTO sessions (user_id, session_hash, created_at, expires_at)
        VALUES (?, ?, ?, ?)
    ');
    $stmt->execute([$userId, $hash, date('Y-m-d H:i:s'), date('Y-m-d H:i:s', $expiry)]);

    // The cookie gets the same absolute expiry, so the two cannot drift.
    return ['hash' => $hash, 'cookie_expiry' => $expiry];
}

function getSession(PDO $db, ?string $hash): ?int
{
    $hash = $hash ?? '';
    if ($hash === '') {
        return null;
    }

    $stmt = $db->prepare('
        SELECT s.user_id
        FROM sessions s
        JOIN users u ON u.id = s.user_id
        WHERE s.session_hash = ? AND s.expires_at > ?
    ');
    $stmt->execute([$hash, date('Y-m-d H:i:s')]);
    $session = $stmt->fetch(PDO::FETCH_ASSOC);

    return $session ? (int)$session['user_id'] : null;
}

function destroySession(PDO $db, ?string $hash): void
{
    $hash = $hash ?? '';
    if ($hash !== '') {
        $db->prepare('DELETE FROM sessions WHERE session_hash = ?')->execute([$hash]);
    }
}

function rowCount(PDO $db, string $hash): int
{
    $stmt = $db->prepare('SELECT COUNT(*) FROM sessions WHERE session_hash = ?');
    $stmt->execute([$hash]);
    return (int)$stmt->fetchColumn();
}

// --- minting ---

echo "\nminting\n";

$a = setSession($db, 1);

check('a session resolves to its user', getSession($db, $a['hash']) === 1);
check('the id is 64 hex chars', (bool)preg_match('/^[0-9a-f]{64}$/', $a['hash']));
check('a row was recorded', rowCount($db, $a['hash']) === 1);
$stmt = $db->prepare('SELECT 1 FROM sessions WHERE session_hash = ? AND expires_at = ?');
$stmt->execute([$a['hash'], date('Y-m-d H:i:s', $a['cookie_expiry'])]);
check('the cookie expiry matches the row', (bool)$stmt->fetchColumn());

// --- rotation: the whole point ---

echo "\nrotation\n";

$b = setSession($db, 1);

check('a second login mints a different id', $a['hash'] !== $b['hash']);
check('both ids are live at once', getSession($db, $a['hash']) === 1 && getSession($db, $b['hash']) === 1);
check('one user may hold several sessions', (int)$db->query('SELECT COUNT(*) FROM sessions WHERE user_id = 1')->fetchColumn() === 2);


$c = setSession($db, 2);
check('a different user gets a different id', $c['hash'] !== $a['hash']);
check('and resolves to that user', getSession($db, $c['hash']) === 2);
// Not derived from anything: twenty mints for one user, twenty distinct ids.
$many = [];
for ($i = 0; $i < 20; $i++) {
    $many[] = setSession($db, 1)['hash'];
}
check('twenty mints give twenty distinct ids', count(array_unique($many)) === 20);
check('all twenty resolve to that user', count(array_filter($many, fn($h) => getSession($db, $h) === 1)) === 20);

$dup = false;
try {
    $db->prepare('INSERT INTO sessions (user_id, session_hash, created_at, expires_at) VALUES (?, ?, ?, ?)')
       ->execute([2, $a['hash'], date('Y-m-d H:i:s'), '2099-01-01 00:00:00']);
} catch (PDOException $e) {
    $dup = true;
}
check('the same id cannot be inserted twice', $dup);

// --- revocation ---

echo "\nrevocation\n";

destroySession($db, $b['hash']);

check('a destroyed session stops resolving', getSession($db, $b['hash']) === null);
check('its row is gone', rowCount($db, $b['hash']) === 0);
check('the user\'s other session is untouched', getSession($db, $a['hash']) === 1);

destroySession($db, '');
check('destroying an empty id is harmless', getSession($db, $a['hash']) === 1);

// --- expiry, enforced server-side ---

echo "\nexpiry\n";

$stale = bin2hex(random_bytes(32));
$db->prepare('INSERT INTO sessions (user_id, session_hash, created_at, expires_at) VALUES (?, ?, ?, ?)')
   ->execute([1, $stale, '2020-01-01 00:00:00', '2020-02-01 00:00:00']);

check('an expired session does not resolve', getSession($db, $stale) === null);
check('even though its row still exists', rowCount($db, $stale) === 1);

$boundary = bin2hex(random_bytes(32));
$db->prepare('INSERT INTO sessions (user_id, session_hash, created_at, expires_at) VALUES (?, ?, ?, ?)')
   ->execute([1, $boundary, date('Y-m-d H:i:s'), date('Y-m-d H:i:s', time() + 2)]);
check('a session expiring shortly still resolves', getSession($db, $boundary) === 1);

check('TINY_COOKIE_TTL drives the lifetime', sessionDuration(31536000) === 31536000);
check('an unset TTL falls back to 30 days', sessionDuration(null) === 2592000 && sessionDuration(0) === 2592000);

// --- rejection ---

echo "\nrejection\n";

check('an unknown id is rejected', getSession($db, bin2hex(random_bytes(32))) === null);
check('the empty string is rejected', getSession($db, '') === null);
check('null is rejected', getSession($db, null) === null);
check('a truncated id is rejected', getSession($db, substr($a['hash'], 0, -1)) === null);

$orphan = bin2hex(random_bytes(32));
$db->prepare('INSERT INTO sessions (user_id, session_hash, created_at, expires_at) VALUES (?, ?, ?, ?)')
   ->execute([999, $orphan, date('Y-m-d H:i:s'), '2099-01-01 00:00:00']);
check('a session for a deleted user is rejected', getSession($db, $orphan) === null);

// --- the clean break: old cookies stop working ---

echo "\nthe clean break\n";

$helper = dirname(__DIR__) . '/tiny/helpers/cypher.php';
if (is_file($helper)) {
    if (!class_exists('tiny')) {
        class tiny
        {
            public static function registerHelper(string $name, callable $factory): void
            {
            }
        }
    }
    require_once $helper;
    $cypher = new Cypher();
    $secret = 'test-secret-not-a-real-one';

    $legacy = $cypher->encrypt('1', $secret);
    check('the old scheme really was deterministic', $cypher->encrypt('1', $secret) === $legacy);
    check('an old-style cookie value no longer authenticates', getSession($db, $legacy) === null);
    check('and it is not even the right shape', !preg_match('/^[0-9a-f]{64}$/', $legacy));
} else {
    echo "  SKIP  old-cookie checks (tiny submodule not initialised)\n";
}

echo "\n$pass passed, $fail failed\n\n";
exit($fail === 0 ? 0 : 1);
