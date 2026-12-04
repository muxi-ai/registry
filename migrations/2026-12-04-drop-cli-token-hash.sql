-- Phase 5: drop cli_tokens.token_hash -- MySQL dialect
--
-- Companion to 2026-12-04-drop-cli-token-hash.sqlite.sql. Read that file for
-- why the column existed and why it can now go; only the mechanics differ.
-- MySQL supports dropping a unique column directly, so no table rebuild is
-- needed -- dropping the column drops its index with it.
--
-- RUN ORDER. Irreversible, and it must come after
-- 2026-12-04-rotate-crypto-secret.php. Once the column is gone a token's
-- plaintext exists only on the user's machine. Confirm the rotation finished:
--
--     SELECT COUNT(*) FROM cli_tokens WHERE token_hmac IS NULL OR token_hmac = '';
--
-- which must return 0 before you continue.
--
-- DEPLOY ORDER. token_hash is NOT NULL, so the release that stops writing it
-- cannot deploy before this migration. Run this first, then deploy. In
-- between, new CLI tokens cannot be created while existing ones keep working.

ALTER TABLE cli_tokens
    MODIFY COLUMN token_hmac CHAR(64) NOT NULL,
    DROP COLUMN token_hash;

-- MODIFY restates the whole column definition, so this assumes token_hmac is
-- CHAR(64) with no default -- as created by 2026-12-03-cli-token-hmac.sql.
-- Verify before running if that file was edited:
--
--     SHOW CREATE TABLE cli_tokens;
