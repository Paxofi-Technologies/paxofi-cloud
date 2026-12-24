<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Provisioning\Registration;

use Paxofi\Core\Contracts\Logger;
use Paxofi\Core\Contracts\RedisClient;
use PaxofiCloud\Application\Audit\AuditEvent;
use PaxofiCloud\Application\Audit\AuditEventType;
use PaxofiCloud\Application\Audit\AuditTrail;
use PaxofiCloud\Application\Audit\ClientContext;
use PaxofiCloud\Application\Contracts\CircuitState;
use PaxofiCloud\Application\Contracts\ProviderCircuit;
use PaxofiCloud\Application\Provisioning\ProvisioningStaffAlerts;
use PaxofiCloud\Domain\Provisioning\JobOutcome;

/**
 * One circuit breaker per registrar, and one per registrar and operation
 * (`namecheap-register`, PV-374), shared by every worker through Redis
 * (THREAT-MODEL-PROVISIONING.md PV-49 to PV-55). Each step is one Lua
 * script, so two workers can never both open, or both probe, at once.
 * Redis faults fail open: the call goes ahead and the fault is logged.
 */
final readonly class RegistrarCircuit implements ProviderCircuit
{
    public const int FAILURES_TO_OPEN = 5;
    public const int FIRST_OPEN_SECONDS = 300;
    public const int MAX_OPEN_SECONDS = 3600;
    public const int PROBE_SECONDS = 120;
    public const int HALF_OPEN_DEFER_SECONDS = 60;
    private const int FAILURE_WINDOW_SECONDS = 7200;
    private const int LEVEL_SECONDS = 86400;
    private const string KEY_PREFIX = 'pc:circuit:registrar:';
    /** PV-50: replies that say the registrar could not be reached or could not answer. */
    private const array FAILURE_CODES = ['transport', 'registrar_error', 'reply_unreadable', 'rate_limited'];

    /** Returns 0 to call, or the seconds to defer. KEYS: open, failures, probe. ARGV: threshold, probe seconds, half-open defer. */
    private const string BEFORE = <<<'LUA'
        local open = redis.call('TTL', KEYS[1])
        if open > 0 then
          return open
        end
        local failures = tonumber(redis.call('GET', KEYS[2]) or '0')
        if failures < tonumber(ARGV[1]) then
          return 0
        end
        if redis.call('SET', KEYS[3], '1', 'NX', 'EX', ARGV[2]) then
          return 0
        end
        return tonumber(ARGV[3])
        LUA;

    /** Returns a CircuitState value and claims nothing (PV-375). KEYS: open, failures. ARGV: threshold. */
    private const string STATE = <<<'LUA'
        if redis.call('EXISTS', KEYS[1]) == 1 then
          return 2
        end
        if tonumber(redis.call('GET', KEYS[2]) or '0') >= tonumber(ARGV[1]) then
          return 1
        end
        return 0
        LUA;

    /**
     * Returns {failures, opened seconds or 0, level}.
     * KEYS: open, failures, probe, level. ARGV: threshold, window, first, max, level ttl.
     */
    private const string FAILED = <<<'LUA'
        local failures = redis.call('INCR', KEYS[2])
        redis.call('EXPIRE', KEYS[2], ARGV[2])
        if failures < tonumber(ARGV[1]) or redis.call('EXISTS', KEYS[1]) == 1 then
          return {failures, 0, 0}
        end
        local level = redis.call('INCR', KEYS[4])
        redis.call('EXPIRE', KEYS[4], ARGV[5])
        local seconds = tonumber(ARGV[3]) * (2 ^ (level - 1))
        if seconds > tonumber(ARGV[4]) then
          seconds = tonumber(ARGV[4])
        end
        redis.call('SET', KEYS[1], '1', 'EX', seconds)
        redis.call('DEL', KEYS[3])
        return {failures, seconds, level}
        LUA;

    /** Returns the failure count it cleared. KEYS: failures, probe, level. */
    private const string ANSWERED = <<<'LUA'
        local failures = tonumber(redis.call('GET', KEYS[1]) or '0')
        redis.call('DEL', KEYS[1], KEYS[2], KEYS[3])
        return failures
        LUA;

    public function __construct(
        private RedisClient $redis,
        private AuditTrail $audit,
        private Logger $logger,
        private ?ProvisioningStaffAlerts $alerts = null,
    ) {
    }

    /** PV-52, PV-53: 0 when the registrar may be called now, otherwise the seconds until it may. */
    public function wait(string $provider): int
    {
        try {
            $reply = $this->redis->evaluate(self::BEFORE, $this->keys($provider, 'open', 'failures', 'probe'), [
                (string) self::FAILURES_TO_OPEN, (string) self::PROBE_SECONDS, (string) self::HALF_OPEN_DEFER_SECONDS,
            ]);

            return is_numeric($reply) ? max(0, (int) $reply) : throw new \UnexpectedValueException('Unexpected breaker reply.');
        } catch (\Throwable $e) {
            $this->logger->error('provisioning.circuit_failed', ['registrar' => $provider, 'error' => $e::class]);

            return 0;
        }
    }

    /** PV-375: reads the breaker without claiming the probe; a Redis fault reads as closed (PV-54). */
    public function state(string $provider): CircuitState
    {
        try {
            $reply = $this->redis->evaluate(self::STATE, $this->keys($provider, 'open', 'failures'), [(string) self::FAILURES_TO_OPEN]);

            return is_numeric($reply) ? CircuitState::from((int) $reply) : throw new \UnexpectedValueException('Unexpected breaker reply.');
        } catch (\Throwable $e) {
            $this->logger->error('provisioning.circuit_failed', ['registrar' => $provider, 'error' => $e::class]);

            return CircuitState::Closed;
        }
    }

    /** PV-50: record what one call to the registrar returned; null when the adapter threw. */
    public function record(string $provider, ?JobOutcome $outcome): void
    {
        if ($outcome !== null && $outcome->result === JobOutcome::DEFERRED) {
            return;
        }
        $failed = $outcome === null || ($outcome->result === JobOutcome::RETRY && in_array($outcome->code, self::FAILURE_CODES, true));
        try {
            $failed ? $this->failed($provider) : $this->answered($provider);
        } catch (\Throwable $e) {
            $this->logger->error('provisioning.circuit_failed', ['registrar' => $provider, 'error' => $e::class]);
        }
    }

    private function failed(string $registrar): void
    {
        $reply = $this->redis->evaluate(self::FAILED, $this->keys($registrar, 'open', 'failures', 'probe', 'level'), [
            (string) self::FAILURES_TO_OPEN,
            (string) self::FAILURE_WINDOW_SECONDS,
            (string) self::FIRST_OPEN_SECONDS,
            (string) self::MAX_OPEN_SECONDS,
            (string) self::LEVEL_SECONDS,
        ]);
        if (!is_array($reply) || !is_numeric($reply[1] ?? null) || !is_numeric($reply[2] ?? null)) {
            throw new \UnexpectedValueException('Unexpected breaker reply.');
        }
        $seconds = (int) $reply[1];
        if ($seconds === 0) {
            return;
        }
        // PV-55: opened just now, by this worker only (the script decides atomically).
        // PV-374: a registrar code has no dash; what follows one is the operation.
        $parts = explode('-', $registrar, 2);
        $name = $parts[0];
        $details = ['registrar' => $name, 'open_seconds' => $seconds, 'level' => (int) $reply[2]];
        if (isset($parts[1])) {
            $details['operation'] = $parts[1];
        }
        $this->logger->warning('provisioning.circuit_opened', $details);
        $this->audit->record(AuditEventType::PROVISIONING_CIRCUIT_OPENED, AuditEvent::SUCCESS, ClientContext::ip('0.0.0.0'), details: $details);
        $this->alerts?->registrarUnavailable($name, $seconds);
    }

    private function answered(string $registrar): void
    {
        $reply = $this->redis->evaluate(self::ANSWERED, $this->keys($registrar, 'failures', 'probe', 'level'));
        if (is_numeric($reply) && (int) $reply >= self::FAILURES_TO_OPEN) {
            $this->logger->info('provisioning.circuit_closed', ['registrar' => $registrar]);
        }
    }

    /** @return list<string> */
    private function keys(string $registrar, string ...$names): array
    {
        if (preg_match('/^[a-z0-9_-]{1,32}$/', $registrar) !== 1) {
            throw new \InvalidArgumentException('Registrar names are short lowercase codes.');
        }

        return array_values(array_map(static fn (string $name): string => self::KEY_PREFIX . $registrar . ':' . $name, $names));
    }
}
