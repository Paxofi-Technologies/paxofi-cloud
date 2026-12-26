<?php

declare(strict_types=1);

namespace PaxofiCloud\Domain\Hosting;

/** Why staff stopped an account: a fixed list, because the customer is told (THREAT-MODEL-HOSTING.md HO-54, HO-70). */
enum StopCause: string
{
    case Phishing = 'phishing';
    case Malware = 'malware';
    case Spam = 'spam';
    case Content = 'content';
    case Security = 'security';
    case Overload = 'overload';
    case Asked = 'asked';
    case Other = 'other';

    /** The kind of reason in `hosting_suspensions` (HO-53). */
    public function reason(): string
    {
        return match ($this) {
            self::Phishing, self::Malware, self::Spam, self::Content => 'abuse',
            default => 'staff',
        };
    }

    /** Completes "We suspended the hosting because ...". */
    public function words(): string
    {
        return match ($this) {
            self::Phishing => 'it is being used for phishing, which means tricking people into giving away passwords or card details',
            self::Malware => 'it is spreading harmful software',
            self::Spam => 'it is sending unwanted email',
            self::Content => 'it has content that our Acceptable Use Policy does not allow',
            self::Security => 'it looks as if somebody else has got into it, and we want to protect it',
            self::Overload => 'it uses so much of the server that other customers are affected',
            self::Asked => 'we were asked to stop it',
            self::Other => 'our team needs to speak with you about it',
        };
    }
}
