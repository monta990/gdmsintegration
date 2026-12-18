<?php

namespace GlpiPlugin\Gdmsintegration;

/**
 * GDMS Integration — \GlpiPlugin\Gdmsintegration\Config
 */
class Config extends BaseTM
{
    public static function getTable($classname = null): string
    {
        return 'glpi_plugin_gdmsintegration_configs';
    }


    public static function getTypeName($nb = 0): string
    {
        return __('GDMS Configuration', 'gdmsintegration');
    }

    /**
     * Ensure the plugin-owned request source exists as a native GLPI RequestType.
     * Request sources are global GLPI dropdown values, so the same GDMS entry is
     * reused by every configured entity.
     */
    public static function ensureGdmsRequestType(): int
    {
        if (!class_exists('RequestType')) {
            return 0;
        }

        $requestType = new \RequestType();
        if ($requestType->getFromDBByCrit(['name' => 'GDMS'])) {
            $id = (int) ($requestType->fields['id'] ?? 0);
            if ($id > 0) {
                // Do not overwrite an administrator's state on an existing
                // native request source. If it is inactive/non-ticket-visible,
                // it will simply not be used as the default until re-enabled.
                return $id;
            }
        }

        return (int) $requestType->add([
            'name'                  => 'GDMS',
            'is_active'             => 1,
            'is_ticketheader'      => 1,
            'is_itilfollowup'      => 1,
            'is_helpdesk_default'  => 0,
            'is_followup_default'  => 0,
            'is_mail_default'      => 0,
            'is_mailfollowup_default' => 0,
            'comment'              => 'Request source used by the GDMS Integration plugin.',
        ]);
    }

    /** Return active GLPI request sources usable on ticket headers. */
    public static function getRequestTypeOptions(int $entities_id = 0): array
    {
        if (!class_exists('RequestType')) {
            return [];
        }

        global $DB;
        if (!isset($DB)) {
            return [];
        }

        $rows = $DB->request([
            'SELECT' => ['id', 'name'],
            'FROM'   => \RequestType::getTable(),
            'WHERE'  => ['is_active' => 1, 'is_ticketheader' => 1],
            'ORDER'  => 'name',
        ]);

        $options = [];
        foreach ($rows as $row) {
            $id = (int) ($row['id'] ?? 0);
            $name = trim((string) ($row['name'] ?? ''));
            if ($id > 0 && $name !== '') {
                $options[] = ['id' => $id, 'label' => $name];
            }
        }

        return $options;
    }

    /** Validate a request source against GLPI's native ticket-header sources. */
    public static function validateRequestTypeId(int $request_type_id, int $entities_id = 0): int
    {
        if ($request_type_id <= 0 || !class_exists('RequestType')) {
            return 0;
        }

        global $DB;
        $row = $DB->request([
            'SELECT' => ['id'],
            'FROM'   => \RequestType::getTable(),
            'WHERE'  => ['id' => $request_type_id, 'is_active' => 1, 'is_ticketheader' => 1],
            'LIMIT'  => 1,
        ])->current();

        return !empty($row['id']) ? (int) $row['id'] : 0;
    }

    /**
     * Create/reuse GDMS and initialize new request-source settings without
     * overwriting a value that an administrator has already changed.
     */
    public static function ensureRequestTypeConfiguration(): void
    {
        $gdms_id = self::ensureGdmsRequestType();
        if ($gdms_id <= 0) {
            return;
        }

        $self = new self();
        foreach ($self->find() as $row) {
            $id = (int) ($row['id'] ?? 0);
            if ($id <= 0) {
                continue;
            }

            $current = (int) ($row['ticket_requesttype_id'] ?? 0);
            $default = (int) ($row['ticket_requesttype_default_id'] ?? 0);

            // First install/upgrade: initialize the new setting to GDMS.
            // Later upgrades only refresh it while it still matches the
            // previous plugin-managed default; a different value is a user choice.
            if ($current <= 0 || $default <= 0 || $current === $default) {
                $self->update([
                    'id' => $id,
                    'ticket_requesttype_id' => $gdms_id,
                    'ticket_requesttype_default_id' => $gdms_id,
                ]);
            }
        }
    }

