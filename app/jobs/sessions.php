<?php

/**
 * Scheduled maintenance for the sessions table.
 *
 * Phase 1 moved web sessions out of the cookie and into a table, which made
 * expiry enforceable -- getSession() will not resolve a row whose expires_at
 * has passed -- but nothing removed the rows afterwards. They are harmless
 * while they sit there, since an expired row cannot authenticate, but the table
 * grows by one row per login forever and the index grows with it.
 *
 * This deletes them. Daily is ample: sessions last TINY_COOKIE_TTL (30 days),
 * so the table's natural size is one row per active login per TTL, and
 * sessions_expires_at makes the sweep cheap whatever the backlog.
 *
 * Deliberately not opportunistic. Pruning inside setSession() or getSession()
 * would put a write on the login path, and on the request path, to save a
 * scheduled job that costs nothing.
 */

declare(strict_types=1);

class Sessions
{
    /**
     * Deletes every session whose expiry has passed
     *
     * @return string A one-line summary for the scheduler log
     */
    public function prune(): string
    {
        $now = date('Y-m-d H:i:s');

        // execute() returns the affected row count, or false if the statement
        // failed. Comparing against the same string format setSession() writes
        // keeps this consistent with getSession()'s own expiry check.
        $deleted = tiny::db()->execute('DELETE FROM sessions WHERE expires_at <= ?', [$now]);

        if ($deleted === false) {
            return 'Sessions/prune: DELETE failed';
        }

        return 'Sessions/prune: removed ' . (int) $deleted . ' expired session(s)';
    }
}
