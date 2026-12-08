<?php

namespace App\Support;

use Illuminate\Support\Facades\Crypt;

/**
 * Resolve the CGID cookie into a connection name that actually exists in
 * config('database.connections').
 *
 * The cookie is Crypt::encryptString($connection) (LoginController). Anything
 * else - a stale payload from an older build (e.g. "<hash>|connect_jos_service"),
 * an old company name, a bare database name - used to reach DB::connection()
 * and throw InvalidArgumentException. Unresolvable values now return null so
 * the caller can fall back to its own sentinel.
 *
 * Only the decrypted payload is considered: accepting the raw cookie value
 * would let a client name any configured connection in plaintext.
 */
class CompanyConnection
{
    public static function resolve(?string $rawCookie): ?string
    {
        $raw = (string) $rawCookie;

        if ($raw === '' || $raw === '-') {
            return null;
        }

        try {
            $decrypted = Crypt::decryptString($raw);
        } catch (\Throwable $e) {
            return null;
        }

        $connections = config('database.connections');
        if (!is_array($connections)) {
            return null;
        }

        // legacy payloads joined a hash and the connection with a pipe
        foreach (explode('|', $decrypted) as $candidate) {
            if ($candidate !== '' && array_key_exists($candidate, $connections)) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * Validate a connection name that arrived in the REQUEST BODY/QUERY.
     *
     * A client may name a company group (dashboard approval dialogs, transfer
     * screens, "import from another company"), but only one that exists in
     * config('database.connections'). Anything else - a branch code ("101"),
     * an alias ("retail"), a raw database name, a pipe-joined legacy payload -
     * used to reach Model::on()/DB::connection() and throw
     * InvalidArgumentException("Database connection [X] not configured") after
     * the log had already been written to. Unresolvable names now abort 406
     * before any query runs, so no partial write and no exception line.
     *
     * An empty/absent value is not a client-supplied name: the caller's own
     * fallback applies (see $fallback), which keeps every existing
     * "present ? request : active connection" call site behaving as before.
     *
     * Deliberately does NOT require a COMPANY_GROUP_ACCESSES row: this gate
     * only closes the unhandled-exception class. Whether a user may act on a
     * CG they have no access row for is an authorization question that needs
     * its own audit across these flows.
     */
    public static function conn($value, ?string $fallback = null): ?string
    {
        if (!is_string($value) || $value === '') {
            return $fallback;
        }

        $connections = config('database.connections');

        if (!is_array($connections) || !array_key_exists($value, $connections)) {
            abort(406, 'Unknown database connection.');
        }

        return $value;
    }
}
