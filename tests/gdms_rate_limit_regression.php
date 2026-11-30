<?php
declare(strict_types=1);

namespace Glpi\DBAL {
    // Stand-in for GLPI's SQL expression object in this isolated regression test.
    final class QueryExpression
    {
        public function __construct(public string $expression, public ?string $alias = null) {}
    }
}

namespace {
    final class RateLimitFakeDb
    {
        /** @var array<string, array<string, mixed>> */
        public array $rows = [];
        private int $affected = 0;
        public bool $failDelete = false;
        public int $zeroAffectedUpdates = 0;
        public string $raceInsertName = '';
        public bool $throwNextRequest = false;
        public int $requestFailuresRemaining = 0;
        /** @var array<string, mixed>|null */
        public ?array $beforeNextUpdate = null;

        /** @return array<int, array<string, mixed>> */
        public function request(array $criteria): array
        {
            if ($this->throwNextRequest || $this->requestFailuresRemaining > 0) {
                $this->throwNextRequest = false;
                if ($this->requestFailuresRemaining > 0) {
                    $this->requestFailuresRemaining--;
                }
                throw new \RuntimeException('Simulated transient lookup failure.');
            }
            $name = (string) ($criteria['WHERE']['lock_name'] ?? '');
            if (!isset($this->rows[$name])) {
                return [];
            }

            $row = $this->rows[$name];
            foreach (($criteria['FIELDS'] ?? []) as $field) {
                if (!$field instanceof \Glpi\DBAL\QueryExpression || $field->alias !== 'acquired_at_epoch') {
                    continue;
                }

                $storedAt = $row['acquired_at'] ?? null;
                if ($storedAt instanceof \Glpi\DBAL\QueryExpression
                    && preg_match('/^FROM_UNIXTIME\(([0-9]+)\)$/', $storedAt->expression, $match) === 1) {
                    $row['acquired_at_epoch'] = (int) $match[1];
                } else {
                    $epoch = strtotime((string) $storedAt . ' UTC');
                    $row['acquired_at_epoch'] = $epoch === false ? 0 : $epoch;
                }
            }

            return [$row];
        }

        public function insert(string $table, array $values): bool
        {
            $name = (string) ($values['lock_name'] ?? '');
            if ($name === '' || isset($this->rows[$name])) {
                $this->affected = 0;
                return false;
            }
            if (($values['acquired_at'] ?? null) instanceof \Glpi\DBAL\QueryExpression) {
                $expression = $values['acquired_at']->expression;
                if (preg_match('/^FROM_UNIXTIME\(([0-9]+)\)$/', $expression, $match) !== 1) {
                    throw new \RuntimeException('Unexpected SQL expression for acquired_at.');
                }
                $values['acquired_at'] = gmdate('Y-m-d H:i:s', (int) $match[1]);
            }
            if ($name === $this->raceInsertName) {
                $this->raceInsertName = '';
                $this->rows[$name] = $values + ['id' => count($this->rows) + 1];
                $this->rows[$name]['lock_token'] = 'cooldown:' . (time() + 30);
                throw new \RuntimeException('Simulated concurrent cooldown insert.');
            }
            $this->rows[$name] = $values + ['id' => count($this->rows) + 1];
            $this->affected = 1;
            return true;
        }

        public function update(string $table, array $values, array $where): bool
        {
            if ($this->zeroAffectedUpdates > 0) {
                $this->zeroAffectedUpdates--;
                $this->affected = 0;
                return true;
            }
            $name = (string) ($where['lock_name'] ?? '');
            if (!isset($this->rows[$name])) {
                $this->affected = 0;
                return false;
            }
            if ($this->beforeNextUpdate !== null) {
                $this->rows[$name] = array_merge($this->rows[$name], $this->beforeNextUpdate);
                $this->beforeNextUpdate = null;
            }
            foreach ($where as $field => $expected) {
                if (($this->rows[$name][$field] ?? null) !== $expected) {
                    $this->affected = 0;
                    return true;
                }
            }
            $this->rows[$name] = array_merge($this->rows[$name], $values);
            $this->affected = 1;
            return true;
        }

