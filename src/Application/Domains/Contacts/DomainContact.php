<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Domains\Contacts;

use PaxofiCloud\Application\Billing\BillingDetails;
use PaxofiCloud\Application\Billing\InvalidBillingDetails;
use PaxofiCloud\Application\Email\EmailAddress;

/**
 * A domain's registrant contact, sent as admin, tech and billing too
 * (THREAT-MODEL-PROVISIONING.md PV-322, PV-324). Checked by the same rules as
 * the invoice bill-to (BillingDetails), plus an email address. Never logged,
 * audited or put in a job row (PV-327).
 */
final readonly class DomainContact
{
    public const array FIELDS = ['full_name', 'company', 'email', 'phone', 'address_line1', 'address_line2', 'city', 'region', 'postcode', 'country'];

    private function __construct(
        public string $fullName,
        public ?string $company,
        public string $email,
        public string $phone,
        public string $addressLine1,
        public ?string $addressLine2,
        public string $city,
        public string $region,
        public string $postcode,
        public string $country,
    ) {
    }

    /**
     * @param array<array-key, mixed> $input exactly the FIELDS keys; company and address_line2 may be left out
     * @throws InvalidDomainContact with one message per bad field
     */
    public static function fromInput(array $input): self
    {
        $unknown = array_diff(array_map('strval', array_keys($input)), self::FIELDS);
        if ($unknown !== []) {
            throw new InvalidDomainContact(['form' => 'Unexpected fields.']);
        }
        $errors = [];
        $email = $input['email'] ?? null;
        $checkedEmail = null;
        if (!is_string($email) || trim($email) === '') {
            $errors['email'] = 'Required.';
        } else {
            try {
                $checkedEmail = (new EmailAddress($email))->value;
            } catch (\InvalidArgumentException) {
                $errors['email'] = 'Enter an email address like name@example.com.';
            }
        }
        $billing = null;
        try {
            $billing = BillingDetails::fromInput(array_diff_key($input, ['email' => true]));
        } catch (InvalidBillingDetails $e) {
            $errors += $e->errors;
        }
        if ($errors !== [] || $billing === null || $checkedEmail === null || $billing->postcode === null) {
            throw new InvalidDomainContact($errors === [] ? ['form' => 'Required fields are missing.'] : $errors);
        }

        return new self(
            $billing->fullName,
            $billing->company,
            $checkedEmail,
            $billing->phone,
            $billing->addressLine1,
            $billing->addressLine2,
            $billing->city,
            $billing->region,
            $billing->postcode,
            $billing->country,
        );
    }

    /** Rebuilds stored values without re-validating (they were validated when saved). */
    public static function stored(string $fullName, ?string $company, string $email, string $phone, string $line1, ?string $line2, string $city, string $region, string $postcode, string $country): self
    {
        return new self($fullName, $company, $email, $phone, $line1, $line2, $city, $region, $postcode, $country);
    }

    /** @return array<string, ?string> the public field map, same keys as FIELDS */
    public function toArray(): array
    {
        return [
            'full_name' => $this->fullName,
            'company' => $this->company,
            'email' => $this->email,
            'phone' => $this->phone,
            'address_line1' => $this->addressLine1,
            'address_line2' => $this->addressLine2,
            'city' => $this->city,
            'region' => $this->region,
            'postcode' => $this->postcode,
            'country' => $this->country,
        ];
    }

    public function same(?self $other): bool
    {
        return $other !== null && $this->toArray() === $other->toArray();
    }

    /** PV-330: a new address restarts the registrar's verification. The domain part is compared without case. */
    public function emailDiffers(?self $other): bool
    {
        return $other === null || strcasecmp($this->email, $other->email) !== 0;
    }
}
