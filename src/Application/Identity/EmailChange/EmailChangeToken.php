<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Identity\EmailChange;

/** Reads the one `token` field of a confirm or undo request (threat model §6.34, T-73). */
final class EmailChangeToken
{
    /**
     * Exactly `token`, 43 base64url characters (D-1). A token that cannot be
     * ours is reported like any other unusable link; other fields are input errors.
     *
     * @param array<array-key, mixed> $data
     * @throws EmailChangeRefused
     */
    public static function from(#[\SensitiveParameter] array $data): string
    {
        $errors = [];
        foreach (array_keys($data) as $key) {
            if ($key !== 'token') {
                $errors[is_string($key) && preg_match('/^[a-z_]{1,32}$/', $key) === 1 ? $key : '_unknown'] = 'unknown_field';
            }
        }
        if ($errors !== []) {
            throw EmailChangeRefused::invalid($errors);
        }
        $token = $data['token'] ?? null;
        if (!is_string($token) || preg_match('/^[A-Za-z0-9_-]{43}$/D', $token) !== 1) {
            throw new EmailChangeRefused(EmailChangeRefused::LINK_INVALID);
        }

        return $token;
    }
}