        public function delete(string $table, array $where): bool
        {
            if ($this->failDelete) {
                throw new \RuntimeException('Simulated database delete failure.');
            }
            $name = (string) ($where['lock_name'] ?? '');
            if (!isset($this->rows[$name])) {
                $this->affected = 0;
                return false;
            }
            if (isset($where['lock_token']) && $this->rows[$name]['lock_token'] !== $where['lock_token']) {
                $this->affected = 0;
                return false;
            }
            if (isset($where['acquired_at']) && is_array($where['acquired_at'])) {
                $operator = (string) ($where['acquired_at'][0] ?? '');
                $cutoff = strtotime((string) ($where['acquired_at'][1] ?? '') . ' UTC');
                $rowTime = strtotime((string) ($this->rows[$name]['acquired_at'] ?? '') . ' UTC');
                if ($operator === '<' && ($cutoff === false || $rowTime === false || $rowTime >= $cutoff)) {
                    $this->affected = 0;
                    return false;
                }
            }
            unset($this->rows[$name]);
            $this->affected = 1;
            return true;
        }

        public function affectedRows(): int
        {
            return $this->affected;
        }
    }

    require_once __DIR__ . '/../src/Utils.php';
    require_once __DIR__ . '/../src/API.php';

    $DB = new RateLimitFakeDb();
    $checks = 0;
    $expect = static function (bool $condition, string $message) use (&$checks): void {
        $checks++;
        if (!$condition) {
            throw new \RuntimeException($message);
        }
    };

    $invokePrivate = static function (string $method, array $arguments): mixed {
        $reflection = new \ReflectionMethod(\GlpiPlugin\Gdmsintegration\API::class, $method);
        return $reflection->invokeArgs(null, $arguments);
    };

    $invokeUtilsPrivate = static function (string $method, array $arguments): mixed {
        $reflection = new \ReflectionMethod(\GlpiPlugin\Gdmsintegration\Utils::class, $method);
        return $reflection->invokeArgs(null, $arguments);
    };

    $expect(
        $invokePrivate('isGdmsEndpoint', ['https://www.gdms.cloud/oapi/v1.0.0/device/list']) === true,
        'GDMS UC OAPI host should be recognized.'
    );
    $expect(
        $invokePrivate('isGdmsEndpoint', ['https://eu.gdms.cloud/oauth/token']) === true,
        'GDMS regional OAuth host should be recognized.'
    );
    $expect(
        $invokePrivate('isGdmsEndpoint', ['https://www.gwn.cloud/oapi/v1.0.0/device/list']) === false,
        'GWN Networking calls must not be paused by GDMS cooldown.'
    );
    $expect(
        $invokePrivate('isGdmsEndpoint', ['https://notgdms.cloud/oapi/v1.0.0/device/list']) === false,
        'A host that merely ends in gdms.cloud without a DNS label boundary must not be recognized.'
    );
    $expect(
        $invokePrivate('isGdmsRateLimitMessage', ['Too many requests from this IP. Please try again later.']) === true,
        'The exact GDMS IP rate-limit message must be recognized.'
    );
    $expect(
        $invokePrivate('isGdmsRateLimitMessage', ['Request frequency exceeded']) === true,
        'Request-frequency variants must be recognized.'
    );
    $expect(
        $invokePrivate('isGdmsRateLimitMessage', ['Invalid client secret']) === false,
        'Authentication errors must not be mistaken for rate limits.'
    );
    $expect(
        $invokePrivate('gdmsResponseMessage', [['retMsg' => 'Too many requests from this IP']]) === 'Too many requests from this IP',
        'GDMS response message extraction should preserve the diagnostic text.'
    );

    $expect(
        $invokePrivate('parseRetryAfter', ["Retry-After: 45\r\nContent-Type: application/json\r\n"]) === 45,
        'Retry-After delta-seconds should be parsed.'
    );
    $referenceTime = time();
    $httpDate = gmdate('D, d M Y H:i:s', $referenceTime + 30) . ' GMT';
    $dateDelay = $invokePrivate('parseRetryAfter', ["HTTP/1.1 429 Too Many Requests\r\nRetry-After: {$httpDate}\r\n", $referenceTime]);
    $expect($dateDelay === 30, 'Retry-After HTTP-date should use the same fixed reference timestamp.');
    $expect(
        $invokePrivate('parseRetryAfter', ['Content-Type: application/json' . "\r\n"]) === 0,
        'Missing Retry-After should return zero and use the configured fallback.'
    );

