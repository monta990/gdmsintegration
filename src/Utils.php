<?php

namespace GlpiPlugin\Gdmsintegration;

use Glpi\DBAL\QueryExpression;
use Glpi\RichText\RichText;

/**
 * GDMS Integration — \GlpiPlugin\Gdmsintegration\Utils
 *
 * Encryption uses \GLPIKey (sodium-based, GLPI 11 standard).
 * \Toolbox::encrypt/decrypt were removed in GLPI 11.
 *
 * Logging has two tiers:
 *   - MINIMAL  (default)  — sync/batch summaries, actual asset creates/updates, real
 *                            state changes, actionable firmware/PBX warnings and tickets.
 *                            Unchanged device matches/states are counted, not repeated.
 *   - VERBOSE  (debug on) — per-device matches, SIP/PBX paths and candidates, firmware
 *                            details, API URLs, request bodies and raw diagnostics. Enabled
 *                            by plugin Debug logging or GLPI global debug mode.
 *
 * The active `gdmsintegration.log` remains plain text and is written through GLPI's
 * Toolbox::logInFile so the native GLPI log viewer remains compatible.
 */
class Utils
{
    /** Plugin debug setting cached only for the current PHP request. */
    private static ?bool $pluginDebugEnabled = null;

    /**
     * Returns true when verbose logging should be written.
     * Verbose when plugin debug_logging is enabled or GLPI itself is in debug mode.
     *
     * The setting is deliberately not cached in $_SESSION: configuration changes
     * must take effect on the next request, even when the administrator keeps the
     * same browser session open.
     */
    public static function isDebug(): bool
    {
        if (isset($_SESSION['glpi_use_mode']) && (int) $_SESSION['glpi_use_mode'] === \Session::DEBUG_MODE) {
            return true;
        }

        if (self::$pluginDebugEnabled === null) {
            try {
                $row = Config::getConfigByEntity(0);
                self::$pluginDebugEnabled = !empty($row['debug_logging']);
            } catch (\Throwable $e) {
                self::$pluginDebugEnabled = false;
            }
        }

        return self::$pluginDebugEnabled ?? false;
    }

    /** Invalidate the request-local cache after a successful configuration save. */
    public static function resetDebugCache(): void
    {
        self::$pluginDebugEnabled = null;
        if (isset($_SESSION['_gdms_debug'])) {
            unset($_SESSION['_gdms_debug']);
        }
    }

    /**
     * Write a log entry.
     *
     * @param string $message  The message to log.
     * @param bool   $verbose  If true, only written when debug mode is active.
     *                         If false (default), always written.
     */
    public static function log(string $message, bool $verbose = false): void
    {
        if ($verbose && !self::isDebug()) {
            return;
        }
        // Redact tokens from URLs before writing to disk
        $safe = preg_replace('/([?&](?:access_token|refresh_token|token|Authorization|client_secret|secretKey|password)=)[^&\s"\']+/i', '$1[REDACTED]', $message);
        \Toolbox::logInFile('gdmsintegration', ($safe ?? $message) . PHP_EOL);
    }

    /**
     * Shorthand — write only in debug/verbose mode.
     */
    public static function debug(string $message): void
    {
        self::log($message, true);
    }

