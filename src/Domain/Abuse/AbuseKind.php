<?php

declare(strict_types=1);

namespace PaxofiCloud\Domain\Abuse;

/** What is reported (THREAT-MODEL-ABUSE-REPORTS.md AB-2), with its target (AB-10). */
enum AbuseKind: string
{
    case Phishing = 'phishing';
    case Malware = 'malware';
    case ChildSafety = 'child_safety';
    case Spam = 'spam';
    case Content = 'content';
    case Other = 'other';

    public function label(): string
    {
        return match ($this) {
            self::Phishing => 'Fake website or phishing',
            self::Malware => 'Harmful software',
            self::ChildSafety => 'A child at risk',
            self::Spam => 'Spam',
            self::Content => 'Stolen content or trademark',
            self::Other => 'Something else',
        };
    }

    /** Day and night. */
    public function dueAt(\DateTimeImmutable $from): \DateTimeImmutable
    {
        return $from->modify(match ($this) {
            self::Phishing, self::Malware, self::ChildSafety => '+1 hour',
            self::Spam, self::Content, self::Other => '+24 hours',
        });
    }
}