    \GlpiPlugin\Gdmsintegration\Utils::setProviderCooldown('gdms', 30);
    $remaining = \GlpiPlugin\Gdmsintegration\Utils::getProviderCooldownRemaining('gdms');
    $expect($remaining > 0 && $remaining <= 30, 'GDMS cooldown should be persisted and returned.');

    $extensionRequestedAt = time();
    \GlpiPlugin\Gdmsintegration\Utils::setProviderCooldown('gdms', 120);
    $extended = \GlpiPlugin\Gdmsintegration\Utils::getProviderCooldownRemaining('gdms');
    $storedExpiry = (int) substr((string) ($DB->rows['gdmsinteg_cooldown_gdms']['lock_token'] ?? ''), strlen('cooldown:'));
    $expect($extended > 30 && $extended <= 120, 'A longer cooldown must extend, not shorten, the current window.');
    $expect($storedExpiry >= $extensionRequestedAt + 120, 'The stored absolute expiry must cover the full requested extension.');
    \GlpiPlugin\Gdmsintegration\Utils::setProviderCooldown('gdms', 30);
    $expect((int) substr((string) ($DB->rows['gdmsinteg_cooldown_gdms']['lock_token'] ?? ''), strlen('cooldown:')) === $storedExpiry, 'A shorter subsequent cooldown must never reduce the stored GDMS expiry.');

    $gdmsExpiryBeforeGwn = $storedExpiry;
    $expect(\GlpiPlugin\Gdmsintegration\Utils::getProviderCooldownRemaining('gwn') === 0, 'A GDMS cooldown must not activate the GWN provider.');
    \GlpiPlugin\Gdmsintegration\Utils::setProviderCooldown('gwn', 30);
    $expect(\GlpiPlugin\Gdmsintegration\Utils::getProviderCooldownRemaining('gwn') > 0, 'Provider cooldowns should be isolated by provider.');
    $expect((int) substr((string) ($DB->rows['gdmsinteg_cooldown_gdms']['lock_token'] ?? ''), strlen('cooldown:')) === $gdmsExpiryBeforeGwn, 'Writing a GWN cooldown must not change the GDMS expiry.');
    $DB->zeroAffectedUpdates = 1;
    $retryRequestedAt = time();
    \GlpiPlugin\Gdmsintegration\Utils::setProviderCooldown('gdms', 240);
    $retryExpiry = (int) substr((string) ($DB->rows['gdmsinteg_cooldown_gdms']['lock_token'] ?? ''), strlen('cooldown:'));
    $expect($retryExpiry >= $retryRequestedAt + 240, 'A cooldown writer must retry when its conditional update affects no row.');

    $insertRaceName = 'gdmsinteg_cooldown_insert_race';
    $insertRaceRequestedAt = time();
    $insertRaceUntil = $insertRaceRequestedAt + 180;
    $DB->raceInsertName = $insertRaceName;
    $invokeUtilsPrivate('persistProviderCooldownUntil', [$insertRaceName, $insertRaceUntil]);
    $insertRaceExpiry = (int) substr((string) ($DB->rows[$insertRaceName]['lock_token'] ?? ''), strlen('cooldown:'));
    $expect($insertRaceExpiry >= $insertRaceUntil, 'A concurrent insert exception must be retried and extended to the requested absolute expiry.');

    $conditionalRaceName = 'gdmsinteg_cooldown_conditional_race';
    $conditionalOldExpiry = time() + 30;
    $conditionalNewExpiry = time() + 900;
    $conditionalRequestedUntil = time() + 600;
    $DB->rows[$conditionalRaceName] = [
        'lock_name' => $conditionalRaceName,
        'lock_token' => 'cooldown:' . $conditionalOldExpiry,
        'acquired_at' => gmdate('Y-m-d H:i:s'),
    ];
    $DB->beforeNextUpdate = [
        'lock_token' => 'cooldown:' . $conditionalNewExpiry,
        'acquired_at' => gmdate('Y-m-d H:i:s'),
    ];
    $invokeUtilsPrivate('persistProviderCooldownUntil', [$conditionalRaceName, $conditionalRequestedUntil]);
    $expect(
        (string) ($DB->rows[$conditionalRaceName]['lock_token'] ?? '') === 'cooldown:' . $conditionalNewExpiry,
        'A stale conditional cooldown update must not overwrite a newer expiry.'
    );

