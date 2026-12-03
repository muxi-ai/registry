-- Phase 3: CLI token lookup by HMAC
--
-- cli_tokens.token_hash holds Cypher(token) -- AES-256-CBC under a key derived
-- from TINY_CRYPTO_SECRET, with the IV derived from that same key. That
-- determinism is the only reason "WHERE token_hash = ?" ever worked: the lookup
-- re-encrypts the presented token and compares ciphertext.
--
-- It also makes the column reversible. Anyone holding the database and the
-- secret recovers every live CLI token, and these tokens never expire
-- (expires_at is 2099-12-31), so that exposure is permanent.
--
-- token_hmac is HMAC-SHA256(token) under an HKDF-SHA256 subkey derived from the
-- same secret with info = "index:cli_token". It is one-way: a dump yields
-- nothing a caller can replay. Lookups match on it from this release on.
--
-- token_hash stays for now. New rows write both columns, and a token issued
-- before this release is still matched by its ciphertext and has its HMAC
-- filled in on first use, so no CLI has to re-authenticate. Phase 4 backfills
-- whatever is left -- token_hash is reversible, so the HMAC can be computed
-- offline without the token holder -- and then drops the column.
--
-- CHAR(64): hash_hmac('sha256', ...) returns lowercase hex.
--
-- The unique index tolerates the NULLs on pre-existing rows: MySQL permits any
-- number of NULLs in a UNIQUE index.

ALTER TABLE cli_tokens
    ADD COLUMN token_hmac CHAR(64) NULL AFTER token_hash;

CREATE UNIQUE INDEX cli_tokens_token_hmac ON cli_tokens (token_hmac);
