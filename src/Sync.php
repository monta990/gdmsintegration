<?php

namespace GlpiPlugin\Gdmsintegration;

use Glpi\DBAL\QueryExpression;
use Glpi\DBAL\QueryFunction;
use GlpiPlugin\Gdmsintegration\Service\AccessService;

/**
 * GDMS Integration — \GlpiPlugin\Gdmsintegration\Sync
 *
 * Handles synchronization of two GDMS device families into GLPI:
 *   1. Networking  (GWN series) → NetworkEquipment
 *   2. UC/VoIP     (GRP/GXP/GXV/WP/HT phones, UCM/GCC PBX)
 *        → \Phone            if device is a phone/endpoint
 *        → \NetworkEquipment if device is a PBX/appliance
 *        → Respects the itemtype the user already chose in GLPI
 *
 * Fields written (same for every itemtype):
 *   uuid   ← MAC address from GDMS
 *   serial ← serial number (sn / serial_number / serial) from GDMS
 *   name   ← device_name set in GDMS portal, fallback to model string
 *   <model_id_field> ← matched against existing GLPI models (never creates new)
 *   comment ← "GDMS:Online" / "GDMS:Offline"
 */
class Sync extends \CommonGLPI
{
    /** Do not create new incidents for old alert history when the plugin first sees it. */
    private const GWN_ALERT_TICKET_MAX_AGE_DAYS = 7;
    /** SIP account configuration is relatively static; refresh at most every six hours. */
    private const GDMS_SIP_ACCOUNT_CACHE_TTL = 21600;

    // -----------------------------------------------------------------------
    // GLPI Cron entry point — cronSyncDevices
    // -----------------------------------------------------------------------
    public static function cronSyncDevices(\CronTask $task): int
    {
        global $DB;

        // Only visit entities that have a GDMS configuration row.
        $entityIds = [];
        foreach ($DB->request([
            'SELECT' => ['entities_id'],
            'FROM'   => Config::getTable(),
        ]) as $row) {
            $entity_id = (int) ($row['entities_id'] ?? 0);
            if ($entity_id >= 0) {
                $entityIds[$entity_id] = true;
            }
        }

        $total = 0;
        $hasPartialFailures = false;
        $firstException = null;
        foreach (array_keys($entityIds) as $entities_id) {
            $entityPartial = false;
            try {
                $total += max(0, self::syncEntity((int) $entities_id, null, $entityPartial));
                if ($entityPartial) {
                    $hasPartialFailures = true;
                    Utils::warning(
                        sprintf('Cron synchronization was partial for entity %d.', (int) $entities_id),
                    );
                }
            } catch (\Throwable $e) {
                // One broken entity must not prevent independent entities syncing.
                // Mark the run partial so GLPI records the outcome and the next cycle retries.
                $hasPartialFailures = true;
                $firstException ??= $e;
                Utils::warning(sprintf(
                    'Cron synchronization failed for entity %d (%s): %s',
                    (int) $entities_id,
                    get_class($e),
                    $e->getMessage(),
                ));
            }
        }

        $task->addVolume($total);
        if ($firstException !== null) {
            Utils::warning(sprintf(
                'GDMS cron encountered an exception after processing %d device(s); GLPI will record the task as failed.',
                $total,
            ));
            // Let GLPI record exception details and apply its normal repeated-error policy,
            // but only after other independently configured entities had a chance to sync.
            throw $firstException;
        }

        Utils::log(sprintf(
            'GDMS Sync %s — %d device(s) processed',
            $hasPartialFailures ? 'completed with partial failures' : 'completed',
            $total,
        ));

        // GLPI interprets -1 as partial processing, 0 as no work, and >0 as success.
        // A provider outage should not put this task into GLPI's repeated-error state.
        if ($hasPartialFailures) {
            return -1;
        }
        return ($total > 0) ? 1 : 0;
    }

    public static function cronInfo(string $name): array
    {
        return match ($name) {
            'SyncDevices', 'syncDevices' => [
                'description' => __('Synchronize GDMS cloud devices with GLPI', 'gdmsintegration'),
            ],
            default => [],
        };
    }