    /**
     * Escape plain text before placing it inside plugin-generated ticket HTML.
     * Dynamic GDMS/GLPI values are always treated as text, never as markup.
     */
    private static function escapeTicketText(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /**
     * Sanitize the final, plugin-controlled HTML using GLPI's rich-text sanitizer.
     * GLPI 11 and 12 both provide this API. The fallback fails closed if a future
     * or unsupported GLPI runtime does not expose it.
     */
    private static function sanitizeTicketHtml(string $html): string
    {
        if (class_exists(RichText::class)) {
            return RichText::getSafeHtml($html);
        }

        return htmlspecialchars($html, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /**
     * Build a consistent HTML body for automatically generated GDMS tickets.
     *
     * Rows must contain plain-text label/value pairs. All values are escaped,
     * the markup and inline styles are static, and the final HTML is sanitized
     * by GLPI before it is stored. Table markup and inline styling are deliberately
     * simple for GLPI's light/dark themes and HTML email clients.
     *
     * @param array<int, array{label:string, value:mixed}> $rows
     */
    public static function buildTicketHtml(
        string $heading,
        string $summary,
        array $rows,
        string $footer = '',
        string $reference = '',
    ): string {
        $html = '<div class="gdms-ticket-content" style="font-size:14px;line-height:1.5;">';

        if ($reference !== '') {
            $html .= '<p style="margin:0 0 8px 0;font-size:12px;">'
                . '<strong>' . self::escapeTicketText($reference) . '</strong>'
                . '</p>';
        }

        if ($heading !== '') {
            $html .= '<h3 style="margin:0 0 10px 0;font-size:16px;line-height:1.4;font-weight:600;">'
                . self::escapeTicketText($heading)
                . '</h3>';
        }

        if ($summary !== '') {
            $html .= '<p style="margin:0 0 14px 0;">'
                . nl2br(self::escapeTicketText($summary), false)
                . '</p>';
        }

        if ($rows !== []) {
            $borderStyle = 'border:1px solid #9aa4b2;padding:7px 9px;vertical-align:top;';
            $html .= '<table border="1" cellpadding="6" cellspacing="0" '
                . 'style="width:100%;border-collapse:collapse;margin:0 0 14px 0;">'
                . '<thead><tr>'
                . '<th scope="col" style="' . $borderStyle . 'text-align:left;font-weight:600;width:32%;">'
                . self::escapeTicketText(__('Field', 'gdmsintegration'))
                . '</th>'
                . '<th scope="col" style="' . $borderStyle . 'text-align:left;font-weight:600;">'
                . self::escapeTicketText(__('Value', 'gdmsintegration'))
                . '</th>'
                . '</tr></thead><tbody>';

            foreach ($rows as $row) {
                if (!is_array($row) || !array_key_exists('label', $row) || !array_key_exists('value', $row)) {
                    continue;
                }

                $label = is_scalar($row['label']) || $row['label'] === null
                    ? (string) ($row['label'] ?? '')
                    : '';
                $value = is_scalar($row['value']) || $row['value'] === null
                    ? (string) ($row['value'] ?? '')
                    : '';

                // Light striping is avoided deliberately: it has poor contrast in
                // some dark themes and is inconsistently supported by email clients.
                $html .= '<tr>'
                    . '<td style="' . $borderStyle . 'font-weight:600;">'
                    . self::escapeTicketText($label)
                    . '</td>'
                    . '<td style="' . $borderStyle . '">'
                    . nl2br(self::escapeTicketText($value), false)
                    . '</td>'
                    . '</tr>';
            }

            $html .= '</tbody></table>';
        }

        if ($footer !== '') {
            $html .= '<p style="margin:12px 0 0 0;font-size:12px;">'
                . self::escapeTicketText($footer)
                . '</p>';
        }

        $html .= '</div>';

        return self::sanitizeTicketHtml($html);
    }

    /**
     * Format an automatic ticket follow-up as safe HTML without interpreting
     * any part of the supplied message as markup.
     */
    public static function ticketHtmlNote(string $message): string
    {
        $html = '<p style="margin:0;font-size:14px;line-height:1.5;">'
            . nl2br(self::escapeTicketText($message), false)
            . '</p>';

        return self::sanitizeTicketHtml($html);
    }

    public static function encrypt(string $value): string
    {
        return (new \GLPIKey())->encrypt($value);
    }

    public static function decrypt(string $value): string
    {
        try {
            return (new \GLPIKey())->decrypt($value);
        } catch (\Throwable $e) {
            return $value;
        }
    }
    /** Structured severity helpers. Debug remains opt-in; warnings are always retained. */
    public static function warning(string $message): void
    {
        self::log('[WARNING] ' . $message);
    }

    /** Log an actual device status transition independently of debug settings. */
    public static function logDeviceStateChange(string $name, string $previous, string $current, string $mac): void
    {
        self::log(sprintf(
            'DEVICE STATE CHANGE %s — %s → %s (MAC:%s)',
            $name,
            $previous,
            $current,
            $mac,
        ));
    }

    /** Remove operational rows older than the configured retention window. */
    public static function cleanupOperationalHistory(int $entities_id, int $days): void
    {
        global $DB;
        $days = max(7, min(3650, $days));
        $cutoff = gmdate('Y-m-d H:i:s', time() - ($days * 86400));
        foreach (['glpi_plugin_gdmsintegration_client_history' => 'seen_at', 'glpi_plugin_gdmsintegration_action_log' => 'date'] as $table => $field) {
            try {
                $DB->delete($table, ['entities_id' => $entities_id, $field => ['<', $cutoff]]);
            } catch (\Throwable $e) {
                self::debug("Retention cleanup skipped for {$table}: " . $e->getMessage());
            }
        }
    }


    /**
     * Return the remaining seconds for a provider-wide cooldown.
     * The state is stored in the plugin lock table so web and cron workers on
     * different hosting nodes observe the same rate-limit window.
     *
     * @return int<0, max>
     * @phpstan-impure Other workers may extend the value between separate reads.
     */
    public static function getProviderCooldownRemaining(string $provider): int
    {
        global $DB;
        $provider = strtolower((string) preg_replace('/[^a-z0-9_-]/i', '', $provider));
        if ($provider === '') {
            return 0;
        }

        $name = 'gdmsinteg_cooldown_' . substr($provider, 0, 80);
        $table = 'glpi_plugin_gdmsintegration_locks';
        try {
            foreach ($DB->request(['FROM' => $table, 'WHERE' => ['lock_name' => $name]]) as $row) {
                $token = (string) ($row['lock_token'] ?? '');
                if (!preg_match('/^cooldown:(\d+)$/', $token, $match)) {
                    return 0;
                }
                // Readers must not delete expired rows: a concurrent writer may
                // be extending this exact row under the provider writer lock.
                return max(0, (int) $match[1] - time());
            }
        } catch (\Throwable $e) {
            self::debug('Provider cooldown lookup unavailable: ' . $e->getMessage());
        }
        return 0;
    }

    /**
     * Persist a provider-wide cooldown monotonically across PHP and cron workers.
     * A dedicated writer lock serializes the read/extend/write sequence, so a
     * shorter concurrent Retry-After can never reduce a longer cooldown.
     */
    public static function setProviderCooldown(string $provider, int $seconds): void
    {
        global $DB;
        $provider = strtolower((string) preg_replace('/[^a-z0-9_-]/i', '', $provider));
        if ($provider === '') {
            return;
        }

        $seconds = max(10, min(86400, $seconds));
        $name = 'gdmsinteg_cooldown_' . substr($provider, 0, 80);
        $writerLock = 'gdmsinteg_cooldown_writer_' . substr($provider, 0, 60);
        $writerToken = null;

        // Ordinary contention gets a short bounded wait. A database failure
        // is surfaced separately and must not be mistaken for a busy lock.
        for ($attempt = 0; $attempt < 30; $attempt++) {
            $lock = self::acquireLock($writerLock, 30);
            if (is_string($lock)) {
                $writerToken = $lock;
                break;
            }
            if ($lock === false) {
                self::debug('Provider cooldown writer lock failed because of a database error.');
                return;
            }
            usleep(10000);
        }
        if ($writerToken === null) {
            // The request-local cooldown already protects this process. Make a
            // best-effort monotonic extension for other workers without owning
            // the writer lock: the persistence path compares the current token
            // and never overwrites a later absolute expiry with an earlier one.
            try {
                self::persistProviderCooldownUntil($name, time() + $seconds);
            } catch (\Throwable $e) {
                self::debug('Provider cooldown extension during writer contention failed: ' . $e->getMessage());
            }
            return;
        }

        try {
            self::persistProviderCooldownUntil($name, time() + $seconds);
        } catch (\Throwable $e) {
            self::debug('Provider cooldown persistence unavailable: ' . $e->getMessage());
        } finally {
            self::releaseLock($writerLock, $writerToken);
        }
    }

    /**
     * Persist an absolute cooldown expiry without shortening a concurrent value.
     *
     * @param positive-int $requestedUntil
     */
    private static function persistProviderCooldownUntil(string $name, int $requestedUntil): void
    {
        global $DB;
        $table = 'glpi_plugin_gdmsintegration_locks';

        // The provider writer lock serializes normal writers. The bounded retry
        // also handles a row deleted/recreated by an external worker between
        // the read and conditional update.
        for ($attempt = 0; $attempt < 3; $attempt++) {
            $existingRow = null;
            foreach ($DB->request(['FROM' => $table, 'WHERE' => ['lock_name' => $name]]) as $row) {
                $existingRow = $row;
                break;
            }

            if (!is_array($existingRow)) {
                try {
                    $inserted = $DB->insert($table, [
                        'lock_name' => $name,
                        'lock_token' => 'cooldown:' . $requestedUntil,
                        'acquired_at' => gmdate('Y-m-d H:i:s'),
                    ]);
                } catch (\RuntimeException $insertError) {
                    // Another worker may have inserted the unique row after our read.
                    // Re-read on the next iteration and extend its absolute expiry.
                    $inserted = false;
                }
                if ($inserted !== false) {
                    foreach ($DB->request(['FROM' => $table, 'WHERE' => ['lock_name' => $name]]) as $row) {
                        if ((string) ($row['lock_token'] ?? '') === 'cooldown:' . $requestedUntil) {
                            return;
                        }
                    }
                }
                continue;
            }

            $existingToken = (string) ($existingRow['lock_token'] ?? '');
            $existingUntil = preg_match('/^cooldown:(\\d+)$/', $existingToken, $match) === 1
                ? (int) $match[1]
                : 0;
            if ($existingUntil >= $requestedUntil) {
                return;
            }

            $updated = $DB->update($table, [
                'lock_token' => 'cooldown:' . $requestedUntil,
                'acquired_at' => gmdate('Y-m-d H:i:s'),
            ], [
                'lock_name' => $name,
                'lock_token' => $existingToken,
            ]);
            if ($updated !== false) {
                foreach ($DB->request(['FROM' => $table, 'WHERE' => ['lock_name' => $name]]) as $row) {
                    $token = (string) ($row['lock_token'] ?? '');
                    if (preg_match('/^cooldown:(\\d+)$/', $token, $match) === 1 && (int) $match[1] >= $requestedUntil) {
                        return;
                    }
                }
            }
        }

        // Confirm whether a concurrent writer already persisted an equal or
        // later expiry before reporting failure.
        foreach ($DB->request(['FROM' => $table, 'WHERE' => ['lock_name' => $name]]) as $row) {
            $token = (string) ($row['lock_token'] ?? '');
            if (preg_match('/^cooldown:(\\d+)$/', $token, $match) === 1 && (int) $match[1] >= $requestedUntil) {
                return;
            }
        }

        throw new \RuntimeException('Provider cooldown could not be inserted or extended.');
    }

    /**
     * Read lock timestamps as Unix epochs so MySQL session time zones cannot
     * change the instant interpreted by PHP.
     *
     * @return iterable<array<string, mixed>>
     */
    private static function requestLockRows(string $table, string $name): iterable
    {
        global $DB;

        return $DB->request([
            'FIELDS' => [
                'lock_token',
                new QueryExpression('UNIX_TIMESTAMP(`acquired_at`)', 'acquired_at_epoch'),
            ],
            'FROM' => $table,
            'WHERE' => ['lock_name' => $name],
        ]);
    }

    /**
     * Acquire a short-lived application lock using GLPI's DB abstraction.
     *
     * @return string|null|false Token on success, null on contention, false on DB error.
     */
    public static function acquireLock(string $name, int $ttl = 900): string|false|null
    {
        global $DB;
        $name = substr($name, 0, 190);
        $token = bin2hex(random_bytes(16));
        $now = time();
        $staleTimestamp = $now - max(30, $ttl);
        $table = 'glpi_plugin_gdmsintegration_locks';

        // lock_name is unique, so reading the first row is sufficient.
        $readLockRow = static function () use ($table, $name): ?array {
            foreach (self::requestLockRows($table, $name) as $row) {
                return $row;
            }

            return null;
        };

        // Recover a transient preflight SELECT failure. An empty retry means
        // the lock is free, not that acquisition should be abandoned.
        try {
            $existingRow = $readLockRow();
        } catch (\Throwable $lookupError) {
            try {
                $existingRow = $readLockRow();
            } catch (\Throwable $retryError) {
                self::debug('Lock lookup failed twice for ' . $name . ': ' . $retryError->getMessage());

                return false;
            }
        }

        if ($existingRow !== null) {
            if ((string) ($existingRow['lock_token'] ?? '') === $token) {
                return $token;
            }

            $existingAt = (int) ($existingRow['acquired_at_epoch'] ?? 0);
            if ($existingAt >= $staleTimestamp) {
                return null;
            }

            $existingToken = (string) ($existingRow['lock_token'] ?? '');
            if ($existingToken !== '') {
                self::releaseLock($name, $existingToken);
            }
        }

        try {
            $DB->insert($table, [
                'lock_name' => $name,
                'lock_token' => $token,
                'acquired_at' => new QueryExpression('FROM_UNIXTIME(' . $now . ')'),
            ]);
        } catch (\Throwable $insertError) {
            // INSERT may have committed although the DB layer reported an error.
            try {
                $existingRow = $readLockRow();
            } catch (\Throwable $verifyError) {
                self::releaseLock($name, $token);
                self::debug('Lock insert and ownership lookup failed for ' . $name . ': ' . $insertError->getMessage());

                return false;
            }

            if ($existingRow !== null && (string) ($existingRow['lock_token'] ?? '') === $token) {
                return $token;
            }

            if ($existingRow !== null && (int) ($existingRow['acquired_at_epoch'] ?? 0) >= $staleTimestamp) {
                return null;
            }

            self::releaseLock($name, $token);
            self::debug('Lock insert failed for ' . $name . ': ' . $insertError->getMessage());

            return false;
        }

        // Verify the exact token after INSERT. Retry one transient verification
        // failure before removing our own reservation.
        try {
            $existingRow = $readLockRow();
        } catch (\Throwable $verifyError) {
            try {
                $existingRow = $readLockRow();
            } catch (\Throwable $retryError) {
                self::releaseLock($name, $token);
                self::debug('Lock ownership could not be verified for ' . $name . ': ' . $retryError->getMessage());

                return false;
            }
        }

        if ($existingRow !== null && (string) ($existingRow['lock_token'] ?? '') === $token) {
            return $token;
        }

        self::releaseLock($name, $token);
        if ($existingRow !== null && (int) ($existingRow['acquired_at_epoch'] ?? 0) >= $staleTimestamp) {
            return null;
        }

        self::debug('Lock acquisition could not be confirmed for ' . $name);

        return false;
    }

    /**
     * Acquire a lock whose expiration is fixed by its original reservation.
     * For this lock type, acquired_at stores the absolute expiry; later callers
     * therefore cannot extend or shorten it by supplying a different TTL.
     */
    public static function acquireLockUntil(string $name, int $expiresAt, int $legacyTtl = 900): string|false|null
    {
        global $DB;
        $name = substr($name, 0, 190);
        $now = time();
        if ($expiresAt <= $now) {
            return false;
        }
        $table = 'glpi_plugin_gdmsintegration_locks';
        $legacyStaleTimestamp = $now - max(30, $legacyTtl);
        $token = '';

        $isActive = static function (array $row) use ($legacyStaleTimestamp): bool {
            $acquiredAt = (int) ($row['acquired_at_epoch'] ?? 0);
            if ($acquiredAt <= 0) {
                return false;
            }
            // Marked rows store an absolute expiry, including after that expiry
            // has passed. Never reinterpret an expired reservation as a legacy TTL.
            if (str_starts_with((string) ($row['lock_token'] ?? ''), 'exp:')) {
                return $acquiredAt > time();
            }
            // Unmarked rows are legacy locks whose acquired_at is their creation time.
            return $acquiredAt >= $legacyStaleTimestamp;
        };

        try {
            foreach (self::requestLockRows($table, $name) as $row) {
                if ($isActive($row)) {
                    return null;
                }
                $existingToken = (string) ($row['lock_token'] ?? '');
                $deleted = $DB->delete($table, ['lock_name' => $name, 'lock_token' => $existingToken]);
                if ($deleted === false) {
                    $currentRow = null;
                    foreach (self::requestLockRows($table, $name) as $current) {
                        $currentRow = $current;
                        break;
                    }
                    if (is_array($currentRow)) {
                        return $isActive($currentRow) ? null : false;
                    }
                }
            }

            // FROM_UNIXTIME converts the epoch within MySQL's active session
            // time zone before it is stored as TIMESTAMP.
            $token = 'exp:' . bin2hex(random_bytes(14));
            $DB->insert($table, [
                'lock_name' => $name,
                'lock_token' => $token,
                'acquired_at' => new QueryExpression('FROM_UNIXTIME(' . $expiresAt . ')'),
            ]);
            foreach (self::requestLockRows($table, $name) as $row) {
                if ((string) ($row['lock_token'] ?? '') === $token) {
                    return $token;
                }
                if ($isActive($row)) {
                    return null;
                }
                self::releaseLock($name, $token);
                return false;
            }
            self::releaseLock($name, $token);
            return false;
        } catch (\Throwable $e) {
            try {
                foreach (self::requestLockRows($table, $name) as $row) {
                    if ((string) ($row['lock_token'] ?? '') === $token) {
                        return $token;
                    }
                    if ($isActive($row)) {
                        return null;
                    }
                    if ($token !== '') {
                        self::releaseLock($name, $token);
                    }
                    return false;
                }
            } catch (\Throwable $lookupError) {
                // The INSERT may have committed before the lookup failed. The
                // token predicate makes this cleanup safe against other owners.
                if ($token !== '') {
                    self::releaseLock($name, $token);
                }
                self::debug('Expiring lock acquisition failed and lock state could not be checked: ' . $e->getMessage());
                return false;
            }
            if ($token !== '') {
                self::releaseLock($name, $token);
            }
            self::debug('Expiring lock acquisition failed: ' . $e->getMessage());
            return false;
        }
    }

    public static function releaseLock(string $name, string $token): void
    {
        global $DB;
        try {
            $DB->delete('glpi_plugin_gdmsintegration_locks', [
                'lock_name' => substr($name, 0, 190),
                'lock_token' => $token,
            ]);
        } catch (\Throwable $e) {
            self::debug('Lock release skipped: ' . $e->getMessage());
        }
    }
}
