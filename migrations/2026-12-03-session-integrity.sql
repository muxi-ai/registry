-- Phase 1: session integrity
--
-- Web sessions lived entirely in the cookie. `User::setSession()` set
-- cookie('user')['hash'] to Cypher::encrypt($userId) and nothing else; there was
-- no sessions table in this repo at all. `getSession()` decrypted that value and
-- returned the user id, and the middleware trusted it.
--
-- Because Cypher derives its IV from the key, encrypt($userId) is a constant:
-- the same string on every login, for the lifetime of TINY_CRYPTO_SECRET.
-- Consequences:
--
--   * the cookie never rotated -- logging out and back in produced the same value
--   * there was nothing to revoke -- destroySession() only dropped the
--     client-side cookie, which a holder of the value can simply ignore
--   * expiry was advisory -- enforced by the browser, never by the server
--
-- Net effect: a leaked cookie was a permanent, unrevocable credential, and the
-- only lever was rotating TINY_CRYPTO_SECRET globally -- which also makes every
-- stored GitHub token undecryptable until Phase 4 ships.
--
-- Sessions are now 32 random bytes (hex-encoded), minted per login, recorded
-- here, and resolved through this table on every request so that expires_at is
-- enforced and destroySession() genuinely revokes.
--
-- Every user signs in once more. Cookies already in the wild carry the old
-- deterministic value, which matches no row here, so they stop authenticating
-- the moment this deploys -- which is the point, not a side effect. This is the
-- same clean break muxi-ai/account took in its Phase 1, and the argument is
-- stronger here: there is no prior table to dual-read against.
--
-- user_id has no foreign key on purpose. This repo carries no schema file, so
-- the exact type and engine of users.id cannot be verified from source, and a
-- mismatched FK fails at migration time. getSession() joins users instead, so a
-- deleted user cannot authenticate regardless.
--
-- expires_at is indexed so that a periodic DELETE of expired rows stays cheap.
-- Nothing prunes this table yet; see the PR for where that would go.

CREATE TABLE IF NOT EXISTS sessions (
    id            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id       BIGINT NOT NULL,
    session_hash  CHAR(64) NOT NULL,
    created_at    DATETIME NOT NULL,
    expires_at    DATETIME NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY sessions_session_hash (session_hash),
    KEY sessions_user_id (user_id),
    KEY sessions_expires_at (expires_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- The UNIQUE on session_hash is a correctness check on the random id, not a cap
-- of one session per user: several rows may share a user_id, which is what makes
-- concurrent logins work. The old scheme could not have allowed that, since the
-- value was constant per user.