    // -----------------------------------------------------------------------
    // Per-entity sync — called from cron
    // -----------------------------------------------------------------------
    public static function syncEntity(
        int $entities_id,
        ?string $source = null,
        ?bool &$partial = null,
        ?bool &$skipped = null,
        ?bool &$lockFailed = null,
    ): int {
        global $DB;
        $partial = false;
        $skipped = false;
        $lockFailed = false;
        $config = Config::getConfigByEntity($entities_id);
        $hasGwn  = !empty($config['gwn_client_id']) && !empty($config['gwn_client_secret']);
        $hasGdms = !empty($config['client_id']) && !empty($config['client_secret'])
                   && !empty($config['username']) && !empty($config['password']);
        $gwnConfigured = !empty($config['gwn_client_id']) || !empty($config['gwn_client_secret']);
        $gdmsConfigured = !empty($config['client_id']) || !empty($config['client_secret'])
                          || !empty($config['username']) || !empty($config['password']);
        if (!$hasGwn && !$hasGdms) {
            if ($gwnConfigured || $gdmsConfigured) {
                $partial = true;
                Utils::warning(
                    "Synchronization skipped for entity {$entities_id}: incomplete GDMS/GWN credentials.",
                );
            }
            return 0;
        }

        // One synchronization per entity at a time. Prevents cron/button/auto-refresh races.
        $syncLock = 'gdmsinteg_sync_' . $entities_id;
        $syncToken = Utils::acquireLock($syncLock, 900);
        if ($syncToken === null) {
            $skipped = true;
            Utils::warning("Sync skipped — another synchronization is already running for entity {$entities_id}");
            return 0;
        }
        if ($syncToken === false) {
            $partial = true;
            $lockFailed = true;
            Utils::warning("Sync could not start for entity {$entities_id}: database lock acquisition failed.");
            return 0;
        }

        try {
            $syncStarted = microtime(true);
            $total = 0;
            $ts    = gmdate('Y-m-d H:i:s');

            // Identify caller without coupling synchronization logic to HTTP superglobals.
            if (defined('GLPI_CRON') || php_sapi_name() === 'cli') {
                $caller = 'cron';
            } elseif ($source === 'button') {
                $caller = 'ajax-button';
            } elseif ($source === 'auto-refresh') {
                $caller = 'auto-refresh';
            } elseif ($source === 'initial-load') {
                $caller = 'dashboard-initial-load';
            } elseif ($source !== null && $source !== '') {
                $caller = $source;
            } else {
                $caller = 'system';
            }
            Utils::log("[{$ts}] syncEntity called — source={$caller} entity={$entities_id}");

            $seen_macs = []; // Collect all MACs returned by API this cycle
            // Track whether each configured API succeeded — if any fails we must NOT run
            // markRemovedDevicesOffline, because an empty $seen_macs would cause all stored
            // device state records to be deleted, triggering ghost WAN tickets on the next sync.
            $gwn_api_ok  = !$gwnConfigured; // Unconfigured providers do not make a run partial.
            $gdms_api_ok = !$gdmsConfigured;

            // ── GWN API (networking: APs, Switches, Routers) ──────────────────
            if (!empty($config['gwn_client_id']) && !empty($config['gwn_client_secret'])) {
                $gwn_api_ok = false; // will be set true only on success
                Utils::log("[{$ts}] GWN sync start — entity {$entities_id}");

                $gwnToken = API::gwnGetToken($config);
                if ($gwnToken !== false) {
                    Utils::log("[{$ts}] GWN token obtained OK — API ID: {$config['gwn_client_id']}");
                    $config['gwn_access_token'] = $gwnToken;
                    $gwn_list_complete = false;
                    $gwnDevices = API::gwnGetDevices($config, $gwn_list_complete);
                    if ($gwnDevices === false) {
                        // network/list API call failed — treat same as token failure
                        Utils::log("[{$ts}] GWN ERROR — network list failed for entity {$entities_id}");
                    } else {
                        $gwnCount   = count($gwnDevices);
                        $gwn_api_ok = $gwn_list_complete; // only a complete list is authoritative for removal detection
                        Utils::log("[{$ts}] GWN API returned {$gwnCount} device(s)");
                        if (!$gwn_list_complete) {
                            Utils::log("[{$ts}] GWN list incomplete — returned devices will be updated, but removal detection is disabled for this cycle.");
                        }

                        // Inject firmware_latest — all networks fetched in parallel via curl_multi.
                        if (!empty($gwnDevices)) {
                            $net_ids   = array_unique(array_filter(array_column($gwnDevices, 'networkId')));
                            $firmwareStarted = microtime(true);
                            $fw_by_net = API::gwnGetFirmwareVersionsBatch($config, array_map('intval', $net_ids));
                            Utils::log(sprintf(
                                'GWN firmware batch — entity=%d networks=%d duration_ms=%d',
                                $entities_id,
                                count($net_ids),
                                (int) round((microtime(true) - $firmwareStarted) * 1000),
                            ));
                            $fw_errors = API::gwnGetLastFirmwareErrors();
                            $fw_explicit_stable_by_mac = [];
                            foreach ($fw_by_net as $fwList) {
                                foreach ($fwList as $fw) {
                                    $fmac = strtolower(preg_replace('/[^0-9a-f]/i', '', (string) ($fw['mac'] ?? '')) ?? '');
                                    $explicitStable = trim((string) ($fw['stableVersion'] ?? ''));
                                    if ($fmac !== '' && $explicitStable !== '') {
                                        $fw_explicit_stable_by_mac[$fmac] = $explicitStable;
                                    }
                                }
                            }

                            // The vendor's General Firmware column is authoritative for
                            // stable GWN firmware. A cloud response with an unlabeled numeric
                            // version may actually be a beta (for example GWN7001 1.0.11.63).
                            $firmware_catalog = API::scrapeFirmwareCatalog();
                            foreach ($gwnDevices as &$gdev) {
                                $dmac = strtolower(preg_replace('/[^0-9a-f]/i', '', (string) ($gdev['mac'] ?? '')) ?? '');
                                $nid = (int) ($gdev['networkId'] ?? $gdev['network_id'] ?? 0);
                                if (isset($fw_errors[$nid])) {
                                    // Preserve the last known firmware_latest when GWN could not
                                    // authoritatively answer upgrade/version for this network.
                                    $gdev['_preserve_firmware_latest'] = true;
                                    continue;
                                }

                                $model = trim((string) ($gdev['deviceType'] ?? $gdev['apType'] ?? $gdev['model'] ?? ''));
                                $catalogEntry = API::findFirmwareCatalogEntry($firmware_catalog, $model);
                                $gwnStable = trim((string) ($catalogEntry['official'] ?? ''));

                                // If the public catalog has no row for the model, accept only
                                // a version that GWN itself explicitly labels stable/official.
                                if ($gwnStable === '' && $dmac !== '') {
                                    $gwnStable = trim((string) ($fw_explicit_stable_by_mac[$dmac] ?? ''));
                                }

                                if ($gwnStable === '' || preg_match('/^\d+(?:\.\d+){2,3}$/', $gwnStable) !== 1) {
                                    // Do not fall back to the installed version or an unclassified
                                    // cloud candidate: preserve the previous verified baseline.
                                    $gdev['_preserve_firmware_latest'] = true;
                                    Utils::debug(
                                        'GWN stable firmware not verified for ' . ($model !== '' ? $model : $dmac)
                                        . '; retaining the last known verified firmware baseline.',
                                    );
                                    continue;
                                }

                                $gdev['firmware_latest'] = $gwnStable;
                            }
                            unset($gdev);
                        }

                        // Cloud alerts remain visible in the dashboard regardless of ticketing preference.
                        // Automatic tickets are controlled separately from offline/WAN incident tickets.
                        if (!empty($net_ids) && (int) ($config['gwn_alert_tickets_enabled'] ?? 1) === 1) {
                            $alertsStarted = microtime(true);
                            self::syncGwnAlertTickets($config, $entities_id, array_map('intval', $net_ids));
                            Utils::log(sprintf(
                                'GWN alert stage — entity=%d networks=%d duration_ms=%d',
                                $entities_id,
                                count($net_ids),
                                (int) round((microtime(true) - $alertsStarted) * 1000),
                            ));
                        }

                        $synced = self::syncDeviceList($gwnDevices, $entities_id, $seen_macs);
                        Utils::log("[{$ts}] GWN sync complete — {$synced} device(s) processed");
                        $total += $synced;
                    }
                } else {
                    Utils::log("[{$ts}] GWN ERROR — could not obtain token for entity {$entities_id}. Check gwn_client_id and gwn_client_secret.");
                }
            } else {
                Utils::log("[{$ts}] GWN skipped — " . ($gwnConfigured ? "incomplete credentials" : "no credentials configured") . " for entity {$entities_id}");
            }

            // ── GDMS API (UC/VoIP devices: phones, UCM, GCC) ──────────────────
            if (!empty($config['client_id']) && !empty($config['client_secret'])
                && !empty($config['username']) && !empty($config['password'])) {
                $gdms_api_ok = false; // will be set true only on success
                Utils::log("[{$ts}] GDMS sync start — entity {$entities_id} — user: {$config['username']}");

                $gdmsToken = API::gdmsGetToken($config);
                if ($gdmsToken !== false) {
                    Utils::log("[{$ts}] GDMS token obtained OK — username: {$config['username']} | API ID: {$config['client_id']} | expires in: {$gdmsToken['expires_in']}s");
                    $config['access_token'] = $gdmsToken['access_token'];
                    $gdms_list_complete = false;
                    $gdmsActiveToken = (string) ($config['access_token'] ?? '');
                    $gdmsDevices = API::gdmsGetDevices($config, $gdms_list_complete, $gdmsActiveToken);
                    if ($gdmsActiveToken !== '') {
                        $config['access_token'] = $gdmsActiveToken;
                    }
                    $gdmsCount = count($gdmsDevices);
                    if (!$gdms_list_complete && $gdmsCount === 0) {
                        Utils::warning("[{$ts}] GDMS device inventory unavailable — API returned no usable list; existing inventory was preserved.");
                    } else {
                        Utils::log("[{$ts}] GDMS API returned {$gdmsCount} device(s)");
                    }

                    // Query the documented per-device SIP account configuration and
                    // registration-status endpoints. Cache the redacted snapshot for
                    // six hours so a normal sync does not create dozens of extra calls.
                    $sipStageStarted = microtime(true);
                    $sipReader = new Device();
                    Device::primeCache($entities_id);
                    $sipQueried = 0;
                    $sipCacheHits = 0;
                    $sipInfoFailures = 0;
                    $sipStatusFailures = 0;
                    $pendingSipMacs = [];
                    $previousSipSnapshots = [];
                    foreach ($gdmsDevices as &$gdmsDevice) {
                        $deviceModel = (string) ($gdmsDevice['deviceType'] ?? $gdmsDevice['model'] ?? $gdmsDevice['type'] ?? '');
                        if (API::getDeviceCategory($deviceModel) !== 'phone') {
                            continue;
                        }
                        $deviceMac = strtoupper(trim((string) ($gdmsDevice['mac'] ?? '')));
                        if ($deviceMac === '') {
                            continue;
                        }

                        $cachedSip = $sipReader->getSipAccountSnapshot($deviceMac, $entities_id);
                        $checkedTimestamp = $cachedSip['checked_at'] !== '' ? strtotime($cachedSip['checked_at'] . ' UTC') : false;
                        $storedSnapshot = $cachedSip['json'] !== '' ? json_decode($cachedSip['json'], true) : null;
                        if (is_array($storedSnapshot)) {
                            // Keep partial endpoint results available to the next API
                            // attempt even when no complete check timestamp exists.
                            $previousSipSnapshots[$deviceMac] = $storedSnapshot;
                        }
                        if ($checkedTimestamp !== false && is_array($storedSnapshot)) {
                            $cacheTtl = !empty($storedSnapshot['info_ok']) && !empty($storedSnapshot['status_ok'])
                                ? self::GDMS_SIP_ACCOUNT_CACHE_TTL
                                : 900;
                            if ((time() - $checkedTimestamp) >= $cacheTtl) {
                                $storedSnapshot = null;
                            }
                            if (is_array($storedSnapshot)) {
                                $gdmsDevice['_gdms_sip_account_snapshot'] = $storedSnapshot;
                                $gdmsDevice['_gdms_sip_account_summary'] = API::gdmsSummarizeSipSnapshot($storedSnapshot);
                                $sipCacheHits++;
                                Utils::debug(sprintf(
                                    'GDMS SIP account cache: device=%s mac=%s age_seconds=%d accounts=%d',
                                    (string) ($gdmsDevice['deviceName'] ?? $gdmsDevice['name'] ?? $deviceModel),
                                    $deviceMac,
                                    max(0, time() - $checkedTimestamp),
                                    (int) ($gdmsDevice['_gdms_sip_account_summary']['account_count'] ?? 0),
                                ));
                                continue;
                            }
                        }
                        $pendingSipMacs[] = $deviceMac;
                    }
                    unset($gdmsDevice);

                    // Two API operations per phone are now queued into a bounded
                    // cURL-multi pool instead of awaiting 56 serial HTTP requests.
                    $sipSnapshots = API::gdmsGetDeviceSipSnapshots($config, $pendingSipMacs, 4, $previousSipSnapshots);
                    $sipQueried = count($pendingSipMacs);
                    foreach ($gdmsDevices as &$gdmsDevice) {
                        $deviceModel = (string) ($gdmsDevice['deviceType'] ?? $gdmsDevice['model'] ?? $gdmsDevice['type'] ?? '');
                        if (API::getDeviceCategory($deviceModel) !== 'phone') {
                            continue;
                        }
                        $deviceMac = strtoupper(trim((string) ($gdmsDevice['mac'] ?? '')));
                        if ($deviceMac === '') {
                            continue;
                        }
                        if (!isset($sipSnapshots[$deviceMac])) {
                            $gdmsDevice = self::attachRetainedEmptySipSnapshot($gdmsDevice, $deviceMac, $previousSipSnapshots);
                            continue;
                        }
                        $snapshot = $sipSnapshots[$deviceMac];
                        $snapshotJson = json_encode($snapshot, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
                        if (is_string($snapshotJson)) {
                            $gdmsDevice['_gdms_sip_account_json'] = $snapshotJson;
                            $gdmsDevice['_gdms_sip_account_checked_at'] = trim((string) ($snapshot['checked_at'] ?? '')) !== ''
                                ? (string) $snapshot['checked_at']
                                : null;
                            $gdmsDevice['_gdms_sip_account_snapshot'] = $snapshot;
                            $gdmsDevice['_gdms_sip_account_summary'] = API::gdmsSummarizeSipSnapshot($snapshot);
                        }
                        if (empty($snapshot['info_ok'])) {
                            $sipInfoFailures++;
                        }
                        if (empty($snapshot['status_ok'])) {
                            $sipStatusFailures++;
                        }
                    }
                    unset($gdmsDevice);
                    Utils::log(sprintf(
                        '[%s] GDMS SIP account stage — entity=%d phones=%d queried=%d cache_hits=%d info_failures=%d status_failures=%d duration_ms=%d',
                        $ts,
                        $entities_id,
                        $sipQueried + $sipCacheHits,
                        $sipQueried,
                        $sipCacheHits,
                        $sipInfoFailures,
                        $sipStatusFailures,
                        (int) round((microtime(true) - $sipStageStarted) * 1000),
                    ));

                    $synced = self::syncDeviceList($gdmsDevices, $entities_id, $seen_macs);
                    Utils::log("[{$ts}] GDMS sync complete — {$synced} device(s) processed");
                    $total += $synced;
                    // Partial pages are still useful for updating devices we did receive,
                    // but they are not authoritative for removal/offline inference.
                    $gdms_api_ok = $gdms_list_complete;
                    if (!$gdms_list_complete) {
                        Utils::log("[{$ts}] GDMS device list incomplete — processed {$gdmsCount} returned device(s); removal detection disabled for this cycle.");
                    }
                } else {
                    Utils::log("[{$ts}] GDMS ERROR — could not obtain token for entity {$entities_id}. Check username, password, client_id and client_secret.");
                }
            } else {
                Utils::log("[{$ts}] GDMS skipped — " . ($gdmsConfigured ? "incomplete credentials" : "no credentials configured") . " for entity {$entities_id} (need username + password + client_id + client_secret)");
            }

            if ($total === 0 && empty($config['client_id']) && empty($config['gwn_client_id'])) {
                Utils::log("[{$ts}] Nothing to sync — no API credentials configured for entity {$entities_id}");
                return 0;
            }

            // Mark as offline any device in DB that the API no longer returns.
            // Guard: skip entirely if any configured API call failed this cycle.
            // A token failure or curl error would leave $seen_macs incomplete, causing
            // markRemovedDevicesOffline to delete state for devices it simply didn't hear
            // about — which triggers ghost WAN tickets on the very next successful sync.
            $removed = 0;
            if (!empty($seen_macs) && $gwn_api_ok && $gdms_api_ok) {
                $removed = self::markRemovedDevicesOffline($seen_macs, $ts, $entities_id);
            } elseif (!$gwn_api_ok || !$gdms_api_ok) {
                Utils::log("[{$ts}] markRemovedDevicesOffline skipped — API error this cycle (gwn_ok=" . ($gwn_api_ok ? '1' : '0') . " gdms_ok=" . ($gdms_api_ok ? '1' : '0') . ")");
            }

            // Save last successful sync timestamp to config
            $durationMs = (int) round((microtime(true) - $syncStarted) * 1000);
            $syncStatus = ($gwn_api_ok && $gdms_api_ok) ? 'ok' : 'partial';
            $partial = ($syncStatus !== 'ok');
            $DB->update(
                Config::getTable(),
                ['last_sync_at' => gmdate('Y-m-d H:i:s'), 'last_sync_duration_ms' => $durationMs, 'last_sync_devices' => $total, 'last_sync_status' => $syncStatus],
                ['entities_id'  => $entities_id],
            );

            self::cleanupHistory();
            Utils::cleanupOperationalHistory($entities_id, (int) ($config['history_retention_days'] ?? 90));
            Utils::log(
                "[{$ts}] Sync summary — entity={$entities_id} total={$total} removed={$removed}",
            );
            return $total;
        } finally {
            Utils::releaseLock($syncLock, $syncToken);
        }
    }

    /**
     * Read the private/local IP from GDMS without letting an empty alias mask a populated one.
     * The API has used both privateip and privateIp spellings in device payloads.
     *
     * @param array<string, mixed> $device
     */
    private static function extractPrivateIp(array $device): string
    {
        foreach ([
            'privateip',
            'privateIp',
            'private_ip',
            'privateIP',
            'localip',
            'localIp',
            'local_ip',
            'lanip',
            'lanIp',
            'lan_ip',
        ] as $field) {
            $value = trim((string) ($device[$field] ?? ''));
            if ($value !== '' && filter_var($value, FILTER_VALIDATE_IP) !== false) {
                return $value;
            }
        }

        return '';
    }

    /**
     * Select the payload allowed to establish a phone's current SIP/PBX identity.
     *
     * A successful empty info response is authoritative: retained status and
     * device-level fallback fields must not resurrect a removed SIP assignment.
     *
     * @param array<string, mixed> $device
     * @param array<string, mixed> $summary
     * @return array<string, mixed>
     */
    private static function getSipIdentityPayload(array $device, array $summary): array
    {
        $snapshot = is_array($device['_gdms_sip_account_snapshot'] ?? null)
            ? $device['_gdms_sip_account_snapshot']
            : [];

        $infoAuthoritative = array_key_exists('info_authoritative', $snapshot)
            ? !empty($snapshot['info_authoritative'])
            : !empty($snapshot['info_ok']);
        if ($infoAuthoritative) {
            // Account-info is authoritative for configured identity. Status only
            // contributes registration state through the merged summary.
            if ((int) ($summary['server_count'] ?? 0) > 1) {
                return [];
            }
            return is_array($snapshot['info'] ?? null)
                ? ['info' => $snapshot['info']]
                : [];
        }

        if ((int) ($summary['server_count'] ?? 0) > 1) {
            unset($device['_gdms_sip_account_snapshot']);
            return $device;
        }

        // Keep the historical recovery path when account-info did not succeed.
        $statusPreferred = API::gdmsSipSnapshotUsesStatus($snapshot);
        $identitySource = $statusPreferred ? 'status' : 'info';
        if (is_array($snapshot[$identitySource] ?? null)) {
            $device['_gdms_sip_account_snapshot'] = ['info' => $snapshot[$identitySource]];
        } else {
            unset($device['_gdms_sip_account_snapshot']);
        }
        return $device;
    }

    /**
     * Attach a prior authoritative-empty snapshot to this sync only.
     *
     * @param array<string, mixed> $device
     * @param array<string, array<string, mixed>> $previousSnapshots
     * @return array<string, mixed>
     */
    private static function attachRetainedEmptySipSnapshot(array $device, string $mac, array $previousSnapshots): array
    {
        $mac = strtoupper(trim($mac));
        $retained = $previousSnapshots[$mac] ?? null;
        if (!is_array($retained)) {
            return $device;
        }
        $infoAuthoritative = array_key_exists('info_authoritative', $retained)
            ? !empty($retained['info_authoritative'])
            : !empty($retained['info_ok']);
        if (!$infoAuthoritative) {
            return $device;
        }
        $summary = API::gdmsSummarizeSipSnapshot($retained);
        if ((int) ($summary['account_count'] ?? 0) !== 0) {
            return $device;
        }
        $device['_gdms_sip_account_snapshot'] = $retained;
        $device['_gdms_sip_account_summary'] = $summary;
        return $device;
    }

    /**
     * @param array<string, mixed> $device
     */
    /**
     * Extract the PBX/UCM MAC from explicit references or a SIP server address.
     *
     * GDMS can represent the server relationship in different shapes depending
     * on the endpoint/model: a dedicated pbxMac/ucmMac field, a SIP server string,
     * or an account object containing a server address. UCM RemoteConnect hosts
     * in the format c074addee276.a.gdms.cloud encode the UCM MAC directly.
     *
     * Only keys describing a PBX/UCM/SIP server are inspected. Arbitrary strings,
     * extensions, serials and credentials are never treated as MAC references.
     *
     * @param array<string, mixed> $device
     */
    private static function extractPbxMacReference(array $device): string
    {
        $explicitFields = [
            'pbxMac', 'pbx_mac', 'pbxMacAddress', 'pbx_mac_address',
            'ucmMac', 'ucm_mac', 'ucmMacAddress', 'sipServerMac', 'sip_server_mac',
        ];

        foreach ($explicitFields as $field) {
            if (!array_key_exists($field, $device)) {
                continue;
            }
            $mac = self::extractMacFromSipValue($device[$field]);
            if ($mac !== '') {
                return $mac;
            }
        }

        return self::findPbxMacInSipConfiguration($device);
    }

    /**
     * Walk nested account/configuration data, but only inspect server-related keys.
     *
     * @param array<mixed> $values
     */
    private static function findPbxMacInSipConfiguration(array $values): string
    {
        $identityFields = [
            'pbxmac', 'pbxmacaddress', 'ucmmac', 'ucmmacaddress',
            'sipservermac', 'sipservermacaddress',
            'sipserver', 'sipserveraddress', 'sipserveraddr', 'sipserverip', 'sipserverhost',
            'server', 'serveraddress', 'serveraddr', 'serverip', 'serverhost',
            'proxy', 'proxyserver', 'proxyaddress', 'proxyhost',
        ];
        foreach ($values as $key => $value) {
            $keyName = strtolower((string) $key);
            $flatKey = preg_replace('/[^a-z0-9]/i', '', $keyName) ?? $keyName;

            // Do not inspect a credential-bearing field or descend into its
            // subtree: a password that resembles a MAC is still a secret.
            if (preg_match('/password|passwd|pwd|secret|token|credential|authorization|auth|private.?key|cipher|encrypt/i', $keyName) === 1) {
                continue;
            }

            if (in_array($flatKey, $identityFields, true)) {
                $mac = self::extractMacFromSipValue($value);
                if ($mac !== '') {
                    return $mac;
                }
            }

            if (is_array($value)) {
                $mac = self::findPbxMacInSipConfiguration($value);
                if ($mac !== '') {
                    return $mac;
                }
            }
        }

        return '';
    }

    /**
     * Extract a MAC either from a literal address or from a GDMS SIP hostname.
     * Accepts 02:00:00:00:01:02 and 020000000102.a.gdms.cloud:5061.
     */
    private static function extractMacFromSipValue(mixed $value): string
    {
        if (!is_scalar($value)) {
            return '';
        }

        $text = trim((string) $value);
        if ($text === '') {
            return '';
        }

        // Only complete MAC literals are accepted. Removing arbitrary separators
        // turns dotted IPs such as 100.100.100.100 into false MAC identities.
        if (preg_match('/^(?:[0-9a-f]{12}|(?:[0-9a-f]{2}[:-]){5}[0-9a-f]{2})$/i', $text) === 1) {
            $hex = preg_replace('/[^0-9a-f]/i', '', $text) ?? '';
            return implode(':', str_split(strtolower($hex), 2));
        }

        return Service\PbxAssociationResolver::sipServerPbxMac($text);
    }

    /** Extract SIP server and extension/user from nested GDMS account payloads.
     * Only values under SIP/account structures are inspected; secrets are ignored.
     *
     * @param array<string, mixed> $device
     * @return array{server:string,extension:string}
     */
    private static function extractSipAssignment(array $device): array
    {
        $result = ['server' => '', 'extension' => ''];
        $serverKeys = '/^(?:sipserver|sipserveraddress|sipserverhost|sipserverip|sipdomain|serveraddress|serverhost|serverip|proxy|proxyhost|proxyaddress|pbxhost|pbxaddress|ucmhost|ucmaddress|registrar|outboundproxy)$/i';
        $explicitExtensionKeys = ['extension', 'ext', 'sipextension', 'sipuser', 'sipusername'];
        $genericExtensionKeys = ['userid', 'phonenumber', 'username'];

        $walk = static function (array $values, bool $inSipContext = false, bool $root = false) use (&$walk, &$result, $serverKeys, $explicitExtensionKeys, $genericExtensionKeys): void {
            foreach ($values as $key => $value) {
                $name = strtolower((string) $key);
                $flatName = preg_replace('/[^a-z0-9]/', '', $name) ?? $name;
                if (preg_match('/password|passwd|pwd|secret|token|credential|authorization|auth|private.?key|cipher|encrypt/i', $name) === 1) {
                    continue;
                }
                $childIsSipContext = $inSipContext
                    || in_array($flatName, ['sip', 'sipaccounts', 'sipaccountlist', 'account', 'accounts', 'accountlist', 'fxs', 'fxsaccounts', 'lines', 'voip', 'sipconfig'], true);
                if (is_scalar($value)) {
                    $text = trim((string) $value);
                    if ($result['server'] === '' && preg_match($serverKeys, $flatName) === 1 && $text !== '') {
                        $server = Service\PbxAssociationResolver::safeSipServer($text);
                        if ($server !== '') {
                            $result['server'] = $server;
                        }
                    }

                    $explicitExtension = in_array($flatName, $explicitExtensionKeys, true)
                        && ($root || $inSipContext || str_starts_with($flatName, 'sip'));
                    $genericExtension = $inSipContext && in_array($flatName, $genericExtensionKeys, true);
                    if ($result['extension'] === '' && ($explicitExtension || $genericExtension)) {
                        if ($text !== '' && strlen($text) <= 50 && preg_match('/^[a-zA-Z0-9*#+._-]+$/', $text) === 1) {
                            $result['extension'] = $text;
                        }
                    }
                } elseif (is_array($value)) {
                    $walk($value, $childIsSipContext);
                }
            }
        };
        $walk($device, false, true);

        return $result;
    }

    /**
     * Collect only SIP-related field paths plus a tiny allowlist of safe values.
     * Passwords, tokens, authentication names and arbitrary account payloads
     * are never copied into the log.
     *
     * @param array<string, mixed> $device
     * @return array{paths:array<int, string>, safe_values:array<string, string>}
     */
    private static function summarizeSipPayload(array $device): array
    {
        $paths = [];
        $safeValues = [];
        $walk = static function (array $values, string $path = '', bool $inSipContext = false) use (&$walk, &$paths, &$safeValues): void {
            foreach ($values as $key => $value) {
                $name = (string) $key;
                $normalized = strtolower($name);
                $fieldPath = $path === '' ? $name : $path . '.' . $name;
                $flatName = preg_replace('/[^a-z0-9]/', '', $normalized) ?? $normalized;
                $sensitive = preg_match('/password|passwd|pwd|secret|token|credential|authorization|auth|private.?key|username/i', $normalized) === 1;
                $safeServerFields = ['sipserver', 'sipserveraddress', 'sipserveraddr', 'sipserverip', 'sipserverhost', 'serveraddress', 'serveraddr', 'serverip', 'serverhost', 'proxy', 'proxyaddress', 'proxyhost', 'registrar', 'registraraddress', 'outboundproxy', 'outboundproxyaddress', 'pbxhost', 'pbxaddress', 'ucmhost', 'ucmaddress'];
                $safeStatusFields = ['accountstatus', 'sipstatus', 'registerstatus', 'registrationstatus', 'regstatus', 'registered', 'enabled', 'active'];
                $safeExtensionFields = ['extension', 'ext', 'sipextension', 'sipuser', 'sipuserid', 'accountuserid', 'phonenumber'];
                $isSipField = preg_match('/sip|account|pbx|ucm|server|proxy|registrar|extension|\bext\b/i', $normalized) === 1;
                $context = $inSipContext || $isSipField;

                if ($isSipField && count($paths) < 80) {
                    $paths[] = $fieldPath;
                }

                if ($sensitive) {
                    if ($context && count($safeValues) < 40) {
                        $safeValues[$fieldPath] = '[REDACTED]';
                    }
                    // Never recurse into a credential-bearing array/object.
                    continue;
                }

                if ($context && is_scalar($value) && count($safeValues) < 40) {
                    if (in_array($flatName, $safeServerFields, true)) {
                        $safeHost = Service\PbxAssociationResolver::safeSipServer((string) $value);
                        if ($safeHost !== '') {
                            $safeValues[$fieldPath] = $safeHost;
                        }
                    } elseif (in_array($flatName, $safeStatusFields, true)) {
                        $safeValues[$fieldPath] = substr((string) $value, 0, 32);
                    } elseif (in_array($flatName, $safeExtensionFields, true)) {
                        $safeValues[$fieldPath] = trim((string) $value) === '' ? '[empty]' : '[present]';
                    }
                }

                if (is_array($value)) {
                    $walk($value, $fieldPath, $context);
                }
            }
        };
        $walk($device);

        return ['paths' => $paths, 'safe_values' => $safeValues];
    }

    // -----------------------------------------------------------------------
    // Core upsert loop (shared by both families)
    // -----------------------------------------------------------------------
    private static function syncDeviceList(
        array  $devices,
        int    $entities_id,
        array &$seen_macs = [],
    ): int {
        $assetStats = [
            'processed' => 0,
            'matched' => 0,
            'created' => 0,
            'updated' => 0,
            'unchanged' => 0,
            'failures' => 0,
        ];
        if (empty($devices)) {
            return 0;
        }

        // ---------------------------------------------------------------
        // Pre-load model caches (one query per model table)
        // ---------------------------------------------------------------
        $ne_model_cache    = self::buildModelCache(\NetworkEquipmentModel::class);
        $phone_model_cache = self::buildModelCache(\PhoneModel::class);

        // ---------------------------------------------------------------
        // Pre-load existing GLPI assets by UUID (MAC) and serial.
        // We search BOTH \NetworkEquipment AND \Phone so we can respect
        // the itemtype the user already assigned.
        // Structure: [ 'MAC/serial' => ['itemtype' => ..., 'id' => ..., ...] ]
        // ---------------------------------------------------------------
        [$mac_cache, $serial_cache, $name_cache] = self::buildAssetCaches($entities_id);

        $state   = new Device();
        $history = new History();
        $link    = new Link();

        // Prime device state cache — eliminates one DB query per device for getState()
        // and one for saveStateWithNetwork(). One bulk load instead of 2N queries.
        Device::primeCache($entities_id);

        // Pre-load only topology links whose source is in this API batch. The old
        // unbounded find() scanned every link from every entity for every sync.
        $source_macs = [];
        foreach ($devices as $_device) {
            $_mac = strtolower(trim((string) ($_device['mac'] ?? '')));
            if ($_mac !== '') {
                $source_macs[$_mac] = $_mac;
            }
        }
        $existing_links = [];
        if ($source_macs !== []) {
            foreach ($link->find(['source_mac' => array_values($source_macs)]) as $_lrow) {
                $existing_links[strtolower((string) $_lrow['source_mac']) . '|' . strtolower((string) $_lrow['target_mac'])] = true;
            }
        }

        // History rows collected for bulk insert at the end of the loop.
        $history_batch = [];

        // Load config so router/switch port API calls have credentials
        $config_data = Config::getConfigByEntity($entities_id);

        // Port inventory is needed for WAN ticket transitions, but fetching it
        // inside the per-device loop made the whole synchronization wait for each
        // router/switch in turn. Fetch supported devices in bounded parallel batches
        // before the loop; ticket evaluation remains in the original per-device flow.
        $port_requests = [];
        if (!empty($config_data['gwn_client_id']) && !empty($config_data['gwn_client_secret'])) {
            foreach ($devices as $port_candidate) {
                if ((int) ($port_candidate['status'] ?? 0) !== 1) {
                    continue;
                }
                $candidate_mac = trim((string) ($port_candidate['mac'] ?? ''));
                $candidate_network = (int) ($port_candidate['networkId'] ?? $port_candidate['network_id'] ?? 0);
                $candidate_model = trim((string) ($port_candidate['deviceType'] ?? $port_candidate['apType'] ?? $port_candidate['model'] ?? ''));
                if ($candidate_mac === '' || $candidate_network <= 0) {
                    continue;
                }
                if (preg_match('/^GWN700[123]/i', $candidate_model)) {
                    $port_requests[] = ['mac' => $candidate_mac, 'networkId' => $candidate_network, 'type' => 'router'];
                } elseif (preg_match('/^GWN78|^GSS/i', $candidate_model)) {
                    $port_requests[] = ['mac' => $candidate_mac, 'networkId' => $candidate_network, 'type' => 'switch'];
                }
            }
        }
        $port_fetch_started = microtime(true);
        $port_info_by_mac = $port_requests !== []
            ? API::gwnGetPortInfoBatch($config_data, $port_requests)
            : [];
        if ($port_requests !== []) {
            Utils::log(sprintf(
                'GDMS port batch — entity=%d requested=%d received=%d duration_ms=%d',
                $entities_id,
                count($port_requests),
                count($port_info_by_mac),
                (int) round((microtime(true) - $port_fetch_started) * 1000),
            ));
        }

        foreach ($devices as $d) {
            // Official API fields: deviceName, deviceType, mac, sn, status (1/0/-1)
            $mac    = strtolower(trim($d['mac'] ?? ''));
            $serial = strtolower(trim($d['sn']  ?? ''));
            if ($mac) {
                $seen_macs[] = $mac;
            }

            if (empty($mac) && empty($serial)) {
                continue;
            }
            $assetStats['processed']++;

            // deviceName = name set in GDMS portal; deviceType = model string
            $raw_name = $d['deviceName'] ?? $d['deviceType'] ?? '';
            // Do NOT htmlspecialchars() here — escape at output time only, not before DB write
            $name = $raw_name !== '' ? trim($raw_name) : 'GDMS Device';

            $gdms_model = trim($d['deviceType'] ?? '');
            // status: 1=online, 0=offline, -1=abnormal
            $is_online  = (int) ($d['status'] ?? 0) === 1;
            $status     = $is_online ? 'online' : 'offline';
            $comment    = 'GDMS:' . ucfirst($status);

            // ---------------------------------------------------------------
            // Determine itemtype:
            //   1. If asset already exists in GLPI → keep its itemtype
            //   2. Otherwise classify by GDMS model prefix
            //   3. Network family defaults to NetworkEquipment
            // ---------------------------------------------------------------
            $matched_row  = null;
            $matched_type = null;

            // Priority: 1) serial  2) MAC  3) name (normalized)
            $name_key = strtolower(trim(preg_replace('/\s+/', ' ', $name)));
            if (!empty($serial) && isset($serial_cache[$serial])) {
                $matched_row  = $serial_cache[$serial];
                $matched_type = $matched_row['_itemtype'];
                Utils::debug(
                    "  MATCH by serial '{$serial}' → {$matched_type} #{$matched_row['id']}",
                );
            } elseif (!empty($mac) && isset($mac_cache[$mac])) {
                $matched_row  = $mac_cache[$mac];
                $matched_type = $matched_row['_itemtype'];
                Utils::debug(
                    "  MATCH by MAC '{$mac}' → {$matched_type} #{$matched_row['id']}",
                );
            } elseif (!empty($name_key) && isset($name_cache[$name_key])) {
                // Name is intentionally a last-resort key. Never merge two cloud
                // devices merely because their display names match when GLPI already
                // carries a conflicting strong identifier.
                $candidate = $name_cache[$name_key];
                $candidateSerial = strtolower(trim((string) ($candidate['serial'] ?? '')));
                $candidateOther  = strtolower(trim((string) ($candidate['otherserial'] ?? '')));
                $candidateMac    = strtolower(trim((string) ($candidate['uuid'] ?? '')));
                $serialConflict = $serial !== '' && $candidateSerial !== '' && $candidateSerial !== $serial
                                  && $candidateOther !== $serial;
                $macConflict = $mac !== '' && $candidateMac !== ''
                               && preg_replace('/[^0-9a-f]/', '', $candidateMac) !== preg_replace('/[^0-9a-f]/', '', $mac);
                if (!$serialConflict && !$macConflict) {
                    $matched_row  = $candidate;
                    $matched_type = $matched_row['_itemtype'];
                    Utils::debug(
                        "  MATCH by name '{$name}' → {$matched_type} #{$matched_row['id']} (no identifier conflict)",
                    );
                } else {
                    Utils::warning(
                        "NAME match rejected for '{$name}' — existing asset has a different serial/MAC; a strong identifier will be used instead",
                    );
                }
            }

            if ($matched_type === null) {
                // New device — classify by model prefix
                // GWN series (null from classifier) → NetworkEquipment
                // GRP/GXP/WP/HT/etc. → Phone
                // UCM/GCC/etc. → \NetworkEquipment
                $classified   = API::classifyModel($gdms_model);
                $matched_type = $classified ?? 'NetworkEquipment';
            }

            // Prefer GLPI asset name for ticket subjects; fall back to GDMS name
            $ticket_name = (!empty($matched_row['name'])) ? $matched_row['name'] : $name;

            // ---------------------------------------------------------------
            // Resolve model ID in the correct GLPI table
            // ---------------------------------------------------------------
            $model_field = null;
            $model_id    = 0;

            if ($matched_type === 'Phone') {
                $model_field = 'phonemodels_id';
                $model_id    = $phone_model_cache[strtolower($gdms_model)] ?? 0;
            } else {
                $model_field = 'networkequipmentmodels_id';
                $model_id    = $ne_model_cache[strtolower($gdms_model)] ?? 0;
            }

            // ---------------------------------------------------------------
            // Upsert
            // ---------------------------------------------------------------
            if ($matched_row === null) {
                Utils::debug(
                    "NO MATCH for '{$name}' — a new GLPI asset will be created",
                );
            } else {
                $assetStats['matched']++;
            }
            $upsertOutcome = 'failed';
            $glpi_id = self::upsertAsset(
                $matched_type,
                $matched_row,
                $entities_id,
                $name,
                $mac,
                $serial,
                $comment,
                $model_field,
                $model_id,
                $upsertOutcome,
            );
            switch ($upsertOutcome) {
                case 'created':
                    $assetStats['created']++;
                    break;
                case 'updated':
                    $assetStats['updated']++;
                    break;
                case 'unchanged':
                    $assetStats['unchanged']++;
                    break;
                default:
                    $assetStats['failures']++;
                    break;
            }

            // Update caches for subsequent iterations
            if ($glpi_id > 0) {
                $new_row = [
                    '_itemtype' => $matched_type,
                    'id'        => $glpi_id,
                    'name'      => $name,
                    'uuid'      => $mac,
                    'serial'    => $serial,
                    'comment'   => $comment,
                    $model_field => $model_id,
                ];
                if (!empty($mac)) {
                    $mac_cache[$mac]       = $new_row;
                }
                if (!empty($serial)) {
                    $serial_cache[$serial] = $new_row;
                }
            }

            // Collect history for bulk insert at end of loop
            $history_batch[] = [
                'entities_id' => $entities_id,
                'mac'    => $mac ?: $serial,
                'status' => $status,
                'date'   => gmdate('Y-m-d H:i:s'),
            ];
            // Store full cloud state for dashboard display
            // GDMS fields: publicIp, privateip, firmwareVersion, siteName, sn
            // GWN fields:  ip/ipv4, versionFirmware, networkName, upTime, sn (enriched)
            // Read previous status BEFORE updating state (order matters for transitions)
            $prevStatus = $state->getState($mac ?: $serial, $entities_id);
            // Keep real status changes in the normal log, even when ticketing is
            // disabled. Repeated unchanged states stay DEBUG-only to avoid one line
            // per device on every routine synchronization.
            if ($prevStatus !== null && $prevStatus !== $status) {
                Utils::logDeviceStateChange($name, (string) $prevStatus, $status, $mac ?: $serial);
            } else {
                Utils::debug(
                    "STATE {$name}: prev=" . ($prevStatus ?? 'null') . " → new={$status}",
                );
            }

            // For routers/switches: fetch port info and check for state changes.
            // When a router is offline, GWN does not return portInfo. Preserve the
            // last known port inventory and mark its WAN ports as physically down so
            // the dashboard can still count those WANs as down instead of dropping
            // them from the totals. No WAN ticket is generated here; the device
            // offline ticket remains the single incident for the offline router.
            $previous_wan_ports_json = $mac !== '' ? $state->getWanPortsJson($mac, $entities_id) : '';
            $wan_ports_json = '';
            $network_id_val = (int) ($d['networkId'] ?? 0);
            if (!$is_online
                && $matched_type === 'NetworkEquipment'
                && preg_match('/^GWN700[123]/i', $gdms_model)
                && !empty($mac)
            ) {
                if ($previous_wan_ports_json !== '') {
                    $previous_ports = json_decode($previous_wan_ports_json, true);
                    if (is_array($previous_ports)) {
                        foreach ($previous_ports as &$previous_port) {
                            if ((int) ($previous_port['role'] ?? 0) !== 1) {
                                continue;
                            }
                            $previous_port['link'] = 0;
                            $previous_port['connectStatus'] = 0;
                            $previous_port['connectDuration'] = 0;
                            $previous_port['no_inet_since'] = null;
                        }
                        unset($previous_port);
                        $wan_ports_json = json_encode($previous_ports);
                    }
                }
            }
            $is_gwn_switch  = !empty($d['networkId']) && !empty($mac)
                              && ($matched_type === 'NetworkEquipment')
                              && preg_match('/^GWN78|^GSS/i', $gdms_model);
            $is_gwn_router  = !empty($d['networkId']) && !empty($mac)
                              && ($matched_type === 'NetworkEquipment')
                              && preg_match('/^GWN700[123]/i', $gdms_model); // explicit router prefix — APs/UCM excluded; port inventory is useful even while offline
            if ($is_gwn_router && $is_online && !empty($config_data['gwn_client_id'])) {
                $port_key = strtolower((string) preg_replace('/[^0-9a-f]/i', '', $mac));
                $port_result = $port_info_by_mac[$port_key] ?? null;
                $port_data = is_array($port_result) && !empty($port_result['success'])
                    ? ($port_result['data'] ?? [])
                    : [];
                if (!empty($port_data['portInfo'])) {
                    // Summarize WAN ports for storage and comparison
                    $wan_summary = [];
                    foreach ($port_data['portInfo'] as $port) {
                        $role        = (int) ($port['role']     ?? 0);
                        $embedded    = is_array($port['ipv4Info'] ?? null) ? $port['ipv4Info'] : [];
                        $agg = $port['aggregate'] ?? [];
                        $wan_summary[] = [
                            'id'              => $port['portId']         ?? $port['silkScreenPort'] ?? '',
                            'name'            => $port['portName']        ?? '',
                            'silk'            => $port['silkScreenPort']  ?? '',
                            // GWN normally exposes role=1 for WAN. If a response omits
                            // the role, use WAN-specific identifiers only. Do NOT use the
                            // presence of ipv4Info/connectStatus/wanType/gateway because
                            // those fields are not sufficient to distinguish LAN records.
                            'role'            => (
                                $role === 1
                                || trim((string) ($port['wanName'] ?? '')) !== ''
                                || array_key_exists('wanId', $port)
                            ) ? 1 : 0,
                            'link'            => (int) ($port['linkStatus'] ?? 0),
                            'speed'           => (int) ($port['portSpeed']  ?? 0),
                            'type'            => ($port['type'] ?? 0) == 1 ? 'SFP' : 'GE',
                            'wanName'         => $port['wanName']          ?? '',
                            'wanId'           => $port['wanId']            ?? '',
                            'connectDuration' => (int) ($port['connectDuration'] ?? 0),
                            'ip'              => $embedded['ip4Address']   ?? '',
                            'connectStatus'   => isset($embedded['connectStatus'])
                                                  ? (int) $embedded['connectStatus'] : -1,
                            // WAN connection type (0=DHCP, 1=Static, 2=PPPoE, 3=PPTP, 4=L2TP)
                            'wanType'         => isset($embedded['wanType']) ? (int) $embedded['wanType']
                                                  : (isset($embedded['type']) ? (int) $embedded['type'] : -1),
                            // Gateway and DNS
                            'gateway'         => $embedded['gateway']    ?? '',
                            'gatewayStatus'   => isset($embedded['gatewayStatus']) ? (int) $embedded['gatewayStatus'] : -1,
                            'firstDns'        => $embedded['firstDns']   ?? $embedded['dns1'] ?? '',
                            'secondDns'       => $embedded['secondDns']  ?? $embedded['dns2'] ?? '',
                            // WAN port MAC address
                            'wamMac'          => $port['wamMac']          ?? $port['portMac'] ?? '',
                            // IPv6 on this WAN port
                            'portIpv6'        => $port['ipv6Info']['ipv6Address'] ?? $port['ipv6Address'] ?? '',
                            // isCombo port (shared SFP/GE)
                            'isCombo'         => !empty($port['isCombo']),
                            // Per-port traffic aggregate (v1.2.5)
                            'txBytes'         => (int) ($agg['txBytes']     ?? 0),
                            'rxBytes'         => (int) ($agg['rxBytes']     ?? 0),
                            // Packet counters
                            'txPackets'       => (int) ($agg['txPackets']   ?? 0),
                            'rxPackets'       => (int) ($agg['rxPackets']   ?? 0),
                        ];
                    }
                    // When the router itself is offline, keep the WAN inventory but force
                    // its known WAN links to the red/down state. No WAN ticket processing
                    // occurs while offline; the device-level offline ticket is the only incident.
                    if (!$is_online) {
                        foreach ($wan_summary as &$offline_wp) {
                            if ((int) ($offline_wp['role'] ?? 0) !== 1) {
                                continue;
                            }
                            $offline_wp['link'] = 0;
                            $offline_wp['connectStatus'] = 0;
                            $offline_wp['connectDuration'] = 0;
                            $offline_wp['no_inet_since'] = null;
                        }
                        unset($offline_wp);
                    }
                    // Check for WAN port state changes and create tickets
                    $prev_ports_json = $state->getWanPortsJson($mac, $entities_id);
                    if ($glpi_id > 0 && $is_online) {
                        $prev_ports = !empty($prev_ports_json) ? (json_decode($prev_ports_json, true) ?? []) : [];
                        $prev_map   = array_column($prev_ports, null, 'id');
                        $device_recovered = ($prevStatus === 'offline');
                        $debounce_secs       = max(0, (int) ($config_data['wan_debounce_seconds'] ?? 300));
                        $wan_tickets_enabled = (int) ($config_data['wan_tickets_enabled'] ?? 1) === 1;
                        foreach ($wan_summary as &$wp) {
                            // Only process WAN ports (role=1). LAN ports (role=0) never get tickets.
                            if (($wp['role'] ?? 0) != 1) {
                                continue;
                            }

                            $prev_wp     = $prev_map[$wp['id']] ?? null;
                            $portLabel   = $wp['silk'] ?: $wp['name'];
                            $networkName = $d['networkName'] ?? $d['siteName'] ?? '';

                            // If the router itself was offline, its previous WAN snapshot was
                            // intentionally marked down. On recovery, treat the first live WAN
                            // observation as a fresh state: a down WAN gets a ticket immediately,
                            // while a link-up/no-internet WAN starts the configured debounce.
                            if ($device_recovered) {
                                $wp['no_inet_since'] = null;
                                if ($wp['link'] == 0) {
                                    if ($wan_tickets_enabled) {
                                        self::createWanDownTicket(
                                            $ticket_name,
                                            $mac,
                                            $serial,
                                            $entities_id,
                                            $matched_type,
                                            $glpi_id,
                                            $portLabel,
                                            $wp['wanName'] ?? '',
                                            $networkName,
                                            'link_down',
                                            '',
                                        );
                                    }
                                } elseif (($wp['connectStatus'] ?? -1) == 0) {
                                    if ($debounce_secs === 0) {
                                        if ($wan_tickets_enabled) {
                                            self::createWanDownTicket(
                                                $ticket_name,
                                                $mac,
                                                $serial,
                                                $entities_id,
                                                $matched_type,
                                                $glpi_id,
                                                $portLabel,
                                                $wp['wanName'] ?? '',
                                                $networkName,
                                                'no_internet',
                                                '',
                                            );
                                        }
                                    } else {
                                        $wp['no_inet_since'] = time();
                                        Utils::log(
                                            "GDMS: WAN no-internet debounce started after device recovery — {$name} port {$portLabel} (waiting " . ($debounce_secs / 60) . " min)",
                                        );
                                    }
                                }
                                continue;
                            }

                            // No previous state — first time we see this port.
                            if (!$prev_wp) {
                                if ($wp['link'] == 0) {
                                    // Physical link-down: no debounce — open immediately
                                    if ($wan_tickets_enabled) {
                                        self::createWanDownTicket(
                                            $ticket_name,
                                            $mac,
                                            $serial,
                                            $entities_id,
                                            $matched_type,
                                            $glpi_id,
                                            $portLabel,
                                            $wp['wanName'] ?? '',
                                            $networkName,
                                            'link_down',
                                            '',
                                        );
                                    }
                                } elseif ($wp['link'] == 1 && ($wp['connectStatus'] ?? -1) == 0) {
                                    if ($debounce_secs === 0) {
                                        if ($wan_tickets_enabled) {
                                            self::createWanDownTicket(
                                                $ticket_name,
                                                $mac,
                                                $serial,
                                                $entities_id,
                                                $matched_type,
                                                $glpi_id,
                                                $portLabel,
                                                $wp['wanName'] ?? '',
                                                $networkName,
                                                'no_internet',
                                                '',
                                            );
                                        }
                                    } else {
                                        $wp['no_inet_since'] = time();
                                        Utils::log("GDMS: WAN no-internet debounce started — {$name} port {$portLabel} (first seen, waiting " . ($debounce_secs / 60) . " min)");
                                    }
                                }
                                continue;
                            }

                            // Case A: physical link went down — no debounce, unambiguous hardware event
                            if ($prev_wp['link'] == 1 && $wp['link'] == 0) {
                                $wp['no_inet_since'] = null; // clear any pending no-internet timer
                                $failoverNote = '';
                                foreach ($wan_summary as $other) {
                                    if ($other['id'] === $wp['id']) {
                                        continue;
                                    }
                                    if ($other['role'] != 1) {
                                        continue;
                                    }
                                    if ($other['link'] == 1 && ($other['connectStatus'] ?? -1) == 1) {
                                        $failoverNote = $other['wanName'] ?: ('Port ' . ($other['silk'] ?: $other['id']));
                                        break;
                                    }
                                }
                                if ($wan_tickets_enabled) {
                                    self::createWanDownTicket(
                                        $ticket_name,
                                        $mac,
                                        $serial,
                                        $entities_id,
                                        $matched_type,
                                        $glpi_id,
                                        $portLabel,
                                        $wp['wanName'] ?? '',
                                        $networkName,
                                        'link_down',
                                        $failoverNote,
                                    );
                                }
                            }

                            // Case B: internet lost (link up but connectStatus flipped to 0) — start debounce
                            elseif ($prev_wp['link'] == 1 && $wp['link'] == 1
                                 && ($prev_wp['connectStatus'] ?? -1) == 1
                                 && ($wp['connectStatus'] ?? -1) == 0) {
                                if ($debounce_secs === 0) {
                                    $failoverNote = '';
                                    foreach ($wan_summary as $other) {
                                        if ($other['id'] === $wp['id']) {
                                            continue;
                                        }
                                        if ($other['role'] != 1) {
                                            continue;
                                        }
                                        if ($other['link'] == 1 && ($other['connectStatus'] ?? -1) == 1) {
                                            $failoverNote = $other['wanName'] ?: ('Port ' . ($other['silk'] ?: $other['id']));
                                            break;
                                        }
                                    }
                                    if ($wan_tickets_enabled) {
                                        self::createWanDownTicket(
                                            $ticket_name,
                                            $mac,
                                            $serial,
                                            $entities_id,
                                            $matched_type,
                                            $glpi_id,
                                            $portLabel,
                                            $wp['wanName'] ?? '',
                                            $networkName,
                                            'no_internet',
                                            $failoverNote,
                                        );
                                    }
                                } else {
                                    $wp['no_inet_since'] = time();
                                    Utils::log("GDMS: WAN no-internet debounce started — {$name} port {$portLabel} (waiting {$debounce_secs}s)");
                                }
                            }

                            // Case B2: internet still down — check if debounce window has expired
                            elseif ($wp['link'] == 1 && ($wp['connectStatus'] ?? -1) == 0
                                 && ($prev_wp['connectStatus'] ?? -1) == 0) {
                                // The port was already in a no-internet state. Older stored
                                // snapshots may not contain no_inet_since, so initialize the
                                // timer instead of silently getting stuck forever.
                                if (!isset($prev_wp['no_inet_since'])) {
                                    if ($debounce_secs === 0) {
                                        $failoverNote = '';
                                        foreach ($wan_summary as $other) {
                                            if ($other['id'] === $wp['id']) {
                                                continue;
                                            }
                                            if ($other['role'] != 1) {
                                                continue;
                                            }
                                            if ($other['link'] == 1 && ($other['connectStatus'] ?? -1) == 1) {
                                                $failoverNote = $other['wanName'] ?: ('Port ' . ($other['silk'] ?: $other['id']));
                                                break;
                                            }
                                        }
                                        if ($wan_tickets_enabled) {
                                            self::createWanDownTicket(
                                                $ticket_name,
                                                $mac,
                                                $serial,
                                                $entities_id,
                                                $matched_type,
                                                $glpi_id,
                                                $portLabel,
                                                $wp['wanName'] ?? '',
                                                $networkName,
                                                'no_internet',
                                                $failoverNote,
                                            );
                                        }
                                    } else {
                                        $wp['no_inet_since'] = time();
                                        Utils::log("GDMS: WAN no-internet debounce initialized for existing failed state — {$name} port {$portLabel} (waiting {$debounce_secs}s)");
                                    }
                                } else {
                                    $elapsed = time() - (int) $prev_wp['no_inet_since'];
                                    if ($elapsed >= $debounce_secs) {
                                        // Debounce expired — open ticket; duplicate guard prevents re-open on subsequent syncs
                                        $failoverNote = '';
                                        foreach ($wan_summary as $other) {
                                            if ($other['id'] === $wp['id']) {
                                                continue;
                                            }
                                            if ($other['role'] != 1) {
                                                continue;
                                            }
                                            if ($other['link'] == 1 && ($other['connectStatus'] ?? -1) == 1) {
                                                $failoverNote = $other['wanName'] ?: ('Port ' . ($other['silk'] ?: $other['id']));
                                                break;
                                            }
                                        }
                                        if ($wan_tickets_enabled) {
                                            self::createWanDownTicket(
                                                $ticket_name,
                                                $mac,
                                                $serial,
                                                $entities_id,
                                                $matched_type,
                                                $glpi_id,
                                                $portLabel,
                                                $wp['wanName'] ?? '',
                                                $networkName,
                                                'no_internet',
                                                $failoverNote,
                                            );
                                        }
                                    } else {
                                        // Still within debounce window — carry forward the timer
                                        $wp['no_inet_since'] = $prev_wp['no_inet_since'];
                                        $remaining = (int) ceil($debounce_secs - $elapsed);
                                        Utils::log("GDMS: WAN no-internet debounce pending — {$name} port {$portLabel} (~{$remaining}s remaining)");
                                    }
                                }
                            }

                            // Case C: port recovered — clear debounce timer and resolve any open ticket
                            elseif ($wp['link'] == 1 && ($wp['connectStatus'] ?? -1) == 1) {
                                $wp['no_inet_since'] = null;
                                if (($prev_wp['link'] ?? 1) == 0) {
                                    self::resolveWanTicket($name, $portLabel, 'link_down', $matched_type, $glpi_id);
                                } elseif (($prev_wp['link'] ?? 0) == 1 && ($prev_wp['connectStatus'] ?? -1) == 0) {
                                    self::resolveWanTicket($name, $portLabel, 'no_internet', $matched_type, $glpi_id);
                                }
                            }
                        }
                        unset($wp);
                    }
                    // Encode after loop so no_inet_since timestamps are persisted in wan_ports_json
                    $wan_ports_json = json_encode($wan_summary);
                } else {
                    // Preserve the last authoritative port snapshot on transient API
                    // failures/empty responses. If there has never been one, negative
                    // cache the absence so the dashboard does not repeat the API call
                    // on every page load; the next cron/manual sync will try again.
                    $wan_ports_json = $previous_wan_ports_json !== ''
                        ? $previous_wan_ports_json
                        : '[]';
                }
            }

            // For switches: fetch LAN port status and store in wan_ports_json
            if ($is_gwn_switch && $is_online && !empty($config_data['gwn_client_id'])) {
                $port_key = strtolower((string) preg_replace('/[^0-9a-f]/i', '', $mac));
                $switch_result = $port_info_by_mac[$port_key] ?? null;
                $raw_sw_ports = is_array($switch_result) && !empty($switch_result['success'])
                    ? ($switch_result['data'] ?? [])
                    : [];
                if (!empty($raw_sw_ports)) {
                    $sw_summary = [];
                    foreach ($raw_sw_ports as $port) {
                        $sw_summary[] = [
                            'id'         => $port['portId']          ?? $port['silkScreenPort'] ?? '',
                            'name'       => $port['portName']         ?? '',
                            'silk'       => $port['silkScreenPort']   ?? '',
                            'role'       => 0, // LAN always for switches
                            'link'       => (int) ($port['linkStatus'] ?? 0),
                            'speed'      => (int) ($port['portSpeed']  ?? 0),
                            'type'       => ($port['type'] ?? 0) == 1 ? 'SFP' : 'GE',
                            'customName' => $port['portCustomName']   ?? '',
                            'desc'       => $port['portDesc']         ?? '',
                            'txBytes'    => (int) ($port['aggregate']['txBytes'] ?? 0),
                            'rxBytes'    => (int) ($port['aggregate']['rxBytes'] ?? 0),
                            'vlan'       => (int) ($port['vlan']       ?? 0),
                        ];
                    }
                    $wan_ports_json = json_encode($sw_summary);
                } else {
                    $wan_ports_json = $previous_wan_ports_json !== ''
                        ? $previous_wan_ports_json
                        : '[]';
                }
            } elseif (!$is_online && $is_gwn_switch && $previous_wan_ports_json !== '') {
                // An offline switch cannot provide a fresh port snapshot. Preserve the
                // last known inventory instead of overwriting it with an empty string;
                // its device-level status still indicates that the switch is offline.
                $wan_ports_json = $previous_wan_ports_json;
            } elseif (!$is_gwn_router && !$is_gwn_switch) {
                // Only router/switch models expose ports in this integration. Store
                // an explicit empty snapshot for phones, PBX and APs so the dashboard
                // never asks the router port API about unsupported hardware.
                $wan_ports_json = '[]';
            }

            // Split IPv4 vs IPv6: privateIp may contain an IPv6 address on some devices
            $_raw_priv = self::extractPrivateIp($d);
            $_is_v6    = strpos($_raw_priv, ':') !== false;
            // Keep the GDMS privateIp/local-IP value (IPv4 or IPv6) as the
            // management address. Subnet fallback independently filters IPv4.
            $_priv4    = $_raw_priv;
            $_priv6    = !empty($d['ipv6']) ? $d['ipv6'] : ($_is_v6 ? $_raw_priv : '');
            $_sip_account_summary = is_array($d['_gdms_sip_account_summary'] ?? null)
                ? $d['_gdms_sip_account_summary']
                : [];
            $_sipIdentityPayload = self::getSipIdentityPayload($d, $_sip_account_summary);
            $_sipInfoAuthoritative = array_key_exists('info_authoritative', $d['_gdms_sip_account_snapshot'] ?? [])
                ? !empty($d['_gdms_sip_account_snapshot']['info_authoritative'])
                : !empty($d['_gdms_sip_account_snapshot']['info_ok']);
            $_sipInfoAuthoritativelyEmpty = $_sipInfoAuthoritative
                && (int) ($_sip_account_summary['account_count'] ?? 0) === 0;
            $_pbx_mac_reference = self::extractPbxMacReference($_sipIdentityPayload);
            $_sip_assignment = self::extractSipAssignment($_sipIdentityPayload);
            $_sip_server = (string) ($_sip_account_summary['server_count'] ?? 0) > 1
                ? ''
                : ((string) ($_sip_account_summary['primary_server'] ?? '') ?: $_sip_assignment['server']);
            $_sip_extension = (string) ($_sip_account_summary['primary_extension'] ?? '')
                ?: ($_sipInfoAuthoritativelyEmpty
                    ? $_sip_assignment['extension']
                    : ((string) ($d['sip_extension'] ?? '') ?: $_sip_assignment['extension']));

            $sipPayloadDiagnostic = self::summarizeSipPayload($d);
            Utils::debug(sprintf(
                'GDMS SIP payload diagnostic: device=%s device_mac=%s extracted_pbx_mac=%s sip_server=%s sip_server_count=%d extension_present=%s api_accounts=%d registered_accounts=%d account_servers=%s paths=%s safe_values=%s',
                (string) ($d['deviceName'] ?? $d['name'] ?? $gdms_model),
                (string) ($mac ?: $serial),
                $_pbx_mac_reference !== '' ? $_pbx_mac_reference : 'none',
                $_sip_server !== '' ? $_sip_server : 'none',
                (int) ($_sip_account_summary['server_count'] ?? 0),
                $_sip_extension !== '' ? 'yes' : 'no',
                (int) ($_sip_account_summary['account_count'] ?? 0),
                (int) ($_sip_account_summary['registered_count'] ?? 0),
                json_encode($_sip_account_summary['servers'] ?? [], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '[]',
                json_encode($sipPayloadDiagnostic['paths'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '[]',
                json_encode($sipPayloadDiagnostic['safe_values'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '{}',
            ));

            if ($_pbx_mac_reference !== '') {
                Utils::debug(sprintf(
                    'GDMS SIP-to-PBX reference extracted: device=%s device_mac=%s pbx_mac=%s',
                    (string) ($d['deviceName'] ?? $d['name'] ?? $gdms_model),
                    (string) ($mac ?: $serial),
                    $_pbx_mac_reference,
                ));
            }

            if (API::getDeviceCategory($gdms_model) === 'pbx') {
                $privateIpPayload = [];
                foreach ($d as $field => $value) {
                    if (preg_match('/(?:private|local|lan).*ip/i', (string) $field) === 1 && is_scalar($value)) {
                        $privateIpPayload[(string) $field] = (string) $value;
                    }
                }
                Utils::debug(sprintf(
                    'GDMS PBX local-IP snapshot: name=%s mac=%s selected_private_ip=%s public_ip=%s fields=%s',
                    (string) ($d['deviceName'] ?? $d['name'] ?? $gdms_model),
                    (string) ($mac ?: $serial),
                    (string) $_priv4,
                    (string) ($d['publicIp'] ?? $d['ip'] ?? $d['ipv4'] ?? ''),
                    json_encode($privateIpPayload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '{}',
                ));
            }

            $state->saveStateWithNetwork(
                $mac ?: $serial,
                $status,
                $d['networkName'] ?? $d['siteName'] ?? '',
                $d['publicIp']        ?? $d['ip']    ?? $d['ipv4'] ?? '',
                $d['firmwareVersion'] ?? $d['versionFirmware'] ?? $d['firmware'] ?? '',
                (int) ($d['upTime']    ?? 0),
                $d['sn']              ?? $d['SN']    ?? $serial,
                $network_id_val,
                $wan_ports_json,
                $d['apType']          ?? $d['deviceType'] ?? $d['type'] ?? '',
                $d['deviceName']      ?? $d['name'] ?? '',
                (int) ($d['clients']   ?? 0),
                (int) ($d['usage']     ?? 0),
                (int) ($d['upload']    ?? 0),
                (int) ($d['download']  ?? 0),
                (int) ($d['channel']   ?? 0),
                (int) ($d['channel5g'] ?? 0),
                isset($d['firstSeen']) ? gmdate('Y-m-d H:i:s', (int) ($d['firstSeen'] / 1000)) : null,
                isset($d['lastSeen']) ? gmdate('Y-m-d H:i:s', (int) ($d['lastSeen'] / 1000))
                    : (isset($d['lastTime']) ? date('Y-m-d H:i:s', strtotime($d['lastTime'])) : null),
                $d['ipv4']            ?? '',
                !empty($d['_preserve_firmware_latest']) ? null : ($d['firmware_latest'] ?? ''),
                array_key_exists('accountStatus', $d)
                    ? ((int) $d['accountStatus'] === 1 ? 'registered' : 'unregistered')
                    : ($d['sip_status'] ?? ''),
                $entities_id,
                $_priv6,
                $_priv4,
                $_sip_extension,
                $d['location']        ?? $d['site']      ?? '',
                (int) ($d['dnd']            ?? 0),
                (int) ($d['isSynchronized'] ?? 0),
                $d['syncFailureMsg']  ?? '',
                (int) ($d['scheduledTask']  ?? 0),
                $_pbx_mac_reference,
                $_sip_server,
                isset($d['_gdms_sip_account_json']) ? (string) $d['_gdms_sip_account_json'] : null,
                isset($d['_gdms_sip_account_checked_at']) ? (string) $d['_gdms_sip_account_checked_at'] : null,
                isset($d['_gdms_sip_account_snapshot'])
                    ? (array_key_exists('info_authoritative', $d['_gdms_sip_account_snapshot'])
                        ? (bool) $d['_gdms_sip_account_snapshot']['info_authoritative']
                        : (bool) ($d['_gdms_sip_account_snapshot']['info_ok'] ?? false))
                    : null,
                (int) ($_sip_account_summary['server_count'] ?? 0),
            );

            // \Ticket transitions: ONLY on true online→offline transition.
            // Devices removed from the cloud, moved between networks, or that stay offline
            // do NOT generate new tickets — only a genuine state change does.
            if ($glpi_id > 0) {
                if (($prevStatus === 'online' && $status === 'offline')
                    || ($prevStatus === 'offline' && $status === 'offline')) {
                    $dev_category   = API::getDeviceCategory($gdms_model);
                    $cat_flag_map   = [
                        'phone'  => 'tickets_phone',
                        'router' => 'tickets_router',
                        'switch' => 'tickets_switch',
                        'ap'     => 'tickets_ap',
                        'pbx'    => 'tickets_pbx',
                    ];
                    $cat_flag       = $cat_flag_map[$dev_category] ?? null;
                    $cat_enabled    = $cat_flag === null || (int) ($config_data[$cat_flag] ?? 1) === 1;
                    if ($cat_enabled) {
                        self::createOfflineTicket(
                            $ticket_name,
                            $mac,
                            $serial,
                            $entities_id,
                            $matched_type,
                            $glpi_id,
                            $d['publicIp']        ?? $d['ip']       ?? $d['ipv4'] ?? '',
                            $d['networkName']     ?? $d['siteName'] ?? '',
                            $d['firmwareVersion'] ?? $d['versionFirmware'] ?? '',
                            (int) ($d['upTime'] ?? 0),
                            $d['privateIp']       ?? $d['privateip'] ?? '',
                        );
                    }
                } elseif ($prevStatus === 'offline' && $status === 'online') {
                    self::resolveOfflineTicket($ticket_name, $matched_type, $glpi_id);
                }
            }
            // Topology link (networking devices only)
            if (!empty($d['uplink_mac'])) {
                $uplink  = strtolower(trim($d['uplink_mac']));
                $link_key = $mac . '|' . $uplink;
                if (!isset($existing_links[$link_key])) {
                    $link->add([
                        'source_mac' => $mac,
                        'target_mac' => $uplink,
                        'type'       => 'uplink',
                    ]);
                    $existing_links[$link_key] = true;
                }
            }
        }

        // Insert history snapshots via ORM-approved insert() to comply with GLPI 11 query restrictions.
        if (!empty($history_batch)) {
            global $DB;
            $table = History::getTable();
            foreach ($history_batch as $h) {
                $DB->insert($table, $h);
            }
        }

        Utils::log(sprintf(
            'Asset sync summary: devices=%d matched=%d created=%d updated=%d unchanged=%d failures=%d',
            $assetStats['processed'],
            $assetStats['matched'],
            $assetStats['created'],
            $assetStats['updated'],
            $assetStats['unchanged'],
            $assetStats['failures'],
        ));

        return count($devices);
    }

    // -----------------------------------------------------------------------
    // Upsert a single asset (\NetworkEquipment or Phone)
    // Returns GLPI item ID (>0) or 0 on failure.
    // -----------------------------------------------------------------------
    private static function upsertAsset(
        string  $itemtype,
        ?array  $matched_row,
        int     $entities_id,
        string  $name,
        string  $mac,
        string  $serial,
        string  $comment,  // kept for signature compat but NOT written to GLPI
        string  $model_field,
        int     $model_id,
        string  &$outcome,
    ): int {
        /** @var \CommonDBTM $obj */
        $obj = new $itemtype();

        if ($matched_row !== null) {
            // Existing asset — NEVER change name, comment, description, serial or uuid
            // if the field already has a value set by the user in GLPI.
            // Only fill in fields that are currently EMPTY (helping complete the record).
            // Model is matched-only, never forced.
            $glpi_id = (int) $matched_row['id'];
            $update  = ['id' => $glpi_id];

            // Only set uuid (MAC) if currently empty in GLPI
            if (!empty($mac) && empty(trim($matched_row['uuid'] ?? ''))) {
                $update['uuid'] = $mac;
            }
            // Only set serial if currently empty in GLPI
            if (!empty($serial) && empty(trim($matched_row['serial'] ?? ''))) {
                $update['serial'] = $serial;
            }
            // Model: only fill if not already set
            if ($model_id > 0 && empty((int) ($matched_row[$model_field] ?? 0))) {
                $update[$model_field] = $model_id;
            }

            $outcome = 'unchanged';
            if (count($update) > 1) {
                $changedFields = array_map('strval', array_diff(array_keys($update), ['id']));
                if ($obj->update($update)) {
                    $outcome = 'updated';
                    Utils::log(sprintf(
                        'ASSET UPDATED %s #%d — %s — fields=%s',
                        $itemtype,
                        $glpi_id,
                        $name,
                        implode(',', $changedFields),
                    ));
                } else {
                    $outcome = 'update_failed';
                    Utils::warning("ASSET UPDATE failed for {$itemtype} #{$glpi_id} ({$name})");
                }
            }
            return $glpi_id;
        }

        // New asset — set name from GDMS, no comment or description
        $add_data = [
            'name'        => $name,
            'entities_id' => $entities_id,
        ];
        if (!empty($mac)) {
            $add_data['uuid']   = $mac;
        }
        if (!empty($serial)) {
            $add_data['serial'] = $serial;
        }
        if ($model_id > 0) {
            $add_data[$model_field] = $model_id;
        }

        $new_id = (int) $obj->add($add_data);
        if ($new_id > 0) {
            $outcome = 'created';
            Utils::log("ASSET CREATED {$itemtype} #{$new_id} — {$name} (MAC:{$mac} SN:{$serial})");
        } else {
            $outcome = 'create_failed';
            Utils::warning("ASSET CREATE failed for {$itemtype} — {$name} (MAC:{$mac} SN:{$serial})");
        }
        return $new_id;
    }

    // -----------------------------------------------------------------------
    // Open an offline incident ticket and link the asset as an element.
    // Skips creation if an open GDMS ticket already exists for this asset.
    // -----------------------------------------------------------------------
    /** Resolve the configured ITIL category; never block ticket creation. */
    private static function getConfiguredTicketCategory(array $config, int $entities_id, string $itemtype): int
    {
        $key = $itemtype === 'Phone' ? 'ticket_category_telephony_id' : 'ticket_category_network_id';
        $category_id = (int) ($config[$key] ?? 0);
        return $category_id > 0
            ? Config::validateTicketCategoryId($category_id, $entities_id)
            : 0;
    }

    /** Resolve the configured GLPI request source for an automatically generated ticket. */
    private static function getConfiguredRequestType(array $config, int $entities_id): int
    {
        $request_type_id = (int) ($config['ticket_requesttype_id'] ?? 0);
        $request_type_id = $request_type_id > 0
            ? Config::validateRequestTypeId($request_type_id, $entities_id)
            : 0;

        return $request_type_id > 0
            ? $request_type_id
            : Config::ensureGdmsRequestType();
    }

    private static function createWanDownTicket(
        string $deviceName,
        string $mac,
        string $serial,
        int    $entities_id,
        string $itemtype,
        int    $glpi_id,
        string $portSilk,
        string $wanName      = '',
        string $network      = '',
        string $reason       = 'link_down', // 'link_down' | 'no_internet'
        string $failoverWan  = '',           // name of WAN that took over, if detected
    ): void {

        // Application lock — prevents race conditions when concurrent syncs
        // attempt to open a WAN ticket for the same port at the same time.
        $lock_name = 'gdmsinteg_' . substr(md5("wan_{$reason}_{$itemtype}_{$glpi_id}_{$portSilk}"), 0, 24);
        $lock_token = Utils::acquireLock($lock_name, 300);
        if ($lock_token === null) {
            Utils::log("GDMS: WAN ticket lock is busy for {$deviceName} {$portSilk}; another worker owns it.");
            return;
        }
        if ($lock_token === false) {
            Utils::warning("GDMS: Could not acquire WAN ticket lock for {$deviceName} {$portSilk} because the database operation failed.");
            return;
        }

        try {
            // Duplicate guard: check for existing open WAN ticket for same port
            $existing = new \Item_Ticket();
            // Marker includes reason so link-down and no-internet are tracked as separate tickets
            $marker   = $reason === 'no_internet' ? "[GDMS-WAN-NOINET:{$portSilk}]" : "[GDMS-WAN:{$portSilk}]";
            foreach ($existing->find(['itemtype' => $itemtype, 'items_id' => $glpi_id]) as $link) {
                $t = new \Ticket();
                if ($t->getFromDB($link['tickets_id'])) {
                    $open = [\Ticket::INCOMING, \Ticket::ASSIGNED, \Ticket::PLANNED, \Ticket::WAITING];
                    if (in_array((int) $t->fields['status'], $open) && str_contains($t->fields['name'], $marker)) {
                        Utils::log("GDMS: WAN ticket already open for {$deviceName} {$portSilk} — skipping");
                        return;
                    }
                }
            }
            $now      = gmdate('Y-m-d H:i:s');
            $wanLabel = $wanName !== '' ? " ({$wanName})" : '';
            $isNoInet = ($reason === 'no_internet');
            $eventDesc = $isNoInet
                ? __('WAN link is up but internet connectivity was lost (ISP / PPPoE failure).', 'gdmsintegration')
                : __('WAN port physical link went down.', 'gdmsintegration');

            $rows = [
                ['label' => __('MAC', 'gdmsintegration'), 'value' => strtoupper($mac)],
                ['label' => __('Serial', 'gdmsintegration'), 'value' => strtoupper($serial) ?: __('N/A', 'gdmsintegration')],
                ['label' => __('Network', 'gdmsintegration'), 'value' => $network ?: __('N/A', 'gdmsintegration')],
                ['label' => __('Detected', 'gdmsintegration'), 'value' => $now],
            ];
            if ($failoverWan !== '') {
                $rows[] = [
                    'label' => __('Failover', 'gdmsintegration'),
                    'value' => __('Active', 'gdmsintegration') . ' → ' . $failoverWan,
                ];
            }

            $content = Utils::buildTicketHtml(
                sprintf('%s — %s %s%s', $deviceName, __('WAN port', 'gdmsintegration'), $portSilk, $wanLabel),
                $eventDesc,
                $rows,
                __('This ticket was automatically generated by the GDMS Integration plugin.', 'gdmsintegration'),
                $marker,
            );
            $ticket  = new \Ticket();
            // Resolve tech and use asset's own entity for the ticket location
            $tech_id       = 0;
            $asset_user_id = 0;
            $locations_id  = 0;
            if ($glpi_id > 0) {
                $assetObj = new $itemtype();
                if ($assetObj->getFromDB($glpi_id)) {
                    $tech_id       = (int) ($assetObj->fields['users_id_tech'] ?? 0);
                    $asset_user_id = (int) ($assetObj->fields['users_id']      ?? 0);
                    $entities_id   = (int) ($assetObj->fields['entities_id']   ?? $entities_id);
                    $locations_id  = (int) ($assetObj->fields['locations_id']  ?? 0);
                }
            }
            $cfg_req      = Config::getConfigByEntity($entities_id);
            $ticket_category_id = self::getConfiguredTicketCategory($cfg_req, $entities_id, $itemtype);
            $ticket_requesttype_id = self::getConfiguredRequestType($cfg_req, $entities_id);
            // Asset's assigned user takes priority over the entity-level default requester
            $requester_id = $asset_user_id > 0
                ? $asset_user_id
                : (int) ($cfg_req['ticket_requester_id'] ?? 0);
            $ticketSuffix = $isNoInet ? __('No Internet', 'gdmsintegration') : __('Link Down', 'gdmsintegration');

            $ticket_data = [
                'name'        => sprintf('[GDMS] %s — WAN %s%s: %s %s', $deviceName, $portSilk, $wanLabel, $ticketSuffix, $marker),
                'content'     => $content,
                'entities_id' => $entities_id,
                'urgency'     => 4,
                'impact'      => 4,
                'priority'    => 4,
                'type'        => \Ticket::INCIDENT_TYPE,
                'requesttypes_id' => $ticket_requesttype_id,
                'status'      => ($tech_id > 0) ? \Ticket::ASSIGNED : \Ticket::INCOMING,
            ];
            if ($ticket_category_id > 0) {
                $ticket_data['itilcategories_id'] = $ticket_category_id;
            }
            if ($locations_id > 0) {
                $ticket_data['locations_id'] = $locations_id;
            }
            if ($tech_id > 0) {
                $ticket_data['_actors']['assign'] = [
                    ['itemtype' => 'User', 'items_id' => $tech_id, 'use_notification' => 1],
                ];
            }
            if ($requester_id > 0) {
                $ticket_data['_actors']['requester'] = [
                    ['itemtype' => 'User', 'items_id' => $requester_id, 'use_notification' => 0],
                ];
            }
            $ticket_id = (int) $ticket->add($ticket_data);
            if ($ticket_id > 0) {
                (new \Item_Ticket())->add(['tickets_id' => $ticket_id, 'itemtype' => $itemtype, 'items_id' => $glpi_id, '_disablenotif' => true]);
                $tech_info = $tech_id > 0 ? " | assigned→user#{$tech_id}" : '';
                Utils::log("GDMS: WAN ticket #{$ticket_id} → {$deviceName} port {$portSilk} | entity={$entities_id}{$tech_info}");
            }
        } finally {
            Utils::releaseLock($lock_name, $lock_token);
        }
    }


    // -----------------------------------------------------------------------
    // Auto-resolve an open WAN ticket when the port recovers.
    // -----------------------------------------------------------------------
    private static function resolveWanTicket(
        string $deviceName,
        string $portSilk,
        string $reason,
        string $itemtype,
        int    $glpi_id,
    ): void {
        $marker   = $reason === 'no_internet'
            ? "[GDMS-WAN-NOINET:{$portSilk}]"
            : "[GDMS-WAN:{$portSilk}]";

        $existing = new \Item_Ticket();
        foreach ($existing->find(['itemtype' => $itemtype, 'items_id' => $glpi_id]) as $link) {
            $t = new \Ticket();
            if (!$t->getFromDB($link['tickets_id'])) {
                continue;
            }
            $open = [\Ticket::INCOMING, \Ticket::ASSIGNED, \Ticket::PLANNED, \Ticket::WAITING];
            if (!in_array((int) $t->fields['status'], $open)) {
                continue;
            }
            if (!str_contains($t->fields['name'], $marker)) {
                continue;
            }

            $followup = new \ITILFollowup();
            $followup->add([
                'itemtype'      => 'Ticket',
                'items_id'      => $link['tickets_id'],
                'content'       => Utils::ticketHtmlNote(sprintf(
                    str_replace('**', '', __('✅ WAN port **%s** on **%s** has recovered — link up and internet connectivity confirmed as of %s. Ticket auto-resolved by GDMS Integration.', 'gdmsintegration')),
                    $portSilk,
                    $deviceName,
                    gmdate('Y-m-d H:i:s'),
                )),
                'is_private'    => 0,
                '_disablenotif' => true,
            ]);
            $t->update(['id' => $link['tickets_id'], 'status' => \Ticket::SOLVED]);
            Utils::log(
                "GDMS: WAN ticket #{$link['tickets_id']} auto-resolved — {$deviceName} port {$portSilk} recovered",
            );
        }
    }

    private static function createOfflineTicket(
        string $name,
        string $mac,
        string $serial,
        int    $entities_id,
        string $itemtype,
        int    $glpi_id,
        string $ip         = '',
        string $network    = '',
        string $firmware   = '',
        int    $uptime_sec = 0,
        string $private_ip = '',
    ): void {

        // ── Idempotency: application lock prevents duplicate tickets when two
        //    concurrent syncs (e.g. two users refreshing the dashboard at the
        //    same time) both pass the open-ticket check simultaneously. ──────
        $lock_name = 'gdmsinteg_' . substr(md5("offline_{$itemtype}_{$glpi_id}"), 0, 24);
        $lock_token = Utils::acquireLock($lock_name, 300);
        if ($lock_token === null) {
            Utils::log("GDMS: Offline ticket lock is busy for {$name}; another worker owns it.");
            return;
        }
        if ($lock_token === false) {
            Utils::warning("GDMS: Could not acquire offline ticket lock for {$name} because the database operation failed.");
            return;
        }

        try {
            // Guard: skip if there is already an open [GDMS] ticket linked to this asset.
            // This check runs inside the advisory lock so only one process reaches it at a time.
            $existing = new \Item_Ticket();
            $linked   = $existing->find(['itemtype' => $itemtype, 'items_id' => $glpi_id]);
            foreach ($linked as $link_row) {
                $t = new \Ticket();
                if ($t->getFromDB($link_row['tickets_id'])) {
                    $open_statuses = [\Ticket::INCOMING, \Ticket::ASSIGNED, \Ticket::PLANNED, \Ticket::WAITING];
                    if (in_array((int) $t->fields['status'], $open_statuses)
                        && str_contains($t->fields['name'], '[GDMS]')
                        && !str_contains($t->fields['name'], '— WAN ')) {
                        Utils::log(
                            "GDMS: \Ticket already open for {$name} (#" . $link_row['tickets_id'] . ") — skipping",
                        );
                        return;
                    }
                }
            }

            // Use the asset's own entity so the ticket lands in the correct location.
            $tech_id      = 0;
            $asset_user_id = 0;
            $locations_id = 0;
            if ($glpi_id > 0) {
                $assetObj = new $itemtype();
                if ($assetObj->getFromDB($glpi_id)) {
                    $tech_id       = (int) ($assetObj->fields['users_id_tech'] ?? 0);
                    $asset_user_id = (int) ($assetObj->fields['users_id']      ?? 0);
                    $entities_id   = (int) ($assetObj->fields['entities_id']   ?? $entities_id);
                    $locations_id  = (int) ($assetObj->fields['locations_id']  ?? 0);
                }
            }

            // Urgency/Impact: routers = high (4), switches / APs / phones = medium (3)
            $isRouter = false;
            if (!empty($mac)) {
                $devState = new Device();
                $stRows   = $devState->find(
                    ['mac' => $mac] + AccessService::entityCriteria(
                        Device::getTable(),
                        $entities_id,
                    ),
                    [],
                    1,
                );
                if (!empty($stRows)) {
                    $m = strtoupper(reset($stRows)['model'] ?? '');
                    $isRouter = (bool) preg_match('/^GWN700[123]/', $m);
                }
            }
            $urgency  = $isRouter ? 4 : 3;
            $impact   = $isRouter ? 4 : 3;
            $priority = $isRouter ? 4 : 3;

            $now       = gmdate('Y-m-d H:i:s');
            $uptimeStr = $uptime_sec > 0
                ? sprintf('%dd %dh %dm', intdiv($uptime_sec, 86400), intdiv($uptime_sec % 86400, 3600), intdiv($uptime_sec % 3600, 60))
                : __('N/A', 'gdmsintegration');

            $content = Utils::buildTicketHtml(
                $name,
                __('went offline and is no longer reachable.', 'gdmsintegration'),
                [
                    ['label' => __('MAC', 'gdmsintegration'), 'value' => strtoupper($mac)],
                    ['label' => __('Serial', 'gdmsintegration'), 'value' => strtoupper($serial) ?: __('N/A', 'gdmsintegration')],
                    ['label' => __('Public IP', 'gdmsintegration'), 'value' => $ip ?: __('N/A', 'gdmsintegration')],
                    ['label' => __('Private IP', 'gdmsintegration'), 'value' => $private_ip ?: __('N/A', 'gdmsintegration')],
                    ['label' => __('Network', 'gdmsintegration'), 'value' => $network ?: __('N/A', 'gdmsintegration')],
                    ['label' => __('Firmware', 'gdmsintegration'), 'value' => $firmware ?: __('N/A', 'gdmsintegration')],
                    ['label' => __('Last uptime', 'gdmsintegration'), 'value' => $uptimeStr],
                    ['label' => __('Detected', 'gdmsintegration'), 'value' => $now],
                ],
                __('This ticket was automatically generated by the GDMS Integration plugin.', 'gdmsintegration'),
            );

            $cfg_req      = Config::getConfigByEntity($entities_id);
            // Use the same configured ITIL category as WAN incidents. This keeps
            // automatically generated offline tickets classified consistently
            // without changing the existing category configuration.
            $ticket_category_id = self::getConfiguredTicketCategory($cfg_req, $entities_id, $itemtype);
            $ticket_requesttype_id = self::getConfiguredRequestType($cfg_req, $entities_id);

            // Asset's assigned user takes priority over the entity-level default requester
            $requester_id = $asset_user_id > 0
                ? $asset_user_id
                : (int) ($cfg_req['ticket_requester_id'] ?? 0);

            $ticket_data = [
                'name'        => sprintf('[GDMS] %s: %s', __('Device Offline', 'gdmsintegration'), $name),
                'content'     => $content,
                'entities_id' => $entities_id,
                'urgency'     => $urgency,
                'impact'      => $impact,
                'priority'    => $priority,
                'type'        => \Ticket::INCIDENT_TYPE,
                'requesttypes_id' => $ticket_requesttype_id,
                'status'      => ($tech_id > 0) ? \Ticket::ASSIGNED : \Ticket::INCOMING,
            ];
            if ($locations_id > 0) {
                $ticket_data['locations_id'] = $locations_id;
            }
            if ($ticket_category_id > 0) {
                $ticket_data['itilcategories_id'] = $ticket_category_id;
            }
            if ($tech_id > 0) {
                $ticket_data['_actors']['assign'] = [
                    ['itemtype' => 'User', 'items_id' => $tech_id, 'use_notification' => 1],
                ];
            }
            if ($requester_id > 0) {
                $ticket_data['_actors']['requester'] = [
                    ['itemtype' => 'User', 'items_id' => $requester_id, 'use_notification' => 0],
                ];
            }

            $ticket    = new \Ticket();
            $ticket_id = (int) $ticket->add($ticket_data);

            if ($ticket_id > 0) {
                (new \Item_Ticket())->add([
                    'tickets_id'    => $ticket_id,
                    'itemtype'      => $itemtype,
                    'items_id'      => $glpi_id,
                    '_disablenotif' => true,
                ]);
                $tech_info = $tech_id > 0 ? " | assigned→user#{$tech_id}" : '';
                Utils::log(sprintf(
                    "GDMS: Ticket #%d created → [GDMS] Device Offline: %s | linked to %s #%d | entity=%d%s",
                    $ticket_id,
                    $name,
                    $itemtype,
                    $glpi_id,
                    $entities_id,
                    $tech_info,
                ));
            }
        } finally {
            // Always release the advisory lock, even if an exception was thrown
            Utils::releaseLock($lock_name, $lock_token);
        }
    }

    // -----------------------------------------------------------------------
    // Re-open or note recovery — add a followup to open offline ticket when
    // device comes back online and close it automatically.
    // -----------------------------------------------------------------------
    private static function resolveOfflineTicket(
        string $name,
        string $itemtype,
        int    $glpi_id,
    ): void {
        $existing = new \Item_Ticket();
        $linked   = $existing->find(['itemtype' => $itemtype, 'items_id' => $glpi_id]);
        foreach ($linked as $link_row) {
            $t = new \Ticket();
            if (!$t->getFromDB($link_row['tickets_id'])) {
                continue;
            }
            $open = [\Ticket::INCOMING, \Ticket::ASSIGNED, \Ticket::PLANNED, \Ticket::WAITING];
            if (!in_array((int) $t->fields['status'], $open)) {
                continue;
            }
            if (!str_contains($t->fields['name'], '[GDMS]')) {
                continue;
            }
            if (str_contains($t->fields['name'], '— WAN ')) {
                continue;
            } // skip WAN tickets

            // Add followup noting recovery
            $followup = new \ITILFollowup();
            $followup->add([
                'itemtype'        => 'Ticket',
                'items_id'        => $link_row['tickets_id'],
                'content'         => Utils::ticketHtmlNote(sprintf(
                    str_replace('**', '', __('✅ Device **%s** is back online as of %s. Ticket auto-resolved by GDMS Integration.', 'gdmsintegration')),
                    $name,
                    gmdate('Y-m-d H:i:s'),
                )),
                'is_private'      => 0,
                '_disablenotif'   => true,
            ]);

            // Close the ticket
            $t->update([
                'id'     => $link_row['tickets_id'],
                'status' => \Ticket::SOLVED,
            ]);

            Utils::log(
                "GDMS: Ticket #{$link_row['tickets_id']} auto-resolved — {$name} back online",
            );
        }
    }

    // -----------------------------------------------------------------------
    // Build asset caches from both \NetworkEquipment and Phone
    // Returns [$mac_cache, $serial_cache]
    // Each entry carries '_itemtype' so we know where the asset lives.
    // -----------------------------------------------------------------------
    private static function buildAssetCaches(int $entities_id): array
    {
        $mac_cache    = [];
        $serial_cache = [];
        $name_cache   = [];

        // Keep matching inside the entity being synchronized. A same-name or
        // same-identifier asset in another entity must never be silently reused.
        foreach (['NetworkEquipment', 'Phone'] as $itemtype) {
            $obj  = new $itemtype();
            $rows = $obj->find(['entities_id' => $entities_id], [], 0);

            foreach ($rows as $row) {
                $row['_itemtype'] = $itemtype;

                // Index by uuid (MAC address)
                if (!empty($row['uuid'])) {
                    $key = strtolower(trim($row['uuid']));
                    if (!isset($mac_cache[$key])) {
                        $mac_cache[$key] = $row;
                    }
                }
                // Also index by MAC-like patterns in otherserial or contact fields
                foreach (['serial', 'otherserial'] as $sf) {
                    if (!empty($row[$sf])) {
                        $key = strtolower(trim($row[$sf]));
                        if (!isset($serial_cache[$key])) {
                            $serial_cache[$key] = $row;
                        }
                    }
                }
                // Name index (normalized)
                if (!empty($row['name'])) {
                    $key = strtolower(trim(preg_replace('/\s+/', ' ', $row['name'])));
                    if (!isset($name_cache[$key])) {
                        $name_cache[$key] = $row;
                    }
                }
            }
        }

        return [$mac_cache, $serial_cache, $name_cache];
    }

    // -----------------------------------------------------------------------
    // Build model name → ID cache from a GLPI model table
    // -----------------------------------------------------------------------
    private static function buildModelCache(string $itemtype): array
    {
        $cache = [];
        $model = new $itemtype();
        foreach ($model->find() as $m) {
            $cache[strtolower(trim($m['name']))] = (int) $m['id'];
        }
        return $cache;
    }

    // -----------------------------------------------------------------------
    // History cleanup (60-day retention)
    // -----------------------------------------------------------------------
    // -----------------------------------------------------------------------
    // Mark devices no longer returned by the API as offline
    // -----------------------------------------------------------------------
    private static function markRemovedDevicesOffline(array $seen_macs, string $ts, int $entities_id = 0): int
    {
        global $DB;

        $device  = new Device();
        $history = new History();

        $query = [
            'SELECT' => ['id', 'mac', 'cloud_name'],
            'FROM'   => Device::getTable(),
            'WHERE'  => ['entities_id' => $entities_id],
        ];
        // Filter by entity so that syncing one entity never purges another entity's device state.
        // Root synchronization (entity 0) intentionally handles only root/legacy rows.

        $all_rows = $DB->request($query);

        $removed = 0;
        foreach ($all_rows as $row) {
            $mac = strtolower($row['mac']);
            if (in_array($mac, $seen_macs, true)) {
                continue; // Device is still in the cloud account — nothing to do
            }

            // Device was not returned by the API this cycle — the user removed it
            // from their cloud account (or moved it between networks temporarily).
            // Action: delete the plugin state record and its history entirely.
            // No ticket is opened — this is a deliberate administrative action.
            // If the device is re-added to the cloud in the future, the next sync
            // will insert it fresh and re-link it to the existing GLPI asset by
            // serial / MAC match.
            $name = $row['cloud_name'] ?? $mac;
            Utils::log(
                "  REMOVED {$mac} ({$name}): not returned by API — deleting plugin state (no ticket)",
            );

            // Scope permanent deletion to the entity being synchronized. A MAC may
            // exist in multiple entities; removing it from one cloud account must
            // never delete another entity's state or history.
            $device->deleteByCriteria([
                'mac'         => $mac,
                'entities_id' => $entities_id,
            ], 1); // purge=1
            $history->deleteByCriteria([
                'mac'         => $mac,
                'entities_id' => $entities_id,
            ], 1); // purge=1
            $removed++;
        }
        return $removed;
    }

    public static function cleanupHistory(): void
    {
        // Use \CommonDBTM::deleteByCriteria() — GLPI ORM, no raw SQL.
        // The second parameter (1) enables purge (permanent delete, not trashbin).
        $history = new History();
        $history->deleteByCriteria(
            ['date' => ['<', gmdate('Y-m-d H:i:s', strtotime('-60 days'))]],
            1,
        );
    }

    // -----------------------------------------------------------------------
    // Uptime / SLA helpers — used by dashboard
    // -----------------------------------------------------------------------

    /**
     * Batch version — single DB query for all MACs. Returns [mac => float].
     */
    public static function calculateUptimeBatch(array $macs, ?int $entities_id = null): array
    {
        if (empty($macs)) {
            return [];
        }
        global $DB;

        // Aggregate in SQL instead of loading every history row into PHP. With
        // frequent syncs the history table can contain hundreds of thousands of
        // rows; the dashboard needs only two counters per device.
        $normalizedMacs = [];
        foreach ($macs as $mac) {
            $normalized = strtolower(trim((string) $mac));
            if ($normalized !== '') {
                $normalizedMacs[$normalized] = $normalized;
            }
        }
        $criteriaMacs = array_values(array_unique(array_merge(
            array_map(static fn($mac): string => (string) $mac, $macs),
            array_values($normalizedMacs),
        )));
        $criteria = ['mac' => $criteriaMacs];
        if ($entities_id !== null) {
            $criteria += AccessService::entityCriteria(
                History::getTable(),
                $entities_id,
            );
        }
        $rows = $DB->request([
            'SELECT' => [
                new QueryExpression('LOWER(`mac`)', 'mac_normalized'),
                QueryFunction::count('id', false, 'total'),
                new QueryExpression("SUM(CASE WHEN `status` = 'online' THEN 1 ELSE 0 END)", 'online'),
            ],
            'FROM'    => History::getTable(),
            'WHERE'   => $criteria,
            'GROUPBY' => ['mac_normalized'],
        ]);
        $total   = [];
        $online  = [];
        foreach ($rows as $row) {
            $key = (string) ($row['mac_normalized'] ?? '');
            if ($key === '') {
                continue;
            }
            $total[$key] = (int) ($row['total'] ?? 0);
            $online[$key] = (int) ($row['online'] ?? 0);
        }
        $result = [];
        foreach ($macs as $mac) {
            $originalKey = (string) $mac;
            $normalizedKey = strtolower(trim($originalKey));
            $t = $total[$normalizedKey] ?? 0;
            $result[$originalKey] = $t > 0 ? round(($online[$normalizedKey] ?? 0) / $t * 100, 2) : 0.0;
        }
        return $result;
    }

    public static function calculateUptime(string $mac, ?int $entities_id = null): float
    {
        $result = self::calculateUptimeBatch([$mac], $entities_id);
        return (float) ($result[$mac] ?? 0.0);
    }

    public static function slaLabel(float $uptime): string
    {
        if ($uptime >= 99.9) {
            return __('Gold', 'gdmsintegration');
        }
        if ($uptime >= 99.0) {
            return __('Silver', 'gdmsintegration');
        }
        if ($uptime >= 95.0) {
            return __('Bronze', 'gdmsintegration');
        }
        return __('Critical', 'gdmsintegration');
    }


    /** @param array<int, array<string, mixed>|string> $tickets */
    private static function hasExactGwnAlertMarker(array $tickets, string $marker): bool
    {
        foreach ($tickets as $ticket) {
            $name = is_array($ticket)
                ? (string) ($ticket['name'] ?? '')
                : (is_string($ticket) ? $ticket : '');
            if ($name !== '' && str_contains($name, $marker)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Create deduplicated tickets for actionable GWN cloud alerts. Offline/WAN
     * transitions remain owned by the existing state/WAN ticket engine. Unknown
     * source severity codes are surfaced at normal priority instead of discarded.
     *
     * @param array<string, mixed> $config
     * @param non-empty-array<int, int> $networkIds
     */
    private static function syncGwnAlertTickets(array $config, int $entities_id, array $networkIds): void
    {
        global $DB;

        if ((int) ($config['gwn_alert_tickets_enabled'] ?? 1) !== 1 || !class_exists('Ticket')) {
            return;
        }

        $assets = [];
        foreach (['NetworkEquipment', 'Phone'] as $itemtype) {
            $assetObject = new $itemtype();
            foreach ($assetObject->find(['entities_id' => $entities_id]) as $assetRow) {
                $mac = strtolower(str_replace([':', '-'], '', (string) ($assetRow['uuid'] ?? '')));
                if ($mac !== '') {
                    $assets[$mac] = [$itemtype, (int) $assetRow['id'], (string) ($assetRow['name'] ?? '')];
                }
            }
        }

        $alertsByNetwork = API::gwnGetAlertsBatch($config, $networkIds, 50);
        $minimumTimestampMs = (time() - (self::GWN_ALERT_TICKET_MAX_AGE_DAYS * 86400)) * 1000;

        // Load only ticket names, and only if this batch contains an actionable alert.
        // A null value distinguishes "not queried yet" from a completed empty result.
        /** @var list<string>|null $existingGwnAlertNames */
        $existingGwnAlertNames = null;

        foreach ($networkIds as $networkId) {
            $alerts = $alertsByNetwork[(int) $networkId] ?? [];
            foreach ($alerts as $alert) {
                $severity = strtolower(trim((string) ($alert['severity'] ?? 'unknown')));
                if (!in_array($severity, ['critical', 'warning', 'unknown'], true)) {
                    continue;
                }

                $category = strtolower(trim((string) ($alert['category'] ?? '')));
                $description = trim((string) ($alert['description'] ?? ''));
                if (str_contains($category, 'offline')
                    || str_contains(strtolower($description), 'offline')
                    || str_contains($category, 'wan')) {
                    continue;
                }

                $alertId = preg_replace('/[^A-Za-z0-9_.:-]/', '', (string) ($alert['id'] ?? ''));
                if ($alertId === '') {
                    Utils::log(
                        'GWN alert skipped for ticketing: no stable alert ID (network ' . (int) $networkId . ').',
                    );
                    continue;
                }

                $createdAtMs = (int) ($alert['createTime'] ?? 0);
                if ($createdAtMs > 0 && $createdAtMs < $minimumTimestampMs) {
                    Utils::debug(
                        'GWN historical alert ignored for automatic ticketing: network=' . (int) $networkId
                        . ' id=' . $alertId . ' age_limit_days=' . self::GWN_ALERT_TICKET_MAX_AGE_DAYS,
                    );
                    continue;
                }

                $marker = '[GWN-ALERT:' . $alertId . ']';

                if ($existingGwnAlertNames === null) {
                    // Select the single field needed for exact marker matching. The
                    // constant LIKE pattern narrows candidates without interpreting
                    // underscores or percent signs in provider alert IDs as wildcards.
                    $historyTicketRows = $DB->request([
                        'SELECT' => 'name',
                        'FROM' => \Ticket::getTable(),
                        'WHERE' => [
                            'entities_id' => $entities_id,
                            'name' => ['LIKE', '%[GWN-ALERT:%]%'],
                        ],
                    ]);
                    $existingGwnAlertNames = [];
                    foreach ($historyTicketRows as $existingTicket) {
                        if (is_array($existingTicket) && isset($existingTicket['name'])) {
                            $existingGwnAlertNames[] = (string) $existingTicket['name'];
                        }
                    }
                    unset($historyTicketRows);
                }

                // Search all statuses and compare the constant-pattern candidates
                // against the complete marker in PHP, not with SQL LIKE semantics.
                if (self::hasExactGwnAlertMarker($existingGwnAlertNames, $marker)) {
                    continue;
                }

                $macKey = strtolower(str_replace([':', '-'], '', (string) ($alert['deviceMac'] ?? '')));
                $asset = $assets[$macKey] ?? null;
                $deviceName = trim((string) ($alert['deviceName'] ?? '')) ?: ($asset[2] ?? 'Grandstream device');
                $sourceLevel = trim((string) ($alert['severityCode'] ?? ''));
                $severityDisplay = $severity === 'unknown'
                    ? ($sourceLevel !== ''
                        ? sprintf(__('Unknown (source level %s)', 'gdmsintegration'), $sourceLevel)
                        : __('Unknown', 'gdmsintegration'))
                    : $severity;

                $rows = [
                    ['label' => __('Severity', 'gdmsintegration'), 'value' => $severityDisplay],
                    ['label' => __('Category', 'gdmsintegration'), 'value' => $category],
                    ['label' => __('Detail', 'gdmsintegration'), 'value' => $description],
                    ['label' => __('Alert ID', 'gdmsintegration'), 'value' => $alertId],
                ];
                if ($createdAtMs > 0) {
                    $rows[] = [
                        'label' => __('Event time (UTC)', 'gdmsintegration'),
                        'value' => gmdate('Y-m-d H:i:s', (int) floor($createdAtMs / 1000)),
                    ];
                }

                $content = Utils::buildTicketHtml(
                    $deviceName,
                    __('Cloud alert reported by GDMS Networking.', 'gdmsintegration'),
                    $rows,
                    __('This ticket was automatically generated by the GDMS Integration plugin.', 'gdmsintegration'),
                    $marker,
                );

                $ticketCategoryId = $asset
                    ? self::getConfiguredTicketCategory($config, $entities_id, $asset[0])
                    : self::getConfiguredTicketCategory($config, $entities_id, 'NetworkEquipment');
                $requestTypeId = self::getConfiguredRequestType($config, $entities_id);
                // Known critical/warning events keep their established priority.
                // Unknown provider levels are deliberately surfaced at medium priority
                // until the vendor's numeric mapping is confirmed.
                $urgency = $severity === 'critical' ? 5 : ($severity === 'warning' ? 4 : 3);
                $impact = $severity === 'critical' ? 4 : 3;
                $ticketData = [
                    'name' => '[GDMS] ' . $deviceName . ' — ' . ($description ?: $category) . ' ' . $marker,
                    'content' => $content,
                    'entities_id' => $entities_id,
                    'status' => \Ticket::INCOMING,
                    'urgency' => $urgency,
                    'impact' => $impact,
                    'type' => \Ticket::INCIDENT_TYPE,
                    'requesttypes_id' => $requestTypeId,
                ];
                if ($ticketCategoryId > 0) {
                    $ticketData['itilcategories_id'] = $ticketCategoryId;
                }

                // GLPI ticket preparation can retain mutable field state on the object.
                // Use a new instance for every alert so SLA/business-rule calculations
                // cannot inherit values from the previous ticket creation.
                $newTicketObject = new \Ticket();
                $ticketId = (int) $newTicketObject->add($ticketData);
                unset($newTicketObject);
                if ($ticketId > 0) {
                    // Keep same-batch deduplication without caching failed creations.
                    $existingGwnAlertNames[] = (string) $ticketData['name'];
                }
                if ($ticketId > 0 && $asset !== null) {
                    (new \Item_Ticket())->add([
                        'tickets_id' => $ticketId,
                        'itemtype' => $asset[0],
                        'items_id' => $asset[1],
                        '_disablenotif' => true,
                    ]);
                }
                if ($ticketId > 0 && $severity === 'unknown') {
                    Utils::log(
                        'GWN alert ticket #' . $ticketId . ' created at normal priority for unrecognized source level '
                        . ($sourceLevel !== '' ? $sourceLevel : '(missing)') . '; verify provider severity mapping.',
                    );
                }
            }
        }
    }

}
