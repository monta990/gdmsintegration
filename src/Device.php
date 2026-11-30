<?php

namespace GlpiPlugin\Gdmsintegration;

/**
 * GDMS Integration — \GlpiPlugin\Gdmsintegration\Device
 * Tracks last-known status per MAC to detect state transitions.
 */
class Device extends BaseTM
{
    // Override to match exact table name created in setup.php
    public static function getTable($classname = null): string
    {
        return 'glpi_plugin_gdmsintegration_devices';
    }

    public static function getTypeName($nb = 0): string
    {
        return 'GDMS Device State';
    }

    // In-process cache: entity + MAC → row. Populated by primeCache() once per sync cycle.
    private static array $stateCache = [];

    private static function cacheKey(string $mac, ?int $entities_id): string
    {
        return ($entities_id === null ? '*' : (string) $entities_id) . '|' . strtolower(trim($mac));
    }

    public static function primeCache(?int $entities_id = null): void
    {
        self::$stateCache = [];
        $obj = new self();
        $criteria = $entities_id === null ? [] : ['entities_id' => $entities_id];
        foreach ($obj->find($criteria) as $row) {
            self::$stateCache[self::cacheKey((string) ($row['mac'] ?? ''), $entities_id)] = $row;
        }
    }

    /**
     * Read the cached SIP account snapshot for a device without exposing the
     * credential fields removed by API::gdmsSanitizeSipPayload().
     *
     * @return array{json:string, checked_at:string}
     */
    public function getSipAccountSnapshot(string $mac, ?int $entities_id = null): array
    {
        $key = self::cacheKey($mac, $entities_id);
        $row = self::$stateCache[$key] ?? null;
        if (!is_array($row)) {
            $fresh = new self();
            $criteria = ['mac' => $mac];
            if ($entities_id !== null) {
                $criteria['entities_id'] = $entities_id;
            }
            $rows = $fresh->find($criteria);
            $row = empty($rows) ? [] : reset($rows);
        }

        return [
            'json' => (string) ($row['sip_accounts_json'] ?? ''),
            'checked_at' => (string) ($row['sip_accounts_checked_at'] ?? ''),
        ];
    }

    public function getState(string $mac, ?int $entities_id = null): ?string
    {
        $key = self::cacheKey($mac, $entities_id);
        if (isset(self::$stateCache[$key])) {
            return self::$stateCache[$key]['status'] ?? null;
        }
        $fresh = new self();
        $criteria = ['mac' => $mac];
        if ($entities_id !== null) {
            $criteria['entities_id'] = $entities_id;
        }
        $rows = $fresh->find($criteria);
        if (empty($rows)) {
            return null;
        }
        return reset($rows)['status'] ?? null;
    }

    /**
     * Decide whether a persisted PBX MAC needs to change when the account refresh
     * is unavailable but inventory supplies a SIP server identity.
     *
     * A null result means preserve the stored value; an empty string explicitly
     * clears it. The last successful account-info result remains authoritative,
     * including while a later refresh is retried.
     */
    public static function resolvePbxMacUpdate(
        string $storedSipServer,
        string $incomingSipServer,
        string $incomingPbxMac,
        ?bool $accountsInfoAuthoritative,
        int $sipServerCount,
        string $storedPbxMac = '',
    ): ?string {
        if ($sipServerCount > 1) {
            return '';
        }
        if ($accountsInfoAuthoritative === true) {
            return trim($incomingPbxMac);
        }
        $incomingPbxMac = trim($incomingPbxMac);
        if ($incomingPbxMac !== '') {
            return $incomingPbxMac;
        }
        $incomingHost = self::normalizeSipServerHost($incomingSipServer);
        $storedHost = self::normalizeSipServerHost($storedSipServer);
        if ($incomingHost !== '' && $incomingHost !== $storedHost) {
            $incomingServerPbxMac = Service\PbxAssociationResolver::sipServerPbxMac($incomingSipServer);
            $storedPbxMac = Service\PbxAssociationResolver::normalizeMac($storedPbxMac);
            if ($incomingServerPbxMac !== '') {
                // A RemoteConnect hostname is replacement identity evidence, not
                // an unrelated host. Keep an identical PBX and update a changed one.
                return $incomingServerPbxMac === $storedPbxMac ? null : $incomingServerPbxMac;
            }
            return '';
        }
        return null;
    }

