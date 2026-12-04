#!/usr/bin/env php
<?php

/**
 * Phase 5: rotate TINY_CRYPTO_SECRET.
 *
 * Cypher takes the secret as a parameter on every call and has no notion of a
 * previous key, so the secret cannot be rolled over gradually: every value
 * derived from it has to be re-derived in one pass, with the application
 * stopped. This script is that pass.
 *
 * What depends on the secret, and how each is moved:
 *
 *   users.github_oauth_token    AEAD   open(old) -> seal(new)
 *   users.github_refresh_token  AEAD   open(old) -> seal(new)
 *   cli_tokens.token_hash       legacy decrypt(old) -> encrypt(new)
 *   cli_tokens.token_hmac       HMAC   index(plaintext, new)
 *
 * sessions.session_hash is 32 random bytes and is not derived from the secret,
 * so it is deliberately not touched.
 *
 * Dry run by default. Nothing is written without --apply.
 *
 *   TINY_CRYPTO_SECRET_OLD=... TINY_CRYPTO_SECRET_NEW=... \
 *   TINY_DB_TYPE=sqlite TINY_DB_NAME=/path/to/registry.db \
 *   php migrations/2026-12-04-rotate-crypto-secret.php [--apply] [--quiet]
 *
 * For MySQL, set TINY_DB_TYPE=mysql and the usual TINY_DB_HOST / _PORT /
 * _NAME / _USER / _PASS.
 *
 * Properties worth knowing before running it against production:
 *
 *  - It plans before it writes. Every value is classified in a first pass and
 *    nothing is written if any one of them is unreadable, so the database is
 *    never left half-rotated because row 3 of 6 failed.
 *  - All writes are one transaction. A partially rotated database is
 *    unreadable by the running application, so this commits or it does not.
 *  - Idempotent, in the only sense available here. A value that already reads
 *    under the new secret is reported as done and skipped, so an interrupted
 *    run is resumed by running it again with the same pair of secrets.
 *  - The legacy column is validated, not trusted. AES-CBC is unauthenticated,
 *    so decrypt() under the wrong key returns plausible garbage rather than
 *    false. A decrypted CLI token is accepted only if it still looks like one
 *    ("mxr_" and the nanoId alphabet); anything else counts as unreadable.
 *  - Every write is verified. The new value is read back under the new secret
 *    and compared to the plaintext before the UPDATE is issued, and again
 *    after the commit.
 *  - No plaintext, and neither secret, is printed at any verbosity.
 *
 * ORDERING. token_hash is the only recoverable source of a CLI token's
 * plaintext -- the token itself exists only on the user's machine. This script
 * must therefore run while that column is still present. Dropping it before
 * rotating leaves every CLI token permanently unrecoverable, re-issuance being
 * the only remedy.
 *
 * Take a copy of the database first, and keep the OLD secret until the new one
 * is proven. The backup is useless without it.
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "This script is CLI only.\n");
    exit(1);
}

// The helper registers itself with the framework on load; stub that out so the
// script stands alone and needs no bootstrap.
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

foreach (['seal', 'open', 'index', 'isSealed', 'encrypt', 'decrypt'] as $needed) {
    if (!method_exists($cypher, $needed)) {
        fwrite(STDERR, "Cypher::$needed() is missing -- bump the tiny submodule past ranaroussi/tiny#11.\n");
        exit(1);
    }
}

// --- arguments ---

$apply = false;
$quiet = false;

foreach (array_slice($argv, 1) as $arg) {
    if ($arg === '--apply') {
        $apply = true;
    } elseif ($arg === '--quiet') {
        $quiet = true;
    } else {
        fwrite(STDERR, "Unknown argument: $arg\n");
        fwrite(STDERR, "Usage: php " . basename(__FILE__) . " [--apply] [--quiet]\n");
        exit(1);
    }
}

// --- environment ---

$old = (string) (getenv('TINY_CRYPTO_SECRET_OLD') ?: '');
$new = (string) (getenv('TINY_CRYPTO_SECRET_NEW') ?: '');

if ($old === '' || $new === '') {
    fwrite(STDERR, "TINY_CRYPTO_SECRET_OLD and TINY_CRYPTO_SECRET_NEW are both required.\n");
    exit(1);
}
if (hash_equals($old, $new)) {
    fwrite(STDERR, "The two secrets are identical -- nothing to rotate.\n");
    exit(1);
}
if (strlen($new) < 32) {
    fwrite(STDERR, "TINY_CRYPTO_SECRET_NEW is only " . strlen($new) . " chars; use at least 32 (openssl rand -hex 32).\n");
    exit(1);
}

$type = strtolower((string) (getenv('TINY_DB_TYPE') ?: 'sqlite'));
$name = (string) (getenv('TINY_DB_NAME') ?: '');
if ($name === '') {
    fwrite(STDERR, "TINY_DB_NAME is required.\n");
    exit(1);
}

$options = [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES => false,
];

if ($type === 'sqlite') {
    if (!file_exists($name)) {
        fwrite(STDERR, "SQLite database not found: $name\n");
        exit(1);
    }
    $db = new PDO("sqlite:$name", null, null, $options);
} else {
    $host = (string) (getenv('TINY_DB_HOST') ?: '127.0.0.1');
    $port = (string) (getenv('TINY_DB_PORT') ?: '3306');
    $user = (string) (getenv('TINY_DB_USER') ?: '');
    $pass = (string) (getenv('TINY_DB_PASS') ?: '');
    if ($user === '') {
        fwrite(STDERR, "TINY_DB_USER is required for mysql.\n");
        exit(1);
    }
    $db = new PDO("mysql:host=$host;port=$port;dbname=$name;charset=utf8mb4", $user, $pass, $options);
}

// HKDF context labels. Frozen -- these must match User::GITHUB_*_CONTEXT and
// User::CLI_TOKEN_CONTEXT. Changing one is itself a breaking change.
const AEAD_COLUMNS = [
    'github_oauth_token' => 'github_oauth_token',
    'github_refresh_token' => 'github_refresh_token',
];
const CLI_TOKEN_CONTEXT = 'cli_token';

// A CLI token is 'mxr_' . tiny::nanoId(60), whose alphabet is [A-Za-z0-9_-].
// nanoId trims its own leading and trailing separators, so the length is not
// guaranteed to be exactly 60; the range below is deliberately generous. This
// predicate is what distinguishes a real decryption from CBC garbage.
const TOKEN_SHAPE = '/^mxr_[A-Za-z0-9_-]{16,128}$/';

/**
 * Classifies one AEAD value. GCM authenticates, so a successful open is proof
 * of the key -- no shape check needed.
 *
 * @return array{state: string, plain: ?string}
 */
