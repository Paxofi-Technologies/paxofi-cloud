<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Registrar;

/**
 * What one read-only call of a registrar API check got back (GO-10): the
 * status, a fixed outcome, the content type family, the size and the
 * value-free shape. Never a value from the reply.
 */
final readonly class ApiProbeResult
{
    public const array OUTCOMES = ['ok', 'not_json', 'unauthorised', 'not_found', 'method_not_allowed', 'rate_limited', 'provider_error', 'transport'];
    public const array CONTENT = ['json', 'html', 'text', 'xml', 'other', 'none'];
    public const int MAX_SHAPE = 4000;

    public function __construct(
        public string $operation,
        public int $status,
        public string $outcome,
        public string $content,
        public int $bytes,
        public ?string $shape,
    ) {
        if (preg_match('/^[a-z][a-z_]{0,31}$/', $operation) !== 1 || $status < 0 || $status > 599
            || !in_array($outcome, self::OUTCOMES, true) || !in_array($content, self::CONTENT, true)
            || $bytes < 0 || $bytes > 16_777_216 || ($shape !== null && ($shape === '' || strlen($shape) > self::MAX_SHAPE || preg_match('/^[ -~]+$/', $shape) !== 1))) {
            throw new \InvalidArgumentException('Invalid API check result.');
        }
    }
}