    private static function normalizeSipServerHost(string $server): string
    {
        $server = Service\PbxAssociationResolver::safeSipServer($server);
        if ($server === '') {
            return '';
        }
        if (str_starts_with($server, '[') && str_contains($server, ']')) {
            $server = substr($server, 1, strpos($server, ']') - 1);
        } elseif (substr_count($server, ':') === 1) {
            [$server] = explode(':', $server, 2);
        }
        return strtolower(rtrim(trim($server), '.'));
    }

    /**
     * Keep the last known local address when GDMS omits it or returns malformed data.
     * A new valid address always replaces the stored value.
     *
     * @param array<string, mixed> $existingRow
     */
    private static function effectivePrivateIp(string $incoming, array $existingRow): string
    {
        $incoming = trim($incoming);
        if ($incoming !== '' && filter_var($incoming, FILTER_VALIDATE_IP) !== false) {
            return $incoming;
        }

        $previous = trim((string) ($existingRow['private_ip'] ?? ''));
        return $previous !== '' && filter_var($previous, FILTER_VALIDATE_IP) !== false ? $previous : '';
    }

    public function saveStateWithNetwork(
        string $mac,
        string $status,
        string $network_name,
        string $ip             = '',
        string $firmware       = '',
        int    $uptime_sec     = 0,
        string $sn_cloud       = '',
        int    $network_id     = 0,
        string $wan_ports_json = '',
        string $model          = '',
        string $cloud_name     = '',
        int    $clients        = 0,
        int    $usage_bytes    = 0,
        int    $upload_bytes   = 0,
        int    $download_bytes = 0,
        int    $channel_2g     = 0,
        int    $channel_5g     = 0,
        ?string $first_seen    = null,
        ?string $last_seen     = null,
        string $mgmt_ip         = '',
        ?string $firmware_latest = '',
        string $sip_status      = '',
        int    $entities_id     = 0,
        string $ipv6            = '',
        string $private_ip      = '',
        string $sip_extension   = '',
        string $location        = '',
        int    $dnd             = 0,
        int    $is_synchronized = 0,
        string $sync_failure_msg = '',
        int    $scheduled_task  = 0,
        string $pbx_mac          = '',
        string $sip_server        = '',
        ?string $sip_accounts_json = null,
        ?string $sip_accounts_checked_at = null,
        ?bool $sip_accounts_info_authoritative = null,
        int $sip_server_count = 0,
    ): bool {
        $cache_key = self::cacheKey($mac, $entities_id);
        // Use in-process cache to skip a DB round-trip when primeCache() was called
        if (isset(self::$stateCache[$cache_key])) {
            $cached = self::$stateCache[$cache_key];
            $rows   = [$cached['id'] => $cached];
        } else {
            $rows = $this->find(['mac' => $mac, 'entities_id' => $entities_id]);
        }
        $existingRow = !empty($rows) ? reset($rows) : [];
        $private_ip = self::effectivePrivateIp($private_ip, is_array($existingRow) ? $existingRow : []);
        if ($sip_accounts_info_authoritative !== true && $sip_server === '') {
            $sip_server = (string) ($existingRow['sip_server'] ?? '');
        }
        if ($sip_accounts_info_authoritative !== true && $sip_extension === '') {
            $sip_extension = (string) ($existingRow['sip_extension'] ?? '');
        }

        $data = [
            'status'          => $status,
            'network_name'    => $network_name,
            'network_id'      => $network_id,
            'ip'              => $ip,
            'firmware'        => $firmware,
            'uptime_sec'      => $uptime_sec,
            'sn_cloud'        => $sn_cloud,
            'wan_ports_json'  => $wan_ports_json,
            'model'           => $model,
            'cloud_name'      => $cloud_name,
            'clients'         => $clients,
            'usage_bytes'     => $usage_bytes,
            'upload_bytes'    => $upload_bytes,
            'download_bytes'  => $download_bytes,
            'channel_2g'      => $channel_2g,
            'channel_5g'      => $channel_5g,
            'mgmt_ip'         => $mgmt_ip,
            'sip_status'      => $sip_status,
            'ipv6'            => $ipv6,
            'private_ip'      => $private_ip,
            'sip_extension'   => $sip_extension,
            'sip_server'      => $sip_server,
            'location'        => $location,
            'dnd'             => $dnd,
            'is_synchronized' => $is_synchronized,
            'sync_failure_msg' => $sync_failure_msg,
            'scheduled_task'  => $scheduled_task,
        ];
        if ($firmware_latest !== null) {
            $data['firmware_latest'] = $firmware_latest;
        }
        $pbxMacUpdate = self::resolvePbxMacUpdate(
            (string) ($existingRow['sip_server'] ?? ''),
            $sip_server,
            $pbx_mac,
            $sip_accounts_info_authoritative,
            $sip_server_count,
            (string) ($existingRow['pbx_mac'] ?? ''),
        );
        if ($pbxMacUpdate !== null) {
            $data['pbx_mac'] = $pbxMacUpdate;
        }
        if ($sip_accounts_json !== null) {
            $data['sip_accounts_json'] = $sip_accounts_json;
        }
        if ($sip_accounts_checked_at !== null) {
            $data['sip_accounts_checked_at'] = $sip_accounts_checked_at;
        }
        if ($first_seen !== null) {
            $data['first_seen'] = $first_seen;
        }
        if ($last_seen  !== null) {
            $data['last_seen']  = $last_seen;
        }
        // Only set entities_id when caller knows it (>0) — never overwrite entity set by cron/ajax sync.
        if ($entities_id > 0) {
            $data['entities_id'] = $entities_id;
        }
        if (!empty($rows)) {
            $id  = array_key_first($rows);
            $ok  = (bool) $this->update(array_merge(['id' => $id], $data));
            self::$stateCache[$cache_key] = array_merge($rows[$id], $data, ['id' => $id]);
            return $ok;
        }
        $new_id = (int) $this->add(array_merge(['mac' => $mac, 'entities_id' => $entities_id], $data));
        if ($new_id > 0) {
            self::$stateCache[$cache_key] = array_merge(['mac' => $mac, 'id' => $new_id, 'entities_id' => $entities_id], $data);
        }
        return $new_id > 0;
    }

