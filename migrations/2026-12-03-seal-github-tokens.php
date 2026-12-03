#!/usr/bin/env php
<?php

/**
 * Phase 4 backfill: re-encrypt the stored GitHub tokens with seal().
 *
 * users.github_oauth_token and users.github_refresh_token hold
 * base64url(AES-256-CBC(token)) under a key of md5(TINY_CRYPTO_SECRET) and an
 * IV derived from that same key -- unauthenticated, and deterministic, so equal
 * plaintexts produce equal ciphertexts. This rewrites each one as
 * "v2:" + base64url(nonce|ciphertext|tag) under AES-256-GCM, with an HKDF
 * subkey and the column's context label as associated data.
 *
 * Dry run by default. Nothing is written without --apply.
 *
 *   TINY_DB_HOST=...  TINY_DB_NAME=...  TINY_DB_USER=...  TINY_DB_PASS=... \
 *   TINY_CRYPTO_SECRET=... \
 *   php migrations/2026-12-03-seal-github-tokens.php [--apply] [--limit=N] [--quiet]
 *
 * Properties worth knowing before running it against production:
 *
 *  - Idempotent. A row already carrying the "v2:" prefix is skipped, so an
 *    interrupted run is resumed by running it again.
 *  - Order matters. Deploy the application change FIRST. open() reads both
 *    formats, so a login landing mid-backfill is harmless; backfilling ahead of
 *    the deploy leaves rows the old decrypt() cannot read.
 *  - Every write is verified. The new value is opened and compared to the
 *    plaintext before the UPDATE, and the UPDATE only matches a row whose
 *    column still holds the exact legacy value that was read -- so a concurrent
 *    login that re-sealed the row first is left alone rather than clobbered.
 *  - A row whose legacy value will not decrypt is counted and left untouched.
 *    That means the secret has already changed or the value was mangled; the
 *    user has to re-authorise with GitHub. The script exits non-zero if it
 *    finds any, so this cannot pass unnoticed.
 *  - No plaintext is printed, at any verbosity.
 *
 * Take a copy of the database first. These are live GitHub credentials.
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

foreach (['seal', 'open', 'isSealed'] as $needed) {
    if (!method_exists($cypher, $needed)) {
        fwrite(STDERR, "Cypher::$needed() is missing -- bump the tiny submodule past ranaroussi/tiny#11.\n");
        exit(1);
    }
}

// --- arguments ---

$apply = false;
$quiet = false;
$limit = 0;

foreach (array_slice($argv, 1) as $arg) {
    if ($arg === '--apply') {
        $apply = true;
    } elseif ($arg === '--quiet') {
        $quiet = true;
    } elseif (str_starts_with($arg, '--limit=')) {
        $limit = max(0, (int) substr($arg, 8));
    } else {
        fwrite(STDERR, "Unknown argument: $arg\n");
        fwrite(STDERR, "Usage: php " . basename(__FILE__) . " [--apply] [--limit=N] [--quiet]\n");
        exit(1);
    }
}

// --- environment ---

$secret = (string) (getenv('TINY_CRYPTO_SECRET') ?: '');
if ($secret === '') {
    fwrite(STDERR, "TINY_CRYPTO_SECRET is not set.\n");
    exit(1);
}

$host = (string) (getenv('TINY_DB_HOST') ?: '127.0.0.1');
$port = (string) (getenv('TINY_DB_PORT') ?: '3306');
$name = (string) (getenv('TINY_DB_NAME') ?: '');
$user = (string) (getenv('TINY_DB_USER') ?: '');
$pass = (string) (getenv('TINY_DB_PASS') ?: '');

if ($name === '' || $user === '') {
    fwrite(STDERR, "TINY_DB_NAME and TINY_DB_USER are required.\n");
    exit(1);
}

$db = new PDO("mysql:host=$host;port=$port;dbname=$name;charset=utf8mb4", $user, $pass, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES => false,
]);

// Column => HKDF context label. These must match User::GITHUB_*_CONTEXT.
const COLUMNS = [
    'github_oauth_token' => 'github_oauth_token',
    'github_refresh_token' => 'github_refresh_token',
];

// --- scan ---

$where = [];
foreach (array_keys(COLUMNS) as $column) {
    $where[] = "($column IS NOT NULL AND $column <> '' AND $column NOT LIKE 'v2:%')";
}

$sql = 'SELECT id, ' . implode(', ', array_keys(COLUMNS))
     . ' FROM users WHERE ' . implode(' OR ', $where)
     . ' ORDER BY id';
if ($limit > 0) {
    $sql .= ' LIMIT ' . $limit;
}

$rows = $db->query($sql)->fetchAll();

$total = (int) $db->query('SELECT COUNT(*) FROM users')->fetchColumn();

echo ($apply ? "APPLY" : "DRY RUN") . " -- " . count($rows) . " of $total user rows need converting\n\n";

$sealed = [];
$unreadable = [];
foreach (array_keys(COLUMNS) as $column) {
    $sealed[$column] = 0;
    $unreadable[$column] = 0;
}
$updated = 0;
$conflicts = 0;

foreach ($rows as $row) {
    $id = (int) $row['id'];
    $changes = [];

    foreach (COLUMNS as $column => $context) {
        $stored = (string) ($row[$column] ?? '');
        if ($stored === '' || $cypher->isSealed($stored)) {
            continue;
        }

        $plain = $cypher->decrypt($stored, $secret);
        if ($plain === false || $plain === '') {
            $unreadable[$column]++;
            if (!$quiet) {
                echo "  user $id: $column does not decrypt -- left as it is, user must re-authorise\n";
            }
            continue;
        }

        $new = $cypher->seal($plain, $secret, $context);

        // A write that cannot be read back is a bug, not a data problem.
        if ($cypher->open($new, $secret, $context) !== $plain) {
            fwrite(STDERR, "ABORT: user $id: $column sealed but did not open back identically.\n");
            exit(2);
        }

        $changes[$column] = ['old' => $stored, 'new' => $new];
        $sealed[$column]++;
    }

    if (!$changes) {
        continue;
    }

    if (!$quiet) {
        echo "  user $id: " . implode(', ', array_keys($changes)) . "\n";
    }

    if (!$apply) {
        continue;
    }

    // Guarded on the old value, so a concurrent login that already re-sealed
    // this row wins and is not overwritten.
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
    $params[] = $id;

    $stmt = $db->prepare(
        'UPDATE users SET ' . implode(', ', $set)
        . ' WHERE ' . implode(' AND ', $guard) . ' AND id = ?'
    );
    $stmt->execute($params);

    if ($stmt->rowCount() === 1) {
        $updated++;
    } else {
        $conflicts++;
        if (!$quiet) {
            echo "  user $id: changed underneath us -- skipped, re-run to pick it up\n";
        }
    }
}

// --- summary ---

echo "\n";
foreach (COLUMNS as $column => $context) {
    echo str_pad($column, 22) . ' ' . $sealed[$column] . " to seal, " . $unreadable[$column] . " unreadable\n";
}
echo str_pad('rows written', 22) . ' ' . ($apply ? (string) $updated : '0 (dry run)') . "\n";
if ($conflicts > 0) {
    echo str_pad('rows skipped', 22) . " $conflicts (changed concurrently -- re-run)\n";
}

$stuck = array_sum($unreadable);
if ($stuck > 0) {
    echo "\n$stuck value(s) could not be decrypted. Those users must re-authorise with GitHub.\n";
}
if (!$apply && $rows) {
    echo "\nNothing was written. Re-run with --apply.\n";
}

exit($stuck > 0 ? 1 : 0);
