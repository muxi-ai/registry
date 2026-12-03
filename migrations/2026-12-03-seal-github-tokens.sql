-- Phase 4: GitHub tokens to AES-256-GCM (schema check, not a blind ALTER)
--
-- users.github_oauth_token and users.github_refresh_token are Category B: they
-- are decrypted and sent to GitHub, never compared, so a random nonce is fine
-- and seal()/open() is the right primitive. The application change needs no
-- schema change -- only enough room for the longer ciphertext.
--
--   legacy  base64url(AES-256-CBC(plaintext))        ~= 4/3 * (len + 16)
--   sealed  "v2:" + base64url(nonce|ciphertext|tag)  ~= 4/3 * (len + 28) + 3
--
-- So a sealed value is roughly a third longer than the legacy one, plus three
-- bytes of prefix:
--
--   40-char token (gho_/ghu_)   64 chars legacy  ->   94 sealed
--   76-char token (ghr_)       107 chars legacy  ->  142 sealed
--  255-char token             ~363 chars legacy  ->  381 sealed
--
-- This repo has no schema file, so check the live definition rather than
-- guessing. Run this first:

SELECT column_name, data_type, character_maximum_length, is_nullable
FROM information_schema.columns
WHERE table_schema = DATABASE()
  AND table_name = 'users'
  AND column_name IN ('github_oauth_token', 'github_refresh_token');

-- If character_maximum_length is NULL (TEXT) or >= 512, nothing to do.
--
-- If it is VARCHAR(255), today's GitHub tokens still fit -- 142 is the longest
-- realistic sealed value -- but there is no headroom, and a silent truncation
-- here costs the user a re-authorisation. Widen to TEXT, preserving whatever
-- nullability the query above reported:
--
--   ALTER TABLE users
--       MODIFY COLUMN github_oauth_token   TEXT NULL,
--       MODIFY COLUMN github_refresh_token TEXT NULL;
--
-- It is left commented out deliberately: MODIFY restates the whole column
-- definition, so running it without checking would silently drop a NOT NULL or
-- a DEFAULT. Read the result above, then write the statement to match.
--
-- The data itself is converted by migrations/2026-12-03-seal-github-tokens.php,
-- which is dry-run by default. Deploy the application change first: open()
-- reads both formats, so sealed rows written by a live login during the
-- backfill are fine, whereas backfilling ahead of the deploy leaves rows the
-- old decrypt() cannot read.
