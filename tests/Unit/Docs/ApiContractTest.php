<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Docs;

use PaxofiCloud\Http\CustomerRoutes;
use PaxofiCloud\Tests\Support\ApiContract;
use PaxofiCloud\Tests\Support\TenantIsolationCases;
use PHPUnit\Framework\TestCase;

/** docs/engineering/API-CONTRACT.md names every customer route, error code and webhook there is, and nothing else. */
final class ApiContractTest extends TestCase
{
    /** Refusal reasons that share a class with customer refusals but never leave as an answer to a customer. */
    private const array NEVER_SENT = [
        // Existing domains: the staff side. A customer gets `invalid` or `code_not_accepted` (E-04).
        'already_here', 'already_shared', 'customer_not_ready', 'domain_busy', 'domain_unavailable', 'proposal_pending', 'same_staff', 'step_up_failed',
        // Two-step verification resets: the staff side.
        'customer_not_found', 'mfa_reset_pending', 'second_person_required', 'step_up_required',
        // Domains registered elsewhere: the staff side (PV-411).
        'outside_not_changed',
        // Support tickets: the staff side.
        'saved_reply_not_found', 'title_taken',
        // Only the automatic renewal pays from credit.
        'insufficient_credit',
    ];

    public function testEveryRouteIsInTheContractWithItsAccess(): void
    {
        $access = array_map(static fn (string $rule): string => match ($rule) {
            CustomerRoutes::PUBLIC => 'public',
            CustomerRoutes::PERSONAL => 'signed in',
            default => $rule,
        }, CustomerRoutes::RULES);
        self::assertSame($access, array_map(static fn (array $row): string => $row['access'], ApiContract::routes()));
    }

    /** The requests the isolation test really sends use only fields the contract names. */
    public function testRequestsUseTheListedFields(): void
    {
        $wrong = [];
        foreach (ApiContract::routes() as $route => $row) {
            // Each email provider has its own settings, so the contract does not list them.
            foreach (str_starts_with($route, 'POST /api/v1/domains/dns/email') ? [] : array_keys(TenantIsolationCases::NAMES_AN_OBJECT[$route] ?? []) as $field) {
                if (!str_contains($row['takes'], '`' . $field . '`')) {
                    $wrong[] = $route . ' ' . $field;
                }
            }
        }
        self::assertSame([], $wrong);
    }

    public function testEveryErrorCodeIsInTheContract(): void
    {
        $sent = array_diff(array_keys(self::codes()), self::NEVER_SENT);
        sort($sent);
        $listed = array_keys(ApiContract::errors());
        sort($listed);
        self::assertSame($sent, $listed);
    }

    /** A code written beside its status in the code has that status in the contract. */
    public function testErrorCodesHaveTheirStatus(): void
    {
        $errors = ApiContract::errors();
        $wrong = [];
        foreach (self::codes() as $code => $statuses) {
            foreach (array_diff($statuses, $errors[$code] ?? $statuses) as $status) {
                $wrong[] = $code . ' ' . $status;
            }
        }
        self::assertSame([], $wrong);
    }

    public function testTheIdempotentRoutesAreListed(): void
    {
        $section = self::section('## 4.');
        preg_match_all('/^- `(POST [^`]+)`$/m', $section, $listed);
        $reads = array_sum(array_map(static fn (string $file): int => substr_count(self::read($file), "header('idempotency-key')"), self::customerFiles()));
        self::assertCount($reads, $listed[1]);
        self::assertSame([], array_values(array_diff($listed[1], array_keys(CustomerRoutes::RULES))));
        foreach ($listed[1] as $route) {
            self::assertSame([201, 200], ApiContract::routes()[$route]['statuses'], $route);
        }
    }

    public function testEveryAcceptedRequestSaysWhereItsResultIs(): void
    {
        $section = self::section('## 5.');
        $words = ['auth/register', 'auth/resend-verification', 'auth/password-reset/request', 'domains/existing', 'domains/existing/code', 'account/email'];
        $missing = [];
        foreach (ApiContract::routes() as $route => $row) {
            $explained = str_contains($section, '`' . $route . '`') || str_starts_with($route, 'POST /api/v1/domains/dns/') || in_array(substr($route, strlen('POST /api/v1/')), $words, true);
            if (in_array(202, $row['statuses'], true) && !$explained) {
                $missing[] = $route;
            }
        }
        self::assertSame([], $missing);
    }

    public function testEveryWebhookIsListed(): void
    {
        preg_match_all("~->post\\('(/webhooks/[^']+)'~", self::read(self::root() . '/src/Infrastructure/Providers/HttpProvider.php'), $registered);
        preg_match_all('~^\| `POST (/webhooks/[^`]+)`~m', ApiContract::text(), $listed);
        self::assertNotSame([], $registered[1]);
        self::assertSame($registered[1], $listed[1]);
    }

    /** @return array<string, list<int>> every code a customer route can send => the statuses written beside it */
    private static function codes(): array
    {
        $codes = [];
        foreach (self::customerFiles() as $file) {
            $source = self::read($file);
            preg_match_all("/ProblemDetails::response\\(\\s*([^,()]+),\\s*'([a-z_]*[a-z])'/", $source, $written, PREG_SET_ORDER);
            foreach ($written as [, $status, $code]) {
                $codes[$code] = [...($codes[$code] ?? []), ...(ctype_digit($status) ? [(int) $status] : [])];
            }
            preg_match_all('/^use (PaxofiCloud\\\\[\w\\\\]+Refused);/m', $source, $classes);
            foreach ($classes[1] as $class) {
                self::assertTrue(class_exists($class));
                foreach ((new \ReflectionClass($class))->getConstants() as $code) {
                    self::assertIsString($code);
                    $codes[$code] ??= [];
                }
            }
        }
        // Chosen by a condition, so not written beside a status.
        foreach (['method_not_allowed' => 'RouteFallbackMiddleware', 'route_not_found' => 'RouteFallbackMiddleware', 'service_unavailable' => 'ErrorBoundaryMiddleware'] as $code => $middleware) {
            self::assertStringContainsString("'" . $code . "'", self::read(self::root() . '/src/Http/Middleware/' . $middleware . '.php'));
            $codes[$code] ??= [];
        }

        return $codes;
    }

    /** @return list<string> the HTTP code that answers customers; the staff console and the webhooks have their own sections */
    private static function customerFiles(): array
    {
        $files = [];
        foreach (['', '/Controllers', '/Middleware'] as $folder) {
            array_push($files, ...(glob(self::root() . '/src/Http' . $folder . '/*.php') ?: []));
        }

        return array_values(array_filter($files, static fn (string $file): bool => !str_contains(basename($file), 'Admin') && !str_contains(basename($file), 'Webhook')));
    }

    private static function section(string $heading): string
    {
        $from = strstr(ApiContract::text(), $heading);
        self::assertIsString($from);

        return explode("\n## ", $from)[0];
    }

    private static function root(): string
    {
        return dirname(__DIR__, 3);
    }

    private static function read(string $file): string
    {
        return (string) file_get_contents($file);
    }
}