function classifyAead(Cypher $c, string $stored, string $old, string $new, string $context): array
{
    if (!$c->isSealed($stored)) {
        // Still the legacy format: Phase 4's backfill has not run on this row,
        // and open() would fall through to unauthenticated decrypt().
        return ['state' => 'unsealed', 'plain' => null];
    }

    $plain = $c->open($stored, $new, $context);
    if ($plain !== false && $plain !== '') {
        return ['state' => 'done', 'plain' => $plain];
    }

    $plain = $c->open($stored, $old, $context);
    if ($plain !== false && $plain !== '') {
        return ['state' => 'rotate', 'plain' => $plain];
    }

    return ['state' => 'unreadable', 'plain' => null];
}

/**
 * Classifies one legacy CBC value, validating the plaintext's shape because
 * the cipher offers no integrity of its own.
 *
 * @return array{state: string, plain: ?string}
 */
function classifyLegacy(Cypher $c, string $stored, string $old, string $new): array
{
    $plain = $c->decrypt($stored, $new);
    if ($plain !== false && preg_match(TOKEN_SHAPE, $plain) === 1) {
        return ['state' => 'done', 'plain' => $plain];
    }

    $plain = $c->decrypt($stored, $old);
    if ($plain !== false && preg_match(TOKEN_SHAPE, $plain) === 1) {
        return ['state' => 'rotate', 'plain' => $plain];
    }

    return ['state' => 'unreadable', 'plain' => null];
}

// --- pass 1: plan ---

echo ($apply ? "APPLY" : "DRY RUN") . " -- planning\n\n";

$plan = ['users' => [], 'cli_tokens' => []];
$counts = ['rotate' => 0, 'done' => 0, 'unreadable' => 0, 'unsealed' => 0];
$blockers = [];