    /** Determine whether an ITIL category is visible for the configured entity. */
    private static function isTicketCategoryVisibleForEntity(array $row, int $entities_id): bool
    {
        $category_entity = (int) ($row['entities_id'] ?? 0);
        if ($category_entity === $entities_id) {
            return true;
        }

        // Recursive categories assigned to an ancestor (including GLPI's global
        // entity 0) are inherited by the configured entity.
        if ((int) ($row['is_recursive'] ?? 0) === 1 && function_exists('getAncestorsOf')) {
            $ancestors = getAncestorsOf('glpi_entities', $entities_id);
            return in_array($category_entity, array_map('intval', $ancestors), true);
        }

        return false;
    }

    /** Return incident-visible ITIL categories available to an entity. */
    public static function getTicketCategoryOptions(int $entities_id): array
    {
        global $DB;

        if (!class_exists('ITILCategory') || !isset($DB)) {
            return [];
        }

        // Use the real ITIL category table. The configuration form can edit a
        // selected entity while GLPI's active entity may be different, so the
        // current-session entity restriction is not suitable here.
        $rows = $DB->request([
            'SELECT' => ['id', 'name', 'completename', 'entities_id', 'is_recursive', 'is_incident'],
            'FROM'   => \ITILCategory::getTable(),
            'WHERE'  => ['is_incident' => 1],
            'ORDER'  => 'completename',
        ]);

        $options = [];
        foreach ($rows as $row) {
            $id = (int) ($row['id'] ?? 0);
            if ($id <= 0 || !self::isTicketCategoryVisibleForEntity($row, $entities_id)) {
                continue;
            }

            $label = trim((string) ($row['completename'] ?? ''));
            if ($label === '') {
                $label = trim((string) ($row['name'] ?? ''));
            }
            if ($label !== '') {
                $options[] = ['id' => $id, 'label' => $label];
            }
        }

        return $options;
    }

    /** Validate an optional category against GLPI's real incident categories. */
    public static function validateTicketCategoryId(int $category_id, int $entities_id): int
    {
        if ($category_id <= 0 || !class_exists('ITILCategory')) {
            return 0;
        }

        global $DB;
        $row = $DB->request([
            'SELECT' => ['id', 'entities_id', 'is_recursive', 'is_incident'],
            'FROM'   => \ITILCategory::getTable(),
            'WHERE'  => ['id' => $category_id, 'is_incident' => 1],
            'LIMIT'  => 1,
        ])->current();

        return !empty($row['id']) && self::isTicketCategoryVisibleForEntity($row, $entities_id)
            ? (int) $row['id']
            : 0;
    }