    $expiredName = 'gdmsinteg_cooldown_expired';
    $DB->rows[$expiredName] = [
        'lock_name' => $expiredName,
        'lock_token' => 'cooldown:' . (time() - 5),
        'acquired_at' => gmdate('Y-m-d H:i:s'),
    ];
    $expect(\GlpiPlugin\Gdmsintegration\Utils::getProviderCooldownRemaining('expired') === 0, 'Expired cooldown should return zero.');
    $expect(isset($DB->rows[$expiredName]), 'Expired cooldown rows remain for a serialized writer to extend safely.');

    $expect(
        strlen((string) ($DB->rows['gdmsinteg_cooldown_gdms']['lock_token'] ?? '')) <= 32,
        'Cooldown token must fit the existing lock_token CHAR(32) column.'
    );

    $lockName = 'gdmsinteg_regression_lock';
    $firstLock = \GlpiPlugin\Gdmsintegration\Utils::acquireLock($lockName, 30);
    $expect(is_string($firstLock), 'A free application lock must return an ownership token.');
    $busyLock = \GlpiPlugin\Gdmsintegration\Utils::acquireLock($lockName, 30);
    $expect($busyLock === null, 'A recent lock owned by another worker must be reported as contention.');
    \GlpiPlugin\Gdmsintegration\Utils::releaseLock($lockName, $firstLock);

    $staleLockName = 'gdmsinteg_regression_stale_lock';
    $DB->rows[$staleLockName] = [
        'lock_name' => $staleLockName,
        'lock_token' => 'stale-owner',
        'acquired_at' => gmdate('Y-m-d H:i:s', time() - 3600),
    ];
    $DB->failDelete = true;
    $staleLockResult = \GlpiPlugin\Gdmsintegration\Utils::acquireLock($staleLockName, 30);
    $DB->failDelete = false;
    $expect($staleLockResult === false, 'A stale row that cannot be reclaimed because the database delete failed must report a database error, not contention.');

    $firmwareExpiry = time() + 3600;
    $firmwareLockName = 'gdmsinteg_fw_pending_regression';
    $firmwareLock = \GlpiPlugin\Gdmsintegration\Utils::acquireLockUntil($firmwareLockName, $firmwareExpiry, 3600);
    $expect(is_string($firmwareLock) && strlen($firmwareLock) === 32, 'Firmware reservation token must fit the existing lock_token column.');
    $expect(str_starts_with((string) $firmwareLock, 'exp:'), 'Absolute-expiry firmware lock tokens must carry a durable format marker.');
    $firmwareSecondLock = \GlpiPlugin\Gdmsintegration\Utils::acquireLockUntil($firmwareLockName, time() + 7200, 30);
    $expect($firmwareSecondLock === null, 'A second request must honor the original firmware reservation expiry instead of its own TTL.');
    $expect(strtotime((string) ($DB->rows[$firmwareLockName]['acquired_at'] ?? '') . ' UTC') === $firmwareExpiry, 'Firmware reservation must persist its absolute expiry.');
    \GlpiPlugin\Gdmsintegration\Utils::releaseLock($firmwareLockName, $firmwareLock);

    $expiredFirmwareLockName = 'gdmsinteg_fw_pending_expired_regression';
    $DB->rows[$expiredFirmwareLockName] = [
        'lock_name' => $expiredFirmwareLockName,
        'lock_token' => 'exp:' . str_repeat('a', 28),
        'acquired_at' => gmdate('Y-m-d H:i:s', time() - 5),
    ];
    $reclaimedExpiredFirmwareLock = \GlpiPlugin\Gdmsintegration\Utils::acquireLockUntil(
        $expiredFirmwareLockName,
        time() + 86400,
        86400
    );
    $expect(is_string($reclaimedExpiredFirmwareLock), 'An expired absolute reservation must be reclaimable even when a new scheduled request has a longer legacy TTL.');
    $expect(strlen((string) $reclaimedExpiredFirmwareLock) === 32, 'The absolute-expiry marker must preserve the existing 32-character lock-token limit.');
    \GlpiPlugin\Gdmsintegration\Utils::releaseLock($expiredFirmwareLockName, $reclaimedExpiredFirmwareLock);