$where = [];
foreach (array_keys(AEAD_COLUMNS) as $column) {
    $where[] = "($column IS NOT NULL AND $column <> '')";
}
$sql = 'SELECT id, ' . implode(', ', array_keys(AEAD_COLUMNS))
     . ' FROM users WHERE ' . implode(' OR ', $where) . ' ORDER BY id';

foreach ($db->query($sql)->fetchAll() as $row) {
    $id = (int) $row['id'];
    foreach (AEAD_COLUMNS as $column => $context) {
        $stored = (string) ($row[$column] ?? '');
        if ($stored === '') {
            continue;
        }

        $r = classifyAead($cypher, $stored, $old, $new, $context);
        $counts[$r['state']]++;

        if ($r['state'] === 'rotate') {
            $sealed = $cypher->seal($r['plain'], $new, $context);
            if ($cypher->open($sealed, $new, $context) !== $r['plain']) {
                fwrite(STDERR, "ABORT: user $id: $column sealed but did not open back identically.\n");
                exit(2);
            }
            $plan['users'][] = ['id' => $id, 'column' => $column, 'old' => $stored, 'new' => $sealed];
            if (!$quiet) {
                echo "  user $id: $column -> reseal\n";
            }
        } elseif ($r['state'] === 'done') {
            if (!$quiet) {
                echo "  user $id: $column already reads under the new secret -- skipped\n";
            }
        } elseif ($r['state'] === 'unsealed') {
            $blockers[] = "user $id: $column is still in the legacy format -- run the Phase 4 backfill first";
        } else {
            $blockers[] = "user $id: $column reads under neither secret";
        }
    }
}

// Phase 5 ends by dropping token_hash, so this script has to cope with it
// being gone. Detect it without assuming a dialect -- pragma_table_info is
// SQLite-only and information_schema is MySQL-only -- by selecting zero rows
// and reading the statement's own column metadata.
$cols = [];
$probe = $db->query('SELECT * FROM cli_tokens LIMIT 0');
for ($i = 0; $i < $probe->columnCount(); $i++) {
    $meta = $probe->getColumnMeta($i);
    if (is_array($meta) && isset($meta['name'])) {
        $cols[] = $meta['name'];
    }
}
$hasTokenHash = in_array('token_hash', $cols, true);

if (!$hasTokenHash) {
    echo "\n  cli_tokens.token_hash is gone -- CLI tokens cannot be rotated.\n";
    echo "  If any token_hmac was derived from the old secret, those tokens must be re-issued.\n";
} else {
    foreach ($db->query('SELECT id, token_hash, token_hmac FROM cli_tokens ORDER BY id')->fetchAll() as $row) {
        $id = (int) $row['id'];
        $stored = (string) ($row['token_hash'] ?? '');
        if ($stored === '') {
            $blockers[] = "cli_token $id: token_hash is empty -- cannot re-derive its HMAC";
            continue;
        }

        $r = classifyLegacy($cypher, $stored, $old, $new);
        $counts[$r['state']]++;

        if ($r['state'] === 'rotate') {
            $hash = $cypher->encrypt($r['plain'], $new);
            $hmac = $cypher->index($r['plain'], $new, CLI_TOKEN_CONTEXT);
            if ($cypher->decrypt($hash, $new) !== $r['plain']) {
                fwrite(STDERR, "ABORT: cli_token $id: re-encrypted but did not decrypt back identically.\n");
                exit(2);
            }
            $plan['cli_tokens'][] = [
                'id' => $id,
                'old_hash' => $stored,
                'new_hash' => $hash,
                'new_hmac' => $hmac,
            ];
            if (!$quiet) {
                echo "  cli_token $id: token_hash + token_hmac -> re-derive\n";
            }
        } elseif ($r['state'] === 'done') {
            $expected = $cypher->index($r['plain'], $new, CLI_TOKEN_CONTEXT);
            if (!hash_equals((string) ($row['token_hmac'] ?? ''), $expected)) {
                // Hash moved but the HMAC did not; finish the job.
                $plan['cli_tokens'][] = [
                    'id' => $id,
                    'old_hash' => $stored,
                    'new_hash' => $stored,
                    'new_hmac' => $expected,
                ];
                if (!$quiet) {
                    echo "  cli_token $id: token_hmac out of step with token_hash -> re-derive HMAC\n";
                }
            } elseif (!$quiet) {
                echo "  cli_token $id: already reads under the new secret -- skipped\n";
            }
        } else {
            $blockers[] = "cli_token $id: token_hash decrypts to something that is not a token under either secret";
        }
    }
}

