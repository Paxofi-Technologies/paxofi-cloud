<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Domains\Existing;

use PaxofiCloud\Application\Audit\AuditEvent;
use PaxofiCloud\Application\Audit\AuditEventType;
use PaxofiCloud\Application\Audit\AuditTrail;
use PaxofiCloud\Application\Audit\ClientContext;
use PaxofiCloud\Application\Contracts\Clock;
use PaxofiCloud\Application\Contracts\RateLimiter;
use Paxofi\Core\Contracts\PasswordHasher;

/**
 * "I already have a domain with Paxofi" (THREAT-MODEL-EXISTING-DOMAINS.md
 * ED-10). Every request gets the same answer, whether or not we hold the
 * domain (E-04); the provider worker looks it up and sends the code.
 */
final readonly class ExistingDomainClaims
{
    public const int REQUESTS_PER_HOUR = 5;
    public const int TRIES = 5;
    public const int TRIES_PER_HOUR = 25;
    public const int CODE_MINUTES = 15;

    public function __construct(
        private DomainClaimStore $store,
        private RateLimiter $limiter,
        private PasswordHasher $hasher,
        private AuditTrail $audit,
        private Clock $clock,
    ) {
    }

    /**
     * @param array<array-key, mixed> $input domain
     * @return string the claim, to send the code with
     * @throws ExistingDomainRefused
     */
    public function request(string $identityId, string $accountId, ClientContext $client, array $input): string
    {
        $name = is_string($input['domain'] ?? null) ? strtolower(trim($input['domain'])) : '';
        if (array_keys($input) !== ['domain'] || !RegistrarDomain::isName($name)) {
            throw new ExistingDomainRefused(ExistingDomainRefused::INVALID);
        }
        $this->limit('existing-domains:claim:' . $accountId, self::REQUESTS_PER_HOUR);
        $id = bin2hex(random_bytes(16));
        $this->store->add($id, $accountId, $name, $this->clock->now());
        $this->audit->record(AuditEventType::EXISTING_DOMAIN_CLAIM_REQUESTED, AuditEvent::SUCCESS, $client, $identityId, $accountId, details: ['claim' => $id]);

        return $id;
    }

    /**
     * @param array<array-key, mixed> $input claim_id, code
     * @throws ExistingDomainRefused NOT_FOUND for a wrong, late or unknown code alike
     */
    public function confirm(string $identityId, string $accountId, ClientContext $client, #[\SensitiveParameter] array $input): void
    {
        $id = $input['claim_id'] ?? null;
        $code = is_string($input['code'] ?? null) ? (string) preg_replace('/\s+/', '', $input['code']) : '';
        if (count($input) !== 2 || !is_string($id) || preg_match('/^[a-f0-9]{32}$/D', $id) !== 1 || preg_match('/^\d{6}$/D', $code) !== 1) {
            throw new ExistingDomainRefused(ExistingDomainRefused::INVALID);
        }
        $this->limit('existing-domains:claim-code:' . $accountId, self::TRIES_PER_HOUR);
        $now = $this->clock->now();
        $verify = function (?string $hash) use ($code, $id): bool {
            // E-04: the same work without a code, so the time taken says nothing.
            if ($hash === null) {
                $this->hasher->hash($id . $code);

                return false;
            }

            return $this->hasher->verify($id . $code, $hash);
        };
        $right = $this->store->confirm($accountId, $id, $verify, self::TRIES, $now->modify('-' . self::CODE_MINUTES . ' minutes'), $now);
        $this->audit->record($right ? AuditEventType::EXISTING_DOMAIN_CLAIM_CONFIRMED : AuditEventType::EXISTING_DOMAIN_CLAIM_REFUSED, $right ? AuditEvent::SUCCESS : AuditEvent::FAILURE, $client, $identityId, $accountId, details: ['claim' => $id]);
        if (!$right) {
            throw new ExistingDomainRefused(ExistingDomainRefused::NOT_FOUND);
        }
    }

    private function limit(string $key, int $limit): void
    {
        $retry = $this->limiter->hit($key, $limit, 3600);
        if ($retry > 0) {
            throw new ExistingDomainRefused(ExistingDomainRefused::THROTTLED, $retry);
        }
    }
}
