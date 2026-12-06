<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Domains;

use Paxofi\Core\Contracts\RedisClient;
use PaxofiCloud\Application\Audit\AuditEvent;
use PaxofiCloud\Application\Audit\AuditEventType;
use PaxofiCloud\Application\Audit\AuditTrail;
use PaxofiCloud\Application\Audit\ClientContext;
use PaxofiCloud\Application\Contracts\DomainSearchSettingsStore;
use PaxofiCloud\Application\Contracts\RateLimiter;
use PaxofiCloud\Application\Extensions\ExtensionQuotes;
use PaxofiCloud\Application\Staff\StaffAuthorizer;
use PaxofiCloud\Domain\Staff\Permission;

/**
 * The web side of "Test a lookup" (THREAT-MODEL-DOMAIN-SEARCH.md DS-28,
 * DS-T24, DS-T25). Needs `catalogue.manage`. The web tier never opens port
 * 43 or a registrar key, so the name is queued in Redis for the provider
 * worker under a random ID for at most 2 minutes, with the SHA-256 of the
 * asker's staff ID. Only that staff member can read the answer, and it is
 * deleted once read. 10 tests a minute and 60 an hour per staff member, at
 * most 20 waiting. The audit names the extension and mode, never the name.
 */
final readonly class DomainLookupTest
{
    public const string QUEUE = 'pc:lookuptest:queue';
    public const int TTL_SECONDS = 120;
    public const int MAX_QUEUE = 20;
    public const int PER_MINUTE = 10;
    public const int PER_HOUR = 60;
    private const string NAME = '/^(?=.{3,253}$)[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?(\.[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?){1,3}$/';

    public function __construct(
        private StaffAuthorizer $authorizer,
        private ExtensionQuotes $quotes,
        private DomainSearchSettingsStore $settings,
        private RedisClient $redis,
        private RateLimiter $limiter,
        private AuditTrail $audit,
    ) {
    }

    public static function jobKey(string $id): string
    {
        return 'pc:lookuptest:job:' . $id;
    }

    public static function resultKey(string $id): string
    {
        return 'pc:lookuptest:result:' . $id;
    }

    /** A full name in lower-case `a-z 0-9 . -`, label first: nothing can be injected into a query. */
    public static function isName(string $domain): bool
    {
        return preg_match(self::NAME, $domain) === 1;
    }

    /**
     * @return string the test ID to poll
     * @throws DomainSearchChangeRefused|\PaxofiCloud\Application\Staff\StaffPermissionDenied
     */
    public function request(string $staffId, ClientContext $client, mixed $domain): string
    {
        $this->authorizer->authorize($staffId, Permission::CatalogueManage, $client);
        if (!is_string($domain)) {
            throw new DomainSearchChangeRefused(DomainSearchChangeRefused::INVALID);
        }
        $domain = strtolower(trim(rtrim(trim($domain), '.')));
        if (!self::isName($domain)) {
            throw new DomainSearchChangeRefused(DomainSearchChangeRefused::INVALID);
        }
        $tld = explode('.', $domain, 2)[1];
        if (!in_array($tld, $this->quotes->extensions(), true)) {
            throw new DomainSearchChangeRefused(DomainSearchChangeRefused::NOT_ON_SALE);
        }
        foreach ([[self::PER_MINUTE, 60], [self::PER_HOUR, 3600]] as [$limit, $window]) {
            $retry = $this->limiter->hit('staff:lookup_test:' . $window . ':' . $staffId, $limit, $window);
            if ($retry > 0) {
                throw new DomainSearchChangeRefused(DomainSearchChangeRefused::THROTTLED, $retry);
            }
        }
        if ($this->redis->length(self::QUEUE) >= self::MAX_QUEUE) {
            throw new DomainSearchChangeRefused(DomainSearchChangeRefused::THROTTLED, 10);
        }
        $id = bin2hex(random_bytes(16));
        $staff = hash('sha256', $staffId);
        $this->redis->setEx(self::jobKey($id), self::TTL_SECONDS, json_encode(['domain' => $domain, 'staff' => $staff], JSON_THROW_ON_ERROR));
        $this->redis->setEx(self::resultKey($id), self::TTL_SECONDS, json_encode(['pending' => true, 'staff' => $staff], JSON_THROW_ON_ERROR));
        $this->redis->pushLeft(self::QUEUE, $id);
        $mode = ($this->settings->lookups()[$tld] ?? new LookupSettings($tld))->mode;
        $this->audit->record(AuditEventType::DOMAIN_LOOKUP_TESTED, AuditEvent::SUCCESS, $client, details: ['actor' => $staffId, 'tld' => $tld, 'mode' => $mode]);

        return $id;
    }

    /**
     * @return array{status: 'pending'|'expired'}|array{status: 'done', domain: string, mode: string, sources: list<array{source: string, status: string, server: ?string, reason: ?string, ms: int, reply: ?string}>}
     * @throws \PaxofiCloud\Application\Staff\StaffPermissionDenied
     */
    public function result(string $staffId, ClientContext $client, mixed $id): array
    {
        $this->authorizer->authorize($staffId, Permission::CatalogueManage, $client);
        if (!is_string($id) || preg_match('/^[a-f0-9]{32}$/', $id) !== 1) {
            return ['status' => 'expired'];
        }
        $raw = $this->redis->get(self::resultKey($id));
        $data = is_string($raw) ? json_decode($raw, true) : null;
        // DS-T25: another staff member's test reads as expired, and is left alone.
        if (!is_array($data) || !is_string($data['staff'] ?? null) || !hash_equals($data['staff'], hash('sha256', $staffId))) {
            return ['status' => 'expired'];
        }
        if (($data['pending'] ?? false) === true) {
            return ['status' => 'pending'];
        }
        $this->redis->delete(self::resultKey($id));
        $sources = [];
        // Rebuilt field by field: only the allow-listed shape leaves the API.
        foreach (is_array($data['sources'] ?? null) ? $data['sources'] : [] as $row) {
            if (!is_array($row) || !in_array($row['source'] ?? null, LookupOutcome::SOURCES, true) || !in_array($row['status'] ?? null, LookupOutcome::STATUSES, true)) {
                continue;
            }
            $server = $row['server'] ?? null;
            $reason = $row['reason'] ?? null;
            $reply = $row['reply'] ?? null;
            $sources[] = [
                'source' => (string) $row['source'],
                'status' => (string) $row['status'],
                'server' => is_string($server) && WhoisReplyReader::isValidServer($server) ? $server : null,
                'reason' => is_string($reason) && preg_match('/^[a-z0-9_.]{1,48}$/', $reason) === 1 ? $reason : null,
                'ms' => is_int($row['ms'] ?? null) ? max(0, $row['ms']) : 0,
                'reply' => is_string($reply) ? mb_strcut($reply, 0, 32 * 1024, 'UTF-8') : null,
            ];
        }
        $domain = $data['domain'] ?? null;
        $mode = $data['mode'] ?? null;

        return [
            'status' => 'done',
            'domain' => is_string($domain) && self::isName($domain) ? $domain : '',
            'mode' => is_string($mode) && in_array($mode, LookupSettings::MODES, true) ? $mode : 'auto',
            'sources' => $sources,
        ];
    }
}
