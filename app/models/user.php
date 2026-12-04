<?php

declare(strict_types=1);

tiny::helpers(['mailgun']);

/**
 * User Model
 *
 * Handles user authentication, account management, and related operations
 */
class User extends TinyModel
{
    /**
     * HKDF context labels for Cypher.
     *
     * Each one is mixed into the subkey that protects its column -- as the HKDF
     * info string for the lookup hashes, and additionally as the AEAD's
     * associated data for the sealed values. They are part of the stored format:
     * once a row exists, changing a label makes that row unreadable. Treat them
     * as frozen.
     */
    private const CLI_TOKEN_CONTEXT = 'cli_token';
    private const GITHUB_OAUTH_CONTEXT = 'github_oauth_token';
    private const GITHUB_REFRESH_CONTEXT = 'github_refresh_token';

    /**
     * Retrieves account information for a user
     *
     * @param null|int|string $id User ID (defaults to current user)
     * @return object Account information object
     */
    public function getAccount(null|int|string $id = null): object
    {
        // Use current user ID if none provided
        $id = $id ?? tiny::user()->id;
        // Fetch account data from database
        $account = tiny::db()->getOne('accounts', ['account_id' => $id]);

        // Return formatted account object with essential information
        return (object) [
            'name' => $account['account_first_name'] . ' ' . $account['account_last_name'],
            'email' => $account['account_login_email'],
        ];
    }

    /**
     * Fallback session lifetime, used when TINY_COOKIE_TTL is not configured.
     */
    private const SESSION_DURATION = 2592000; // 30 days

    /**
     * How long a new session should last, in seconds
     *
     * Taken from TINY_COOKIE_TTL so that the cookie and the sessions row cannot
     * drift apart -- a cookie outliving its row would simply stop working, and a
     * row outliving its cookie would stay valid for anyone holding the value.
     *
     * @return int Lifetime in seconds
     */
    private function sessionDuration(): int
    {
        $ttl = (int)(@$_SERVER['TINY_COOKIE_TTL'] ?: 0);
        return $ttl > 0 ? $ttl : self::SESSION_DURATION;
    }

    /**
     * Creates a user session: records it, then sets the cookie
     *
     * @param int $userId User ID
     * @return void
     */
    public function setSession(int $userId): void
    {
        // Opaque, random session identifier.
        //
        // This must NOT be derived from the user id. Cypher derives its IV from
        // the key, so encrypt($userId) is a constant -- the same value on every
        // login, for the lifetime of TINY_CRYPTO_SECRET -- which made a session
        // impossible to rotate or revoke and a leaked cookie permanent.
        $hash = bin2hex(random_bytes(32));
        $expiry = time() + $this->sessionDuration();

        tiny::db()->insert('sessions', [
            'user_id' => $userId,
            'session_hash' => $hash,
            'created_at' => date('Y-m-d H:i:s'),
            'expires_at' => date('Y-m-d H:i:s', $expiry),
        ]);

        tiny::cookie('user', ['hash' => $hash])->save($expiry);
    }

    /**
     * Resolves a session id to its user
     *
     * The cookie carries an opaque id and nothing else, so the lookup has to
     * happen here: this is what makes expires_at enforceable and
     * destroySession() effective.
     *
     * @param string|null $hash Session id; read from the cookie when omitted
     * @return int|null User ID, or null if the session is unknown or expired
     */
    public function getSession(?string $hash = null): ?int
    {
        $hash = $hash ?? (string)(tiny::cookie('user')->data['hash'] ?? '');
        if ($hash === '') {
            return null;
        }

        // Joining users means a deleted account cannot authenticate even if its
        // session row outlives it.
        $session = tiny::db()->getOneQuery(
            'SELECT s.user_id
             FROM sessions s
             JOIN users u ON u.id = s.user_id
             WHERE s.session_hash = ? AND s.expires_at > ?',
            [$hash, date('Y-m-d H:i:s')]
        );

        return $session ? (int)$session['user_id'] : null;
    }

    /**
     * Destroys the current user session
     *
     * Deletes the row first, so the session is revoked server-side whether or
     * not the browser honours the cookie removal.
     *
     * @return void
     */
    public function destroySession(): void
    {
        $hash = (string)(tiny::cookie('user')->data['hash'] ?? '');
        if ($hash !== '') {
            tiny::db()->delete('sessions', ['session_hash' => $hash]);
        }

        tiny::cookie('user')->destroy();
    }

