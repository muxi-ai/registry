-- Phase 1: session integrity -- SQLite dialect
--
-- Companion to 2026-12-03-session-integrity.sql. Same table, same contract,
-- same reasoning; read that file for why sessions moved out of the cookie.
-- This one exists because the MySQL version cannot run here: .env.local sets
-- TINY_DB_TYPE=sqlite, and SQLite rejects AUTO_INCREMENT, ENGINE, CHARSET,
-- COLLATE and inline UNIQUE/KEY clauses outright --
--
--     Parse error: near "AUTO_INCREMENT": syntax error
--
-- -- which means the table was never created. app/models/user.php inserts into
-- sessions on every login (setSession), resolves through it on every request
-- (getSession) and deletes from it on logout (destroySession), so until this
-- runs, Phase 1 cannot authenticate anyone on a SQLite deployment.
--
-- Dialect mapping, and why each choice is safe:
--
--   BIGINT UNSIGNED AUTO_INCREMENT  ->  INTEGER PRIMARY KEY AUTOINCREMENT
--       SQLite's rowid alias. Matches users.id and cli_tokens.id, which are
--       already declared this way, so a JOIN on user_id needs no cast.
--
--   CHAR(64) / BIGINT               ->  TEXT / INTEGER
--       SQLite ignores declared widths; the length is enforced by the code
--       that writes it (bin2hex(random_bytes(32)) is always 64 hex chars).
--
--   DATETIME                        ->  DATETIME
--       Kept verbatim. SQLite gives it NUMERIC affinity, and the
--       'Y-m-d H:i:s' strings the model writes will not convert to a number,
--       so they are stored and compared as TEXT. That format sorts
--       lexicographically in the same order it sorts chronologically, which is
--       what makes getSession()'s `expires_at > ?` enforce expiry correctly.
--       cli_tokens.expires_at already relies on this, so it is the
--       established pattern in this schema, not a new assumption.
--
--   UNIQUE KEY / KEY                ->  separate CREATE [UNIQUE] INDEX
--       SQLite has no inline index syntax. Index names are global here, not
--       per-table, so they keep the sessions_ prefix to stay collision-free
--       alongside the existing idx_* indexes.
--
-- IF NOT EXISTS throughout, so re-running this is a no-op rather than an error.
--
-- user_id carries no FOREIGN KEY, matching the MySQL file. That file omits it
-- because users.id cannot be verified from source; here the reason is
-- different but points the same way -- SQLite only enforces foreign keys when
-- PRAGMA foreign_keys is ON, which is per-connection and not set anywhere in
-- this repo, so an FK here would be decoration that silently does nothing.
-- getSession() joins users instead, so a deleted user cannot authenticate
-- either way.

CREATE TABLE IF NOT EXISTS sessions (
    id            INTEGER PRIMARY KEY AUTOINCREMENT,
    user_id       INTEGER NOT NULL,
    session_hash  TEXT NOT NULL,
    created_at    DATETIME NOT NULL,
    expires_at    DATETIME NOT NULL
);

CREATE UNIQUE INDEX IF NOT EXISTS sessions_session_hash ON sessions (session_hash);
CREATE INDEX IF NOT EXISTS sessions_user_id            ON sessions (user_id);
CREATE INDEX IF NOT EXISTS sessions_expires_at         ON sessions (expires_at);

-- As in the MySQL version: the UNIQUE on session_hash is a correctness check
-- on the random id, not a cap of one session per user. Several rows may share
-- a user_id, which is what makes concurrent logins work.
--
-- Nothing prunes expired rows yet. sessions_expires_at is here so that a
-- periodic `DELETE FROM sessions WHERE expires_at <= datetime('now')` stays
-- cheap when something does.
