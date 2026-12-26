<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Domains\Existing;

/** One domain in a registrar's list (THREAT-MODEL-EXISTING-DOMAINS.md ED-3). */
final readonly class RegistrarDomain
{
    private const string NAME = '/^(?=.{4,253}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?$/D';

    /**
     * @param bool $active false when the registrar says it is expired, deleted or otherwise not in use
     * @param ?bool $renewsItself the registrar's own automatic renewal (ED-24); null when it does not say
     */
    public function __construct(
        public string $name,
        public bool $active,
        public ?\DateTimeImmutable $registeredAt,
        public ?\DateTimeImmutable $expiresAt,
        public ?bool $renewsItself = null,
    ) {
        if (!self::isName($name)) {
            throw new \InvalidArgumentException('Not a domain name.');
        }
    }

    public static function isName(string $name): bool
    {
        return preg_match(self::NAME, $name) === 1;
    }
}
