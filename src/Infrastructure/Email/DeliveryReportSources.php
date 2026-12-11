<?php

declare(strict_types=1);

namespace PaxofiCloud\Infrastructure\Email;

use PaxofiCloud\Application\Contracts\DeliveryReportSource;
use PaxofiCloud\Integration\Email\Delivery\BrevoDeliveryReports;
use PaxofiCloud\Integration\Email\Delivery\PostmarkDeliveryReports;
use PaxofiCloud\Integration\Email\Delivery\ResendDeliveryReports;
use PaxofiCloud\Integration\Provider\ProviderCredential;

/**
 * The delivery-report receivers that are switched on (E-15): one per webhook
 * secret present in the web tier's environment. Without its secret a
 * provider's receiver does not exist and its path answers 404.
 */
final class DeliveryReportSources
{
    /**
     * @param \Closure(string): (string|false) $getenv
     * @return array<string, DeliveryReportSource>
     */
    public static function fromEnvironment(\Closure $getenv): array
    {
        $sources = [];
        $brevo = $getenv('EMAIL_WEBHOOK_BREVO_TOKEN');
        if (is_string($brevo) && $brevo !== '') {
            $sources['brevo'] = new BrevoDeliveryReports(new ProviderCredential('brevo-webhook', self::strong('EMAIL_WEBHOOK_BREVO_TOKEN', $brevo)));
        }
        $postmark = $getenv('EMAIL_WEBHOOK_POSTMARK_SECRET');
        if (is_string($postmark) && $postmark !== '') {
            $sources['postmark'] = new PostmarkDeliveryReports(new ProviderCredential('postmark-webhook', self::strong('EMAIL_WEBHOOK_POSTMARK_SECRET', $postmark)));
        }
        $resend = $getenv('EMAIL_WEBHOOK_RESEND_SECRET');
        if (is_string($resend) && $resend !== '') {
            $sources['resend'] = new ResendDeliveryReports(new ProviderCredential('resend-webhook', $resend));
        }

        return $sources;
    }

    /** Shared secrets we choose ourselves: long enough that guessing is not an option (M-19). */
    private static function strong(string $name, #[\SensitiveParameter] string $value): string
    {
        if (preg_match('/^[A-Za-z0-9_-]{32,128}$/', $value) !== 1) {
            throw new \InvalidArgumentException($name . ' must be 32-128 letters, digits, "_" or "-".');
        }

        return $value;
    }
}
