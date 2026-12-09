<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Billing\Documents;

use PaxofiCloud\Application\Audit\AuditEvent;
use PaxofiCloud\Application\Audit\AuditEventType;
use PaxofiCloud\Application\Audit\AuditTrail;
use PaxofiCloud\Application\Audit\ClientContext;
use PaxofiCloud\Application\Contracts\Clock;
use PaxofiCloud\Application\Contracts\RateLimiter;
use PaxofiCloud\Application\Contracts\SellerDetailsStore;
use PaxofiCloud\Application\Staff\StaffAuthorizer;
use PaxofiCloud\Domain\Staff\Permission;

/**
 * The Seller details page (THREAT-MODEL-PAYMENTS.md PD-4, PD-10, PT-68):
 * the details printed on invoices and credit notes. `catalogue.view` reads;
 * a change needs `catalogue.manage` plus a fresh authenticator code, at most
 * 5 tries per 15 minutes (the DX-11 rule, as Payment fees). The whole set is
 * saved at once and must pass SellerDetails' validation. Every change is
 * audited with the fields that changed, never their values.
 */
final readonly class SellerDetailsAdmin
{
    public const int MAX_ADDRESS_LINES = 5;
    public const int MAX_LINE_LENGTH = 76; // five lines and their separators stay within the 400-character address
    private const int STEP_UP_ATTEMPTS = 5;
    private const int STEP_UP_WINDOW = 900;
    private const array FIELDS = ['name', 'address_lines', 'rc', 'tin', 'vat', 'email', 'code'];
    /** Stored key => the audit code for it. */
    private const array AUDITED = ['name' => 'name', 'address' => 'address', 'rc' => 'rc', 'tin' => 'tin', 'vat' => 'vat', 'email' => 'email'];

    /** @param \Closure(string, string, ClientContext): bool $verifyCode staff ID, authenticator or recovery code, client (§6.28) */
    public function __construct(
        private StaffAuthorizer $authorizer,
        private SellerDetailsStore $store,
        private RateLimiter $limiter,
        private \Closure $verifyCode,
        private Clock $clock,
        private AuditTrail $audit,
    ) {
    }

    /**
     * @return array{
     *     can_manage: bool,
     *     complete: bool,
     *     details: array{name: string, address_lines: list<string>, rc: string, tin: string, vat: string, email: string}|null,
     *     updated_at: ?string
     * }
     * @throws \PaxofiCloud\Application\Staff\StaffPermissionDenied
     */
    public function overview(string $staffId, ClientContext $client): array
    {
        $principal = $this->authorizer->authorize($staffId, Permission::CatalogueView, $client);
        $stored = $this->store->current();
        $details = null;
        $complete = false;
        if ($stored !== null) {
            $updatedAt = $stored['updated_at'];
            unset($stored['updated_at']);
            $complete = SellerDetails::fromSettings($stored) !== null;
            $details = [
                'name' => $stored['name'],
                'address_lines' => array_values(array_filter(array_map('trim', explode('|', $stored['address'])), static fn (string $l): bool => $l !== '')),
                'rc' => $stored['rc'],
                'tin' => $stored['tin'],
                'vat' => $stored['vat'],
                'email' => $stored['email'],
            ];
        }

        return [
            'can_manage' => $principal->can(Permission::CatalogueManage),
            'complete' => $complete,
            'details' => $details,
            'updated_at' => isset($updatedAt) ? $updatedAt->format(\DATE_ATOM) : null,
        ];
    }

    /**
     * @param array<array-key, mixed> $input name, address_lines, rc, tin, vat, email, code
     * @throws SellerDetailsChangeRefused|\PaxofiCloud\Application\Staff\StaffPermissionDenied
     */
    public function change(string $staffId, ClientContext $client, array $input): void
    {
        $this->authorizer->authorize($staffId, Permission::CatalogueManage, $client);
        $retry = $this->limiter->hit('staff:seller_details:' . $staffId, self::STEP_UP_ATTEMPTS, self::STEP_UP_WINDOW);
        if ($retry > 0) {
            throw new SellerDetailsChangeRefused(SellerDetailsChangeRefused::THROTTLED, $retry);
        }
        $code = $input['code'] ?? null;
        if (!is_string($code) || !($this->verifyCode)($staffId, $code, $client)) {
            $this->audit->record(AuditEventType::SELLER_DETAILS_CHANGE_REFUSED, AuditEvent::FAILURE, $client, details: ['actor' => $staffId, 'reason' => SellerDetailsChangeRefused::STEP_UP]);

            throw new SellerDetailsChangeRefused(SellerDetailsChangeRefused::STEP_UP);
        }
        $settings = self::settings($input);
        $before = $this->store->current();
        $changed = [];
        foreach (self::AUDITED as $key => $auditCode) {
            if ($before === null || $before[$key] !== $settings[$key]) {
                $changed[] = $auditCode;
            }
        }
        if ($changed === []) {
            return;
        }
        $this->store->save($settings, $staffId, $this->clock->now());
        $this->audit->record(AuditEventType::SELLER_DETAILS_CHANGED, AuditEvent::SUCCESS, $client, details: [
            'actor' => $staffId,
            'changed' => implode('.', $changed),
            'complete' => 'yes',
        ]);
    }

    /**
     * @param array<array-key, mixed> $input
     * @return array{name: string, address: string, rc: string, tin: string, vat: string, email: string}
     */
    private static function settings(array $input): array
    {
        $keys = array_keys($input);
        sort($keys);
        $expected = self::FIELDS;
        sort($expected);
        if ($keys !== $expected) {
            throw new SellerDetailsChangeRefused(SellerDetailsChangeRefused::INVALID);
        }
        $text = [];
        foreach (['name', 'rc', 'tin', 'vat', 'email'] as $key) {
            if (!is_string($input[$key])) {
                throw new SellerDetailsChangeRefused(SellerDetailsChangeRefused::INVALID);
            }
            $text[$key] = trim($input[$key]);
        }
        $lines = $input['address_lines'];
        if (!is_array($lines) || !array_is_list($lines) || $lines === [] || count($lines) > self::MAX_ADDRESS_LINES) {
            throw new SellerDetailsChangeRefused(SellerDetailsChangeRefused::INVALID);
        }
        $clean = [];
        foreach ($lines as $line) {
            if (!is_string($line) || str_contains($line, '|') || trim($line) === '' || mb_strlen(trim($line)) > self::MAX_LINE_LENGTH) {
                throw new SellerDetailsChangeRefused(SellerDetailsChangeRefused::INVALID);
            }
            $clean[] = trim($line);
        }
        $settings = [
            'name' => $text['name'],
            'address' => implode('|', $clean),
            'rc' => $text['rc'],
            'tin' => $text['tin'],
            'vat' => $text['vat'],
            'email' => $text['email'],
        ];
        if (SellerDetails::fromSettings($settings) === null) {
            throw new SellerDetailsChangeRefused(SellerDetailsChangeRefused::INVALID);
        }

        return $settings;
    }
}