    public function getWanPortsJson(string $mac, ?int $entities_id = null): string
    {
        // Sync primes this cache once per entity. Reuse the cached snapshot instead
        // of issuing additional reads for every router/port while processing a sync.
        $cache_key = self::cacheKey($mac, $entities_id);
        if (isset(self::$stateCache[$cache_key])) {
            return (string) (self::$stateCache[$cache_key]['wan_ports_json'] ?? '');
        }

        $fresh = new self();
        $criteria = ['mac' => $mac];
        if ($entities_id !== null) {
            $criteria['entities_id'] = $entities_id;
        }
        $rows = $fresh->find($criteria);
        return empty($rows) ? '' : (reset($rows)['wan_ports_json'] ?? '');
    }


    /**
     * 1.6.0: read-only Grandstream diagnostics tab on GLPI assets.
     *
     * The tab is only exposed when the asset is actually linked to a
     * Grandstream device state record for the current entity. This prevents
     * the tab from appearing on unrelated phones/network equipment.
     */
    private static function translateStatus(string $status): string
    {
        $status = strtolower(trim($status));
        return match ($status) {
            'online' => __('Online', 'gdmsintegration'),
            'offline' => __('Offline', 'gdmsintegration'),
            default => $status,
        };
    }

    private static function getLinkedState(\CommonGLPI $item): ?array
    {
        if (!in_array($item::class, ['NetworkEquipment', 'Phone'], true)) {
            return null;
        }

        $mac = strtolower(trim((string) ($item->fields['uuid'] ?? '')));
        $entity = (int) ($item->fields['entities_id'] ?? 0);
        if ($mac === '' || !\Session::haveAccessToEntity($entity)) {
            return null;
        }

        $o = new self();
        $found = $o->find([
            'mac' => $mac,
            'entities_id' => $entity,
        ]);

        return empty($found) ? null : reset($found);
    }

