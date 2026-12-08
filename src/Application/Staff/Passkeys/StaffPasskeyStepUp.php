<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Staff\Passkeys;

use Paxofi\Core\Contracts\Logger;
use PaxofiCloud\Application\Audit\AuditEvent;
use PaxofiCloud\Application\Audit\AuditEventType;
use PaxofiCloud\Application\Audit\AuditTrail;
use PaxofiCloud\Application\Audit\ClientContext;
use PaxofiCloud\Application\Contracts\CeremonyStore;
use PaxofiCloud\Application\Contracts\Clock;
use PaxofiCloud\Application\Contracts\PasskeyCeremonies;
use PaxofiCloud\Application\Contracts\RateLimiter;
use PaxofiCloud\Application\Contracts\StaffPasskeyStore;

/**
 * A signed-in member confirms a sensitive change with one of their own
 * passkeys instead of the authenticator code (THREAT-MODEL-IDENTITY.md §6.29,
 * T-63). The result is a single-use step-up token the page sends in the
 * action's existing code field.
 */
final readonly class StaffPasskeyStepUp
{
    public const int CEREMONY_TTL_SECONDS = 300;
    /** Two requests per step-up (options, then the signature): 10 step-ups. */
    public const int LIMIT = 20;
    public const int WINDOW_SECONDS = 900;
    private const string PURPOSE = 'step_up';

    public function __construct(
        private StaffPasskeyStore $store,
        private PasskeyCeremonies $ceremonies,
        private CeremonyStore $ceremonyStore,
        private StaffStepUpTokens $tokens,
        private RateLimiter $limiter,
        private Clock $clock,
        private AuditTrail $audit,
        private Logger $logger,
    ) {
    }

    /**
     * @return array{ceremony_id: string, options: array<string, mixed>}
     * @throws PasskeyRejected
     */
    public function begin(string $staffId, ClientContext $client): array
    {
        $this->throttle($staffId);
        if ($this->store->activeMemberForPasskeys($staffId) === null) {
            $this->fail(PasskeyRejected::CEREMONY, $client, $staffId);
        }
        $challenge = random_bytes(32);
        $ceremonyId = PasskeyTokens::newToken();
        $this->ceremonyStore->put(hash('sha256', $ceremonyId), [
            'purpose' => self::PURPOSE,
            'staff_id' => $staffId,
            'challenge' => PasskeyTokens::encode($challenge),
        ], self::CEREMONY_TTL_SECONDS);

        return ['ceremony_id' => $ceremonyId, 'options' => $this->ceremonies->requestOptions($challenge)];
    }

    /**
     * @return string the step-up token, valid once for 2 minutes
     * @throws PasskeyRejected
     */
    public function finish(string $staffId, string $ceremonyId, string $responseJson, ClientContext $client): string
    {
        $this->throttle($staffId);
        $state = PasskeyTokens::isToken($ceremonyId) ? $this->ceremonyStore->take(hash('sha256', $ceremonyId)) : null;
        $challenge = PasskeyTokens::decode($state['challenge'] ?? '');
        if ($state === null || ($state['purpose'] ?? '') !== self::PURPOSE || !hash_equals($state['staff_id'] ?? '', $staffId) || $challenge === null) {
            $this->fail(PasskeyRejected::CEREMONY, $client, $staffId);
        }

        try {
            $credentialId = $this->ceremonies->assertionCredentialId($responseJson);
        } catch (PasskeyRejected $e) {
            $this->fail($e->reason, $client, $staffId);
        }
        $passkey = $this->store->activePasskeyByCredential(hash('sha256', $credentialId));
        if ($passkey === null) {
            $this->fail(PasskeyRejected::UNKNOWN_CREDENTIAL, $client, $staffId);
        }
        if (!hash_equals($passkey->staffId, $staffId)) {
            $this->fail(PasskeyRejected::NOT_OWN, $client, $staffId);
        }

        try {
            $verified = $this->ceremonies->verifyAssertion($responseJson, $challenge, $passkey);
        } catch (PasskeyRejected $e) {
            if ($e->reason === PasskeyRejected::COUNTER) {
                $this->store->disablePasskey($passkey->id, 'counter_regression', $this->clock->now());
                $this->logger->error('staff.passkey.clone_suspected', ['staff_id' => $passkey->staffId, 'passkey_id' => $passkey->id]);
                $this->audit->record(AuditEventType::STAFF_PASSKEY_CLONE_SUSPECTED, AuditEvent::FAILURE, $client, details: ['subject' => $passkey->staffId]);
            }
            $this->fail($e->reason, $client, $staffId);
        }

        $this->store->recordUse($passkey->id, $verified->signCount, $verified->backupState, $this->clock->now());
        $token = $this->tokens->issue($staffId);
        $this->audit->record(AuditEventType::STAFF_PASSKEY_STEP_UP, AuditEvent::SUCCESS, $client, details: ['subject' => $staffId, 'passkey_id' => $passkey->id]);

        return $token;
    }

    /** @throws PasskeyRejected */
    private function throttle(string $staffId): void
    {
        $retry = $this->limiter->hit('staff:step_up_passkey:' . $staffId, self::LIMIT, self::WINDOW_SECONDS);
        if ($retry > 0) {
            throw new PasskeyRejected(PasskeyRejected::THROTTLED, $retry);
        }
    }

    /** @throws PasskeyRejected */
    private function fail(string $reason, ClientContext $client, string $staffId): never
    {
        $this->audit->record(AuditEventType::STAFF_PASSKEY_STEP_UP_FAILED, AuditEvent::FAILURE, $client, details: ['subject' => $staffId, 'reason' => $reason]);

        throw new PasskeyRejected($reason);
    }
}
