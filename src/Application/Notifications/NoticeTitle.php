<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Notifications;

use Paxofi\Core\Contracts\Logger;
use PaxofiCloud\Application\Email\EmailAddress;
use PaxofiCloud\Application\Email\EmailTemplates;

/** The subject of the email a notice comes from, and nothing else of it (THREAT-MODEL-NOTIFICATIONS.md NB-3). */
final class NoticeTitle
{
    /** @param array<string, string> $parameters */
    public static function of(EmailTemplates $templates, Logger $logger, EmailAddress $to, string $template, array $parameters, string $id): ?string
    {
        try {
            $title = mb_substr($templates->render($to, $template, $parameters, $id)->subject, 0, 255);
        } catch (\Throwable $e) {
            // No database call was made here, so the email and its transaction are untouched.
            $logger->error('notice.title_failed', ['template' => $template, 'error' => $e::class]);

            return null;
        }

        return $title === '' ? null : $title;
    }

    private function __construct()
    {
    }
}