    public function getTabNameForItem(\CommonGLPI $item, $withtemplate = 0): string
    {
        if ($withtemplate || self::getLinkedState($item) === null) {
            return '';
        }

        // Explicit icon: the tab provider is not the same itemtype as the
        // form, so relying on the automatic item icon would be misleading.
        return self::createTabEntry(
            __('Grandstream diagnostics', 'gdmsintegration'),
            0,
            $item::class,
            'ti ti-device-desktop-analytics',
        );
    }

    public static function displayTabContentForItem(\CommonGLPI $item, $tabnum = 1, $withtemplate = 0): bool
    {
        $d = self::getLinkedState($item);
        if ($d === null) {
            echo '<div class="alert alert-info"><i class="ti ti-info-circle me-2"></i>' . __('No Grandstream cloud data linked to this asset.', 'gdmsintegration') . '</div>';
            return true;
        }

        $wan = json_decode((string) ($d['wan_ports_json'] ?? ''), true) ?: [];
        $esc = static fn($v) => htmlspecialchars((string) $v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $fw = trim((string) ($d['firmware'] ?? ''));

        // Prefer the stored private/local address. For devices where GDMS/GWN
        // exposes the management IPv4 separately, use that as the fallback.
        // Deliberately do not fall back to the public IP here: this tab is a
        // local asset diagnostic view.
        $localIp = trim((string) ($d['private_ip'] ?? ''));
        if ($localIp === '') {
            $localIp = trim((string) ($d['mgmt_ip'] ?? ''));
        }

        // Reuse the same availability/SLA calculation used by the NOC dashboard.
        // The previous 0-100 "Health" score was a local heuristic unrelated to
        // the dashboard SLA tiers, which made the diagnostic value ambiguous.
        $availability = Sync::calculateUptime((string) ($d['mac'] ?? ''), (int) ($d['entities_id'] ?? 0));
        $sla = Sync::slaLabel($availability);

        // Only valid IP literals become links. IPv6 addresses are bracketed in URLs.
        // The destination is intentionally HTTPS and opens in a new tab/window;
        // invalid/empty values remain plain text.
        $ipLink = static function ($ip) use ($esc): string {
            $ip = trim((string) $ip);
            if ($ip === '' || filter_var($ip, FILTER_VALIDATE_IP) === false) {
                return $esc($ip);
            }
            $host = str_contains($ip, ':') ? '[' . $ip . ']' : $ip;
            $url = 'https://' . $host;
            return '<a href="' . $esc($url) . '" target="_blank" rel="noopener noreferrer" class="text-decoration-none">' . $esc($ip) . ' <i class="ti ti-external-link ms-1" aria-hidden="true"></i></a>';
        };

        $fields = [
            ['ti ti-activity', __('Status', 'gdmsintegration'), self::translateStatus($d['status'] ?? '')],
            ['ti ti-shield-check', __('SLA', 'gdmsintegration'), $sla],
            ['ti ti-network', __('Network', 'gdmsintegration'), $d['network_name'] ?? ''],
            ['ti ti-network', __('Private IP', 'gdmsintegration'), $localIp, true],
            ['ti ti-device-desktop', __('Firmware', 'gdmsintegration'), $fw],
            ['ti ti-users', __('Clients', 'gdmsintegration'), $d['clients'] ?? 0],
            ['ti ti-chart-line', __('Availability %', 'gdmsintegration'), number_format($availability, 2, '.', '') . '%'],
            ['ti ti-calendar-check', __('Last seen', 'gdmsintegration'), $d['last_seen'] ?? ''],
        ];

        echo '<div class="card">';
        echo '<div class="card-header"><strong><i class="ti ti-device-desktop-analytics me-2"></i>' . __('Grandstream cloud snapshot', 'gdmsintegration') . '</strong></div>';
        echo '<div class="card-body"><div class="row g-3">';
        foreach ($fields as $field) {
            [$icon, $label, $value] = $field;
            $linkIp = !empty($field[3]);
            $value = $value ?: '—';
            echo '<div class="col-md-3">';
            echo '<div class="text-muted small"><i class="' . $esc($icon) . ' me-1"></i>' . $esc($label) . '</div>';
            echo '<div class="fw-semibold">' . ($linkIp && $value !== '—' ? $ipLink($value) : $esc($value)) . '</div>';
            echo '</div>';
        }
        echo '</div>';

        if ($wan) {
            echo '<hr><h5><i class="ti ti-world me-2"></i>' . __('WAN diagnostics', 'gdmsintegration') . '</h5>';
            echo '<div class="table-responsive"><table class="table table-sm"><thead><tr>';
            echo '<th><i class="ti ti-network me-1"></i>' . __('WAN', 'gdmsintegration') . '</th>';
            echo '<th><i class="ti ti-link me-1"></i>' . __('Link', 'gdmsintegration') . '</th>';
            echo '<th><i class="ti ti-world me-1"></i>IP</th>';
            echo '<th><i class="ti ti-router me-1"></i>Gateway</th>';
            echo '<th><i class="ti ti-dns me-1"></i>DNS</th>';
            echo '</tr></thead><tbody>';
            foreach ($wan as $w) {
                if ((int) ($w['role'] ?? 0) !== 1) {
                    continue;
                }
                // Keep WAN state semantics identical to the dashboard/port modal:
                // physical link and Internet connectivity are separate states.
                // A WAN can therefore be physically up while having no Internet.
                $linkUp = (int) ($w['link'] ?? 0) === 1;
                $connectStatus = isset($w['connectStatus']) ? (int) $w['connectStatus'] : -1;
                if (!$linkUp) {
                    $wanState = __('Link down', 'gdmsintegration');
                    $wanStateClass = 'text-muted';
                } elseif ($connectStatus === 1) {
                    $wanState = __('Online', 'gdmsintegration');
                    $wanStateClass = 'text-success';
                } elseif ($connectStatus === 0) {
                    $wanState = __('WAN up, no internet', 'gdmsintegration');
                    $wanStateClass = 'text-warning';
                } else {
                    $wanState = __('WAN up, unknown', 'gdmsintegration');
                    $wanStateClass = 'text-warning';
                }
                echo '<tr>';
                echo '<td>' . $esc($w['wanName'] ?? $w['silk'] ?? $w['id'] ?? 'WAN') . '</td>';
                echo '<td><span class="' . $wanStateClass . ' fw-semibold"><i class="ti ' . ($linkUp ? ($connectStatus === 1 ? 'ti-circle-check' : 'ti-alert-circle') : 'ti-circle-x') . ' me-1" aria-hidden="true"></i>' . $esc($wanState) . '</span></td>';
                $wanIp = trim((string) ($w['ip'] ?? ''));
                echo '<td>' . ($wanIp !== '' ? $ipLink($wanIp) : '—') . '</td>';
                echo '<td>' . $esc($w['gateway'] ?? '') . '</td>';
                echo '<td>' . $esc(trim(($w['firstDns'] ?? '') . ' ' . ($w['secondDns'] ?? ''))) . '</td>';
                echo '</tr>';
            }
            echo '</tbody></table></div>';
        }

        echo '<div class="text-muted small mt-2"><i class="ti ti-info-circle me-1"></i>' . __('Read-only diagnostic snapshot from the last successful cloud synchronization. Destructive diagnostics are intentionally not exposed here.', 'gdmsintegration') . '</div>';
        echo '</div></div>';

        return true;
    }
}