// --- gate ---

$pending = count($plan['users']) + count($plan['cli_tokens']);

echo "\n";
echo str_pad('to re-derive', 22) . " $pending value(s)\n";
echo str_pad('already rotated', 22) . ' ' . $counts['done'] . "\n";
if ($counts['unsealed'] > 0) {
    echo str_pad('still legacy', 22) . ' ' . $counts['unsealed'] . "\n";
}
if ($counts['unreadable'] > 0) {
    echo str_pad('unreadable', 22) . ' ' . $counts['unreadable'] . "\n";
}

if ($blockers) {
    echo "\nNothing was written. Resolve these first:\n";
    foreach ($blockers as $b) {
        echo "  - $b\n";
    }
    exit(1);
}

if ($pending === 0) {
    echo "\nEverything already reads under the new secret. Nothing to do.\n";
    exit(0);
}

if (!$apply) {
    echo "\nNothing was written. Re-run with --apply.\n";
    exit(0);
}

// --- pass 2: write, all or nothing ---

$db->beginTransaction();

try {
    foreach ($plan['users'] as $p) {
        $stmt = $db->prepare(
            "UPDATE users SET {$p['column']} = ? WHERE {$p['column']} = ? AND id = ?"
        );
        $stmt->execute([$p['new'], $p['old'], $p['id']]);
        if ($stmt->rowCount() !== 1) {
            throw new RuntimeException("user {$p['id']}: {$p['column']} changed underneath the rotation");
        }
    }

    foreach ($plan['cli_tokens'] as $p) {
        $stmt = $db->prepare(
            'UPDATE cli_tokens SET token_hash = ?, token_hmac = ? WHERE token_hash = ? AND id = ?'
        );
        $stmt->execute([$p['new_hash'], $p['new_hmac'], $p['old_hash'], $p['id']]);
        if ($stmt->rowCount() !== 1) {
            throw new RuntimeException("cli_token {$p['id']}: token_hash changed underneath the rotation");
        }
    }

    $db->commit();
} catch (Throwable $e) {
    $db->rollBack();
    fwrite(STDERR, "\nABORT: " . $e->getMessage() . "\nRolled back -- the database is unchanged.\n");
    exit(2);
}

echo "\n" . str_pad('rows written', 22) . " $pending\n";

// --- verify the committed state ---

$bad = 0;

foreach ($db->query($sql)->fetchAll() as $row) {
    foreach (AEAD_COLUMNS as $column => $context) {
        $stored = (string) ($row[$column] ?? '');
        if ($stored === '') {
            continue;
        }
        if ($cypher->open($stored, $new, $context) === false) {
            echo "  FAIL user {$row['id']}: $column does not open under the new secret\n";
            $bad++;
        }
        if ($cypher->open($stored, $old, $context) !== false) {
            echo "  FAIL user {$row['id']}: $column still opens under the OLD secret\n";
            $bad++;
        }
    }
}

if ($hasTokenHash) {
    foreach ($db->query('SELECT id, token_hash, token_hmac FROM cli_tokens ORDER BY id')->fetchAll() as $row) {
        $plain = $cypher->decrypt((string) $row['token_hash'], $new);
        if ($plain === false || preg_match(TOKEN_SHAPE, $plain) !== 1) {
            echo "  FAIL cli_token {$row['id']}: token_hash does not decrypt to a token under the new secret\n";
            $bad++;
            continue;
        }
        if (!hash_equals((string) $row['token_hmac'], $cypher->index($plain, $new, CLI_TOKEN_CONTEXT))) {
            echo "  FAIL cli_token {$row['id']}: token_hmac does not match index(token, new)\n";
            $bad++;
        }
    }
}

echo str_pad('verified', 22) . ' ' . ($bad === 0 ? "all values read under the new secret only\n" : "$bad problem(s)\n");

if ($bad > 0) {
    echo "\nThe commit succeeded but verification failed. Restore the backup and investigate.\n";
    exit(2);
}

echo "\nRotation complete. Swap TINY_CRYPTO_SECRET to the new value before starting the app.\n";
exit(0);
