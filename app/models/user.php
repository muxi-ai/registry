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
     * Creates a user session by setting a secure cookie
     *
     * @param int $userId User ID
     * @return void
     */
    public function setSession(int $userId): void
    {
        // Create and save a secure cookie with encrypted user information
        tiny::cookie('user', [
            'hash' => $this->encryptUserHash((string)$userId),
        ])->save();
    }

    /**
     * Gets the user session from the cookie hash
     *
     * @param string $hash The encrypted hash to decrypt
     * @return object|null User object or null if decryption fails
     */
    public function getSession(): ?int
    {
        return $this->decryptUserHash(tiny::cookie('user')->data['hash']);
    }

    /**
     * Destroys the current user session(s)
     *
     * This method removes the user authentication cookie, effectively logging the user out
     * of the application. It's typically called during the logout process.
     *
     * @return void
     */
    public function destroySession(): void
    {
        // Delete the user cookie to terminate the session
        tiny::cookie('user')->destroy();
    }

    /**
     * Decrypts a user hash (without nonce)
     *
     * @param string $hash The encrypted hash to decrypt
     * @return int|null User ID or null if decryption fails
     */
    public function decryptUserHash(string $hash): ?int
    {
        // Decrypt the hash
        $decrypted = tiny::cypher()->decrypt($hash, @$_SERVER['TINY_CRYPTO_SECRET']);
        return $decrypted ? (int)$decrypted : null;
    }

    /**
     * Encrypts user information into a secure hash (without nonce)
     *
     * @param string $data User data to encrypt
     * @return string Encrypted hash
     */
    public function encryptUserHash(string $data): string
    {
        return tiny::cypher()->encrypt($data, @$_SERVER['TINY_CRYPTO_SECRET']);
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

        if (!empty($ghUser->github_refresh_token)) {
            $payload['github_refresh_token'] = tiny::cypher()->seal($ghUser->github_refresh_token, $secret, self::GITHUB_REFRESH_CONTEXT);
        }
        if (!empty($ghUser->github_token_expires_at)) {
            $payload['github_token_expires_at'] = $ghUser->github_token_expires_at;
        }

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
            // Reversible legacy copy, written only so that rolling back to the
            // previous release keeps tokens working. Phase 4 drops the column.
            'token_hash' => tiny::cypher()->encrypt($token, $secret),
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
     * Matches on the token's HMAC. A token issued before token_hmac existed is
     * found by its legacy ciphertext instead and has its HMAC written on the
     * way out, so an active token upgrades itself the first time it is used and
     * nobody has to re-authenticate.
     *
     * @param string $token The token to search for
     * @return array|null The user's data as an associative array or null if not found
     */
    public function getUserByCliToken(string $token): ?array
    {
        $secret = (string) @$_SERVER['TINY_CRYPTO_SECRET'];
        $now = date('Y-m-d H:i:s');
        $hmac = tiny::cypher()->index($token, $secret, self::CLI_TOKEN_CONTEXT);

        $needsUpgrade = false;
        $user = $this->findUserByCliTokenColumn('token_hmac', $hmac, $now);

        if (!$user) {
            $legacy = tiny::cypher()->encrypt($token, $secret);
            $user = $this->findUserByCliTokenColumn('token_hash', $legacy, $now);
            $needsUpgrade = (bool) $user;
        }

        if (!$user) {
            return null;
        }

        $changes = ['last_used_at' => $now];
        if ($needsUpgrade) {
            $changes['token_hmac'] = $hmac;
        }
        tiny::db()->update('cli_tokens', $changes, ['id' => $user['token_id']]);

        return $user;
    }

    /**
     * Fetches the user who owns an unexpired CLI token, matched on one column
     *
     * @param string $column Column to match -- token_hmac or token_hash only
     * @param string $value The value to match against it
     * @param string $now Timestamp used for the expiry comparison
     * @return array|null The joined user row, or null if there is no match
     */
    private function findUserByCliTokenColumn(string $column, string $value, string $now): ?array
    {
        // Interpolated into the statement below, so it is pinned to the two
        // literals this class passes. Never reachable from request input.
        if ($column !== 'token_hmac' && $column !== 'token_hash') {
            throw new InvalidArgumentException('Unsupported CLI token column: ' . $column);
        }

        $user = tiny::db()->getOneQuery('
            SELECT u.*, c.id as token_id, c.name as token_name
            FROM users u
            LEFT JOIN cli_tokens c ON u.id = c.user_id
            WHERE c.' . $column . ' = ? AND c.expires_at > ?
        ', [$value, $now]);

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