    // A failed preflight SELECT is retried; an empty retry must continue to INSERT.
    $DB->throwNextRequest = true;
    $recoveredLock = \GlpiPlugin\Gdmsintegration\Utils::acquireLock('gdmsinteg_lookup_recovery_lock', 60);
    $expect(is_string($recoveredLock), 'A transient preflight lookup failure must retry and acquire a free lock.');
    $expect(
        (string) ($DB->rows['gdmsinteg_lookup_recovery_lock']['lock_token'] ?? '') === $recoveredLock,
        'Recovered acquisition must persist the token owned by the caller.'
    );
    \GlpiPlugin\Gdmsintegration\Utils::releaseLock('gdmsinteg_lookup_recovery_lock', $recoveredLock);

    // Retrying after a transient failure must still detect a different active owner.
    $busyLookupName = 'gdmsinteg_lookup_recovery_busy';
    $DB->rows[$busyLookupName] = [
        'lock_name' => $busyLookupName,
        'lock_token' => 'another-worker',
        'acquired_at' => gmdate('Y-m-d H:i:s'),
    ];
    $DB->throwNextRequest = true;
    $busyAfterLookupRetry = \GlpiPlugin\Gdmsintegration\Utils::acquireLock($busyLookupName, 60);
    $expect($busyAfterLookupRetry === null, 'A retried lookup must classify a recent foreign lock as contention.');
    unset($DB->rows[$busyLookupName]);

    // Consecutive SELECT failures must fail closed and leave no ghost reservation.
    $DB->requestFailuresRemaining = 2;
    $unverifiedLock = \GlpiPlugin\Gdmsintegration\Utils::acquireLock('gdmsinteg_lookup_recovery_unavailable', 60);
    $expect($unverifiedLock === false, 'Repeated lock lookup failures must return a database error.');
    $expect(
        !isset($DB->rows['gdmsinteg_lookup_recovery_unavailable']),
        'Repeated lookup failures must not leave an unverified lock reservation.'
    );

    $oversizedBefore = time();
    \GlpiPlugin\Gdmsintegration\Utils::setProviderCooldown('gdms', 90000);
    $oversizedAfter = time();
    $bounded = \GlpiPlugin\Gdmsintegration\Utils::getProviderCooldownRemaining('gdms');
    $oversizedExpiry = (int) substr(
        (string) ($DB->rows['gdmsinteg_cooldown_gdms']['lock_token'] ?? ''),
        strlen('cooldown:'),
    );
    $expect($bounded <= 86400 && $bounded > 0, 'Persisted cooldown must be capped at one day.');
    $expect(
        $oversizedExpiry >= $oversizedBefore + 86400 && $oversizedExpiry <= $oversizedAfter + 86400,
        'A 90,000-second cooldown must extend the stored expiry to exactly the one-day cap.',
    );

    // A longer Retry-After must still reach shared persistence when another
    // process holds the writer lock; the token-guarded update must remain monotonic.
    $contendedProvider = 'contended';
    $contendedName = 'gdmsinteg_cooldown_' . $contendedProvider;
    $writerName = 'gdmsinteg_cooldown_writer_' . $contendedProvider;
    $contendedBefore = time();
    $DB->rows[$contendedName] = [
        'lock_name' => $contendedName,
        'lock_token' => 'cooldown:' . ($contendedBefore + 30),
        'acquired_at' => gmdate('Y-m-d H:i:s'),
    ];
    $DB->rows[$writerName] = [
        'lock_name' => $writerName,
        'lock_token' => 'held-by-another-worker',
        'acquired_at' => gmdate('Y-m-d H:i:s'),
    ];
    \GlpiPlugin\Gdmsintegration\Utils::setProviderCooldown($contendedProvider, 120);
    $contendedExpiry = (int) substr((string) ($DB->rows[$contendedName]['lock_token'] ?? ''), strlen('cooldown:'));
    $expect($contendedExpiry >= $contendedBefore + 120, 'Writer-lock contention must not discard a longer shared cooldown extension.');

    echo "GDMS rate-limit regression: {$checks} assertions passed.\n";
}
