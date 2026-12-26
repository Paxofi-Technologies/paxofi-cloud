<?php

declare(strict_types=1);

namespace PaxofiCloud\Domain\Hosting;

/** What a customer opens on the server (THREAT-MODEL-HOSTING.md HO-16, HO-18). */
enum HostingApp: string
{
    case Cpanel = 'cpanel';
    case Email = 'email';

    /** The `app` value of WHM `create_user_session`; null opens the cPanel home page. */
    public function whmApp(): ?string
    {
        return $this === self::Email ? 'Email_Accounts' : null;
    }
}