    /**
     * Sends an account activation email to a new user
     *
     * This method prepares and sends an email to a newly registered user with a link
     * to activate their account and set up their password. The email is sent in both
     * HTML and plain text formats.
     *
     * @param string $email The recipient's email address
     * @param string $name The recipient's name for personalization
     * @param string $verification_url The URL that the user needs to click to activate their account
     * @return void
     */
    public function sendActivationEmail(string $email, string $name, string $verification_url): void
    {
        // Prepare HTML version of the email with formatting and button
        $htmlMessage = "
            <p>Hi {$name},</p>
            <p>Welcome to MUXI Registry - I'm glad you're here!</p>
            <p>To access your account, please click the link below:</p>
            <p><a href=\"$verification_url\" class=\"button\">MUXI Registry ›</a></p>
            ";

        // Prepare plain text version of the email for clients that don't support HTML
        $textMessage =
            'Hi ' . $name . ',' .
            "\n\nWelcome to MUXI Registry - I'm glad you're here!" .
            "\n\nTo access your account, please click the link below: $verification_url";

        // Apply email templates to both message formats
        $htmlMessage = tiny::emailLayout($htmlMessage, 'layouts/emails/default.html');
        $textMessage = tiny::emailLayout($textMessage, 'layouts/emails/text.html');

        // Send the email using the mailgun service with named parameters
        tiny::mailgun()->sendEmail(
            to_email: $email,
            to_name: $name,
            subject: 'Welcome to MUXI Registry!',
            html: $htmlMessage,
            text: $textMessage,
        );
    }

    /**
     * Retrieves a user record by their email address
     *
     * @param string $email The email address to search for
     * @return array User record as an associative array
     */
    public function findAccountByEmail(string $email): ?array
    {
        // Query the accounts table for a record matching the provided email
        $result = tiny::db()->getOne('users', ['LOWER(github_email)' => strtolower($email)]);
        return $result ? $result : [];
    }

    /**
     * Retrieves a user record by their GitHub ID
     *
     * @param string $ghUserId The GitHub ID to search for
     * @return array User record as an associative array
     */
    public function findUserByGitHubId(int $ghUserId): ?array
    {
        // Query the accounts table for a record matching the provided email
        $result = tiny::db()->getOne('users', ['github_id' => $ghUserId]);
        return $result ? $result : [];
    }

    /**
     * Creates a new user account in the database
     *
     * This method handles the creation of a new user account with standardized
     * formatting and default values. It generates a unique account hash,
     * normalizes user input, and allows for additional custom fields.
     *
     * @param string $email User's email address
     * @param string $first_name User's first name
     * @param string $last_name User's last name
     * @param array $extra_payload Additional fields to include in the account record
     * @return array Complete account data including the newly created account_id
     */
    public function createOrUpdateUser(object $ghUser)
    {
        $secret = (string) @$_SERVER['TINY_CRYPTO_SECRET'];

        // Prepare the base account payload with default values
        $payload = [
            'github_id' => $ghUser->id,
            'github_username' => $ghUser->login,
            'registry_username' => $ghUser->login,
            'github_avatar' => str_replace('?v=4', '', trim($ghUser->avatar_url)),
            'github_email' => trim(strtolower($ghUser->email)),
            'github_type' => strtolower(trim($ghUser->type)),
            'github_oauth_token' => tiny::cypher()->seal($ghUser->github_oauth_token, $secret, self::GITHUB_OAUTH_CONTEXT),
            'first_name' => ucwords(trim($ghUser->first_name)),
            'last_name' => ucwords(trim($ghUser->last_name)),
            'company' => $ghUser->company,
            'bio' => $ghUser->bio,
            'twitter_username' => $ghUser->twitter_username,
            'is_verified' => true,
            'created_at' => date('Y-m-d H:i:s'),
            'last_seen_at' => date('Y-m-d H:i:s'),
        ];

        // github_refresh_token and github_token_expires_at were written here and
        // read nowhere, and in practice never written either: both columns are
        // empty for every account on record. A GitHub App only returns a
        // refresh_token and expires_in when "expiring user authorization
        // tokens" is enabled for it, and it is not -- so the user token does
        // not expire and GitHub sends neither field.
        //
        // Storing a credential nothing consumes is the thing the rest of this
        // work has been removing, so the writes are gone. The columns stay, and
        // this is the note for whoever needs them: if expiring user tokens are
        // ever switched on, github_oauth_token starts expiring after eight
        // hours and every GitHub operation breaks once it does. That needs an
        // actual refresh flow -- re-seal the new token under
        // GITHUB_REFRESH_CONTEXT, which is still defined above for the purpose
        // -- not just these two lines back.

        // tiny::dd($payload);

        $existingUser = $this->findUserByGitHubId($ghUser->id);
        if ($existingUser) {
            $payload['id'] = $existingUser['id'];
            tiny::db()->update('users', $payload, ['id' => $existingUser['id']]);
            return $existingUser;
        }

        // Insert the new account into the database
        tiny::db()->insert('users', $payload);

        // Add the newly created account ID to the returned data
        $payload['id'] = tiny::db()->lastInsertId();

        return $payload;
    }

