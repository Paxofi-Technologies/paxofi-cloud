<?php

declare(strict_types=1);

namespace PaxofiCloud\Domain\Hosting;

/** The certificate a visitor gets on the domain (THREAT-MODEL-HOSTING.md HO-20). The issuer is shown only from a verified certificate. */
final readonly class SiteCertificate
{
    public const string VALID = 'valid';
    public const string NOT_VALID = 'not_valid';
    public const string UNREACHABLE = 'unreachable';

    /** @param self::* $state */
    private function __construct(public string $state, public ?string $issuer = null, public ?\DateTimeImmutable $expiresAt = null)
    {
    }

    public static function valid(?string $issuer, \DateTimeImmutable $expiresAt): self
    {
        $issuer = trim(substr((string) preg_replace('/[^\x20-\x7E]/', '', $issuer ?? ''), 0, 64));

        return new self(self::VALID, $issuer === '' ? null : $issuer, $expiresAt);
    }

    public static function notValid(): self
    {
        return new self(self::NOT_VALID);
    }

    public static function unreachable(): self
    {
        return new self(self::UNREACHABLE);
    }
}
