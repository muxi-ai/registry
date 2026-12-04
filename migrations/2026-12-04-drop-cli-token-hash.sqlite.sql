-- Phase 5: drop cli_tokens.token_hash -- SQLite dialect
--
-- token_hash held base64url(AES-256-CBC(token)) under a key of
-- md5(TINY_CRYPTO_SECRET) with an IV derived from that same key. It was kept
-- through Phases 3 and 4 for two reasons: it let a token issued before
-- token_hmac existed upgrade itself on first use, and it was the only
-- recoverable source of a token's plaintext, which is what made the HMAC
-- re-derivable during the Phase 5 rotation.
--
-- Both reasons are now spent, and the column is the last place the weak cipher
-- touches stored data. This removes it.
--
-- RUN ORDER. This is the one irreversible step in Phase 5, and it must come
-- after 2026-12-04-rotate-crypto-secret.php has been applied. Once the column
-- is gone, a token's plaintext exists only on the user's machine: there is no
-- re-derivation path, only re-issuance. Confirm the rotation finished first --
--
--     SELECT COUNT(*) FROM cli_tokens WHERE token_hmac IS NULL OR token_hmac = '';
--
-- -- which must return 0. The rebuild below declares token_hmac NOT NULL and
-- will fail outright if it does not, but check deliberately rather than
-- relying on that.
--
-- DEPLOY ORDER. token_hash is declared NOT NULL, so the release that stops
-- writing it cannot go out before this migration -- inserting a new CLI token
-- would violate the constraint. Run this first, then deploy. Between the two,
-- creating a new CLI token fails while existing tokens keep authenticating,
-- because the lookup already matches on token_hmac. Keep the gap short.
--
-- WHY A REBUILD. SQLite cannot drop this column:
--
--     Error: cannot drop UNIQUE column: "token_hash"
--
-- It is declared TEXT UNIQUE NOT NULL, and the UNIQUE carries an implicit
-- index (sqlite_autoindex_cli_tokens_1) that cannot itself be dropped. So this
-- follows SQLite's documented procedure for an unsupported schema change:
-- create the table anew, copy the rows, drop the original, rename.
--
-- foreign_keys is turned off around it because DROP TABLE would otherwise fire
-- the ON DELETE CASCADE from cli_tokens to users. It is a PRAGMA, not a
-- statement, so it sits outside the transaction -- that ordering is required,
-- not stylistic.
--
-- Take a copy of the database first.

PRAGMA foreign_keys=off;

BEGIN;

-- Same shape as the original, minus token_hash. token_hmac becomes NOT NULL:
-- with the ciphertext gone it is the only identifier a token has, so a NULL
-- would be a row that can never authenticate.
CREATE TABLE cli_tokens_new (
    id           INTEGER PRIMARY KEY AUTOINCREMENT,
    user_id      INTEGER NOT NULL,
    token_hmac   TEXT NOT NULL,           -- HMAC-SHA256 under the 'cli_token' subkey
    name         TEXT,                    -- "My Laptop", "CI/CD", etc.
    expires_at   DATETIME,
    created_at   DATETIME DEFAULT CURRENT_TIMESTAMP,
    last_used_at DATETIME,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
);

INSERT INTO cli_tokens_new (id, user_id, token_hmac, name, expires_at, created_at, last_used_at)
SELECT id, user_id, token_hmac, name, expires_at, created_at, last_used_at
FROM cli_tokens;

DROP TABLE cli_tokens;

ALTER TABLE cli_tokens_new RENAME TO cli_tokens;

-- idx_cli_tokens_hash is deliberately not recreated: it indexed token_hash.
CREATE INDEX        idx_cli_tokens_user   ON cli_tokens (user_id);
CREATE UNIQUE INDEX cli_tokens_token_hmac ON cli_tokens (token_hmac);

COMMIT;

PRAGMA foreign_keys=on;

-- Afterwards, confirm the row count survived and the schema is sound:
--
--     SELECT COUNT(*) FROM cli_tokens;
--     PRAGMA integrity_check;
--     PRAGMA foreign_key_check;