    /**
     * Creates a new CLI token for a user
     *
     * @param int $userId The user's ID
     * @param string $name The name of the token
     * @return string The token
     */
    public function createCliToken(int $userId, string $name = 'CLI Token'): string
    {
        $secret = (string) @$_SERVER['TINY_CRYPTO_SECRET'];
        $token = 'mxr_' . tiny::nanoId(60);
        tiny::db()->insert('cli_tokens', [
            'user_id' => $userId,
            // Only the HMAC is stored. The token itself is returned once, to
            // the caller, and is not recoverable from this row -- which is the
            // point: there is no longer a reversible copy to steal or to keep
            // in step with the rest of the crypto.
            'token_hmac' => tiny::cypher()->index($token, $secret, self::CLI_TOKEN_CONTEXT),
            'name' => $name,
            'expires_at' => '2099-12-31 23:59:59', // never expire
            'created_at' => date('Y-m-d H:i:s'),
            'last_used_at' => null,
        ]);
        return $token;
    }

    /**
     * Retrieves a user by their CLI token
     *
     * Matches on the token's HMAC, which is the only stored representation.
     * The legacy ciphertext fallback that let a pre-token_hmac token upgrade
     * itself on first use is gone, along with the column it read: every token
     * now carries an HMAC, so there is nothing left to fall back to.
     *
     * @param string $token The token to search for
     * @return array|null The user's data as an associative array or null if not found
     */
    public function getUserByCliToken(string $token): ?array
    {
        $secret = (string) @$_SERVER['TINY_CRYPTO_SECRET'];
        $now = date('Y-m-d H:i:s');
        $hmac = tiny::cypher()->index($token, $secret, self::CLI_TOKEN_CONTEXT);

        $user = $this->findUserByCliToken($hmac, $now);
        if (!$user) {
            return null;
        }

        tiny::db()->update('cli_tokens', ['last_used_at' => $now], ['id' => $user['token_id']]);

        return $user;
    }

    /**
     * Fetches the user who owns an unexpired CLI token, matched on its HMAC
     *
     * @param string $hmac The token's HMAC, from Cypher::index()
     * @param string $now Timestamp used for the expiry comparison
     * @return array|null The joined user row, or null if there is no match
     */
    private function findUserByCliToken(string $hmac, string $now): ?array
    {
        $user = tiny::db()->getOneQuery('
            SELECT u.*, c.id as token_id, c.name as token_name
            FROM users u
            LEFT JOIN cli_tokens c ON u.id = c.user_id
            WHERE c.token_hmac = ? AND c.expires_at > ?
        ', [$hmac, $now]);

        return $user ?: null;
    }

    /**
     * Retrieves complete user account data by their ID
     *
     * @param int $userId The user's ID
     * @return array|null Complete user account data as an associative array or null if not found
     */
    public function getUserById(int $userId): array
    {
        $result = tiny::db()->getOne('users', ['id' => $userId]);
        return $result ? $result : [];
    }

    /**
     * Retrieves the user's GitHub access token by their ID
     *
     * Reads values written by seal(). open() recognises the legacy format and
     * falls back to it, so rows that predate the backfill still resolve.
     *
     * @param int $userId The user's ID
     * @return string|null The user's GitHub OAuth token, or null if there is
     *                     none stored or it cannot be read
     */
    public function getGitHubAccessTokenByUserId(int $userId): ?string
    {
        $result = tiny::db()->getOne('users', ['id' => $userId], 'github_oauth_token');
        if (!$result || ($result['github_oauth_token'] ?? '') === '') {
            return null;
        }

        // open() returns false on tamper and on malformed input alike, and ''
        // is a legitimate plaintext -- so compare identically, not loosely.
        $token = tiny::cypher()->open(
            $result['github_oauth_token'],
            (string) @$_SERVER['TINY_CRYPTO_SECRET'],
            self::GITHUB_OAUTH_CONTEXT
        );

        return $token === false ? null : $token;
    }
}