    /**
     * Check the latest published stable plugin release on GitHub.
     *
     * Uses GitHub's public "latest release" endpoint. Results are cached in
     * the current GLPI session for 6 hours so the configuration page does not
     * contact GitHub on every request.
     */
    public static function getPluginUpdateInfo(): array
    {
        $current = defined('PLUGIN_GDMSINTEGRATION_VERSION')
            ? (string) PLUGIN_GDMSINTEGRATION_VERSION
            : '0.0.0';

        $empty = [
            'current_version'    => $current,
            'latest_version'     => null,
            'release_url'        => null,
            'checked_at'         => null,
            'last_success_at'    => null,
            'last_attempt_at'    => null,
            'update_available'   => false,
            'installed_is_newer' => false,
            'is_stale'           => false,
            'error'              => null,
        ];

        // Always return the installed version, even before GLPI starts a session.
        if (session_status() !== PHP_SESSION_ACTIVE) {
            return $empty;
        }

        $cacheKey = '_gdms_plugin_update_check';
        $successTtl = 21600; // 6 hours
        $defaultFailureRetry = 120; // 2 minutes
        $now = time();
        $cached = $_SESSION[$cacheKey] ?? null;

        $knownVersion = null;
        $knownReleaseUrl = null;
        $lastSuccessAt = 0;
        $lastAttemptAt = 0;
        $cachedError = null;

        if (is_array($cached)) {
            $candidateVersion = trim((string) ($cached['latest_version'] ?? ''));
            if (
                $candidateVersion !== ''
                && preg_match('/^\d+\.\d+\.\d+(?:[-+][0-9A-Za-z.-]+)?$/', $candidateVersion) === 1
            ) {
                $knownVersion = $candidateVersion;
            }

            $candidateUrl = (string) ($cached['release_url'] ?? '');
            if (
                filter_var($candidateUrl, FILTER_VALIDATE_URL)
                && strtolower((string) parse_url($candidateUrl, PHP_URL_SCHEME)) === 'https'
                && strtolower((string) parse_url($candidateUrl, PHP_URL_HOST)) === 'github.com'
            ) {
                $knownReleaseUrl = $candidateUrl;
            }

            $cachedError = isset($cached['error']) && is_string($cached['error']) && $cached['error'] !== ''
                ? $cached['error']
                : null;
            $lastSuccessAt = (int) ($cached['last_success_at'] ?? 0);
            if ($lastSuccessAt <= 0 && $cachedError === null) {
                // Backward compatibility with sessions created before last_success_at existed.
                $lastSuccessAt = (int) ($cached['checked_at'] ?? 0);
            }
            $lastAttemptAt = (int) ($cached['last_attempt_at'] ?? 0);
            if ($lastAttemptAt <= 0 && $cachedError !== null) {
                // Old failed checks stored the attempt time in checked_at and cached it for six hours.
                $lastAttemptAt = (int) ($cached['checked_at'] ?? 0);
            }
        }

        $buildResult = static function (
            ?string $latestVersion,
            ?string $releaseUrl,
            int $lastSuccessfulCheck,
            int $lastAttempt,
            ?string $error,
            bool $stale,
        ) use ($empty, $current): array {
            $result = array_merge($empty, [
                'latest_version'  => $latestVersion,
                'release_url'     => $releaseUrl,
                'checked_at'      => $lastSuccessfulCheck > 0 ? $lastSuccessfulCheck : null,
                'last_success_at' => $lastSuccessfulCheck > 0 ? $lastSuccessfulCheck : null,
                'last_attempt_at' => $lastAttempt > 0 ? $lastAttempt : null,
                'error'           => $error,
                'is_stale'        => $stale,
            ]);
            $result['update_available'] = $latestVersion !== null
                && version_compare($current, $latestVersion, '<');
            $result['installed_is_newer'] = $latestVersion !== null
                && version_compare($current, $latestVersion, '>');
            return $result;
        };

        // Failed checks are cached only for a short backoff, never for the six-hour success TTL.
        if ($cachedError !== null) {
            $retryAfter = (int) ($cached['retry_after'] ?? 0);
            if ($retryAfter <= 0 && $lastAttemptAt > 0) {
                $retrySeconds = preg_match('/^HTTP (?:403|429)$/', $cachedError) === 1
                    ? 300
                    : $defaultFailureRetry;
                $retryAfter = $lastAttemptAt + $retrySeconds;
            }

            if ($retryAfter > $now) {
                return $buildResult(
                    $knownVersion,
                    $knownReleaseUrl,
                    $lastSuccessAt,
                    $lastAttemptAt,
                    $cachedError,
                    $knownVersion !== null,
                );
            }
        } elseif (
            $knownVersion !== null
            && $lastSuccessAt > 0
            && ($now - $lastSuccessAt) < $successTtl
        ) {
            return $buildResult(
                $knownVersion,
                $knownReleaseUrl,
                $lastSuccessAt,
                $lastSuccessAt,
                null,
                false,
            );
        }

        $recordFailure = static function (string $error, int $retrySeconds) use (
            $cacheKey,
            $knownVersion,
            $knownReleaseUrl,
            $lastSuccessAt,
            $buildResult
        ): array {
            $attemptAt = time();
            $state = [
                'latest_version'  => $knownVersion,
                'release_url'     => $knownReleaseUrl,
                'checked_at'      => $lastSuccessAt > 0 ? $lastSuccessAt : null,
                'last_success_at' => $lastSuccessAt > 0 ? $lastSuccessAt : null,
                'last_attempt_at' => $attemptAt,
                'retry_after'     => $attemptAt + $retrySeconds,
                'error'           => $error,
            ];
            $_SESSION[$cacheKey] = $state;

            return $buildResult(
                $knownVersion,
                $knownReleaseUrl,
                $lastSuccessAt,
                $attemptAt,
                $error,
                $knownVersion !== null,
            );
        };

        $url = 'https://api.github.com/repos/monta990/gdmsintegration/releases/latest';
        $ch = curl_init($url);
        if ($ch === false) {
            return $recordFailure('cURL initialization failed', $defaultFailureRetry);
        }

        $configured = curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 3,
            CURLOPT_TIMEOUT => 5,
            CURLOPT_HTTPHEADER => [
                'Accept: application/vnd.github+json',
                'X-GitHub-Api-Version: 2026-03-10',
                'User-Agent: GLPI-GDMSIntegration/' . $current,
            ],
        ]);
        if (!$configured) {
            curl_close($ch);
            return $recordFailure('cURL request configuration failed', $defaultFailureRetry);
        }

        $body = curl_exec($ch);
        $http = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlError = curl_error($ch);
        curl_close($ch);

        if ($body === false || $http < 200 || $http >= 300) {
            if ($http > 0) {
                $error = 'HTTP ' . $http;
            } elseif ($curlError !== '') {
                $safeError = preg_replace('/[\x00-\x1F\x7F]+/', ' ', $curlError) ?? 'Network request failed';
                $error = substr(trim($safeError), 0, 160);
            } else {
                $error = 'Network request failed';
            }

            $retrySeconds = in_array($http, [403, 429], true) ? 300 : $defaultFailureRetry;
            return $recordFailure($error, $retrySeconds);
        }

        $data = json_decode((string) $body, true);
        if (!is_array($data) || !empty($data['draft']) || !empty($data['prerelease'])) {
            return $recordFailure('Invalid GitHub release response', $defaultFailureRetry);
        }

        $tag = trim((string) ($data['tag_name'] ?? ''));
        $latest = preg_replace('/^v/i', '', $tag);
        if (!is_string($latest) || $latest === '' || preg_match('/^\d+\.\d+\.\d+(?:[-+][0-9A-Za-z.-]+)?$/', $latest) !== 1) {
            return $recordFailure('Invalid GitHub release tag', $defaultFailureRetry);
        }

        $releaseUrl = (string) ($data['html_url'] ?? '');
        if (
            !filter_var($releaseUrl, FILTER_VALIDATE_URL)
            || strtolower((string) parse_url($releaseUrl, PHP_URL_SCHEME)) !== 'https'
            || strtolower((string) parse_url($releaseUrl, PHP_URL_HOST)) !== 'github.com'
        ) {
            $releaseUrl = null;
        }

        $checkedAt = time();
        $_SESSION[$cacheKey] = [
            'latest_version'  => $latest,
            'release_url'     => $releaseUrl,
            'checked_at'      => $checkedAt,
            'last_success_at' => $checkedAt,
            'last_attempt_at' => $checkedAt,
            'retry_after'     => 0,
            'error'           => null,
        ];

        return $buildResult($latest, $releaseUrl, $checkedAt, $checkedAt, null, false);
    }
    /**
     * Returns decrypted config array for the given entity, or [].
     */
    public static function getConfigByEntity(int $entities_id): array
    {
        $self  = new self();
        $found = $self->find(['entities_id' => $entities_id]);
        if (empty($found)) {
            return [];
        }
        $c = reset($found);
        if (!empty($c['client_secret'])) {
            $c['client_secret'] = Utils::decrypt($c['client_secret']);
        }
        if (!empty($c['password'])) {
            $c['password'] = Utils::decrypt($c['password']);
        }
        if (!empty($c['gdms_access_token'])) {
            $c['gdms_access_token'] = Utils::decrypt($c['gdms_access_token']);
        }
        if (!empty($c['gdms_refresh_token'])) {
            $c['gdms_refresh_token'] = Utils::decrypt($c['gdms_refresh_token']);
        }
        if (!empty($c['gwn_client_secret'])) {
            $c['gwn_client_secret'] = Utils::decrypt($c['gwn_client_secret']);
        }
        if (!empty($c['gwn_access_token'])) {
            $c['gwn_access_token'] = Utils::decrypt($c['gwn_access_token']);
        }
        return $c;
    }

    /**
     * Upsert config for an entity.
     * If client_secret is empty the existing stored secret is preserved.
     */
    public function saveConfig(array $input): bool
    {
        $existing = $this->find(['entities_id' => (int) $input['entities_id']]);
        $existing_row = !empty($existing) ? reset($existing) : [];

        // Configuration saves invalidate the persisted OAuth session. This prevents a
        // token issued for old credentials/region from surviving a credential change.
        $input['gdms_access_token'] = '';
        $input['gdms_refresh_token'] = '';
        $input['gdms_token_expires_at'] = 0;
        $input['gwn_access_token'] = '';
        $input['gwn_token_expires_at'] = 0;

        // Encrypt sensitive fields only when a new value is provided
        if (empty($input['client_secret'])) {
            unset($input['client_secret']);
        } else {
            $input['client_secret'] = Utils::encrypt($input['client_secret']);
        }
        if (empty($input['password'])) {
            unset($input['password']);
        } else {
            $input['password'] = Utils::encrypt($input['password']);
        }
        if (empty($input['gwn_client_secret'])) {
            unset($input['gwn_client_secret']);
        } else {
            $input['gwn_client_secret'] = Utils::encrypt($input['gwn_client_secret']);
        }

        // Set defaults for new fields if not provided
        if (!isset($input['chart_days']) || (int) $input['chart_days'] < 1) {
            $input['chart_days'] = 60;
        }
        $input['chart_days'] = min((int) $input['chart_days'], 365);

        // Visibility choices from the settings form use compare-and-set semantics:
        // an open form may be stale if another administrator changes a preference.
        // Keep those fields out of the main UPDATE and write each preference only
        // while its value still matches what the form originally displayed.
        $preference_compare_and_set = [];
        foreach (['show_topology', 'show_alerts'] as $preference) {
            $expected_key = '_expected_' . $preference;
            if (array_key_exists($preference, $input)) {
                $input[$preference] = (int) (bool) $input[$preference];
            }

            if (
                !empty($existing)
                && array_key_exists($expected_key, $input)
                && array_key_exists($preference, $input)
            ) {
                $expected = (int) (bool) $input[$expected_key];
                $value = (int) $input[$preference];

                // A checkbox that still has its loaded value is not an edit.
                // Do not write it back: another administrator may have changed
                // the stored choice while this form was open.
                if ($value !== $expected) {
                    $preference_compare_and_set[$preference] = [
                        'expected' => $expected,
                        'value' => $value,
                    ];
                }
                unset($input[$preference]);
            }

            // Never pass form-only concurrency metadata to CommonDBTM::add/update.
            unset($input[$expected_key]);
        }

        // Imports that omit either preference leave that database column untouched.
        // Explicit values in an imported JSON file remain intentional updates.
        $input['ticket_requester_id'] = (int) ($input['ticket_requester_id'] ?? 0);
        $input['wan_debounce_seconds'] = max(0, min(3600, (int) ($input['wan_debounce_seconds'] ?? 300)));
        $input['wan_tickets_enabled']  = isset($input['wan_tickets_enabled']) ? (int) (bool) $input['wan_tickets_enabled'] : 1;
        $input['gwn_alert_tickets_enabled'] = array_key_exists('gwn_alert_tickets_enabled', $input)
            ? (int) (bool) $input['gwn_alert_tickets_enabled']
            : (int) ($existing_row['gwn_alert_tickets_enabled'] ?? 1);
        $input['tickets_phone']  = isset($input['tickets_phone']) ? (int) (bool) $input['tickets_phone'] : 1;
        $input['tickets_router'] = isset($input['tickets_router']) ? (int) (bool) $input['tickets_router'] : 1;
        $input['tickets_switch'] = isset($input['tickets_switch']) ? (int) (bool) $input['tickets_switch'] : 1;
        $input['tickets_ap']     = isset($input['tickets_ap']) ? (int) (bool) $input['tickets_ap'] : 1;
        $input['tickets_pbx']    = isset($input['tickets_pbx']) ? (int) (bool) $input['tickets_pbx'] : 1;

        // Optional ticket categories: preserve existing values when importing older configs.
        $network_category = array_key_exists('ticket_category_network_id', $input)
            ? (int) $input['ticket_category_network_id']
            : (int) ($existing_row['ticket_category_network_id'] ?? 0);
        $telephony_category = array_key_exists('ticket_category_telephony_id', $input)
            ? (int) $input['ticket_category_telephony_id']
            : (int) ($existing_row['ticket_category_telephony_id'] ?? 0);
        $input['ticket_category_network_id'] = self::validateTicketCategoryId($network_category, (int) $input['entities_id']);
        $input['ticket_category_telephony_id'] = self::validateTicketCategoryId($telephony_category, (int) $input['entities_id']);

        $request_type_id = array_key_exists('ticket_requesttype_id', $input)
            ? (int) $input['ticket_requesttype_id']
            : (int) ($existing_row['ticket_requesttype_id'] ?? 0);
        $request_type_id = self::validateRequestTypeId($request_type_id, (int) $input['entities_id']);
        if ($request_type_id <= 0) {
            $request_type_id = self::ensureGdmsRequestType();
        }
        $previous_default = (int) ($existing_row['ticket_requesttype_default_id'] ?? 0);
        $input['ticket_requesttype_id'] = $request_type_id;
        $input['ticket_requesttype_default_id'] = $previous_default > 0 ? $previous_default : $request_type_id;

        $gdms_region = strtolower((string) ($input['gdms_region'] ?? 'us'));
        $input['gdms_region'] = in_array($gdms_region, ['us', 'eu'], true) ? $gdms_region : 'us';
        $input['history_retention_days'] = max(7, min(3650, (int) ($input['history_retention_days'] ?? 90)));
        $input['ip_version']     = in_array($input['ip_version'] ?? '', ['ipv4', 'ipv6'], true) ? $input['ip_version'] : 'ipv4';

        $input['date_mod'] = date('Y-m-d H:i:s');

        if (!empty($existing)) {
            $input['id'] = array_key_first($existing);
            $saved = false;

            if ($preference_compare_and_set === []) {
                $saved = (bool) $this->update($input);
            } else {
                global $DB;
                if (!isset($DB)) {
                    return false;
                }

                // The general configuration update and all preference CAS writes
                // must commit together. A stale checkbox aborts the complete save
                // instead of leaving credentials/ticket settings partially applied.
                $transaction_started = false;
                try {
                    $DB->beginTransaction();
                    $transaction_started = true;

                    $saved = (bool) $this->update($input);
                    if (!$saved) {
                        $DB->rollBack();
                        $transaction_started = false;
                        return false;
                    }

                    $table = $this->getTable();
                    foreach ($preference_compare_and_set as $field => $comparison) {
                        $updated = $DB->update(
                            $table,
                            [$field => $comparison['value']],
                            [
                                'id' => (int) $input['id'],
                                $field => $comparison['expected'],
                            ],
                        );

                        // GLPI 12+ renamed affectedRows() to getAffectedRows().
                        // Dispatch by core version to avoid deprecated API usage
                        // on GLPI 12+ while keeping this plugin compatible with GLPI 11.
                        $affected_rows_method = version_compare(GLPI_VERSION, '12.0.0', '>=')
                            ? 'getAffectedRows'
                            : 'affectedRows';
                        $affected_rows = (int) call_user_func([$DB, $affected_rows_method]);

                        // The target differs from the expected value, so a
                        // successful compare-and-set must affect exactly one row.
                        if (!$updated || $affected_rows !== 1) {
                            $DB->rollBack();
                            $transaction_started = false;
                            return false;
                        }
                    }

                    $DB->commit();
                    $transaction_started = false;
                } catch (\Throwable $exception) {
                    if ($transaction_started) {
                        try {
                            $DB->rollBack();
                        } catch (\Throwable $rollback_exception) {
                            // Preserve the original failure; the database logger
                            // records rollback failures in GLPI's DB layer.
                        }
                    }
                    \Toolbox::logInFile('gdmsintegration', 'Configuration transaction failed: ' . get_class($exception));
                    return false;
                }
            }

            if ($saved) {
                Utils::resetDebugCache();
            }
            return $saved;
        }

        $input['date_creation'] = date('Y-m-d H:i:s');
        $saved = (bool) $this->add($input);
        if ($saved) {
            Utils::resetDebugCache();
        }
        return $saved;
    }
}
