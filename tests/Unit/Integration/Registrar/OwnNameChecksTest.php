<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Integration\Registrar;

use PaxofiCloud\Application\Audit\AuditTrail;
use PaxofiCloud\Application\Contracts\AvailabilityChecker;
use PaxofiCloud\Application\Registrar\RegistrarUnavailable;
use PaxofiCloud\Application\Registrar\RegistrarWriteGuard;
use PaxofiCloud\Integration\Provider\ProviderCredential;
use PaxofiCloud\Integration\Registrar\Dynadot\DynadotAvailability;
use PaxofiCloud\Integration\Registrar\Dynadot\DynadotClient;
use PaxofiCloud\Integration\Registrar\Dynadot\DynadotCredential;
use PaxofiCloud\Integration\Registrar\Dynadot\DynadotEnvironment;
use PaxofiCloud\Integration\Registrar\Namecheap\NamecheapAvailability;
use PaxofiCloud\Integration\Registrar\Namecheap\NamecheapClient;
use PaxofiCloud\Integration\Registrar\Namecheap\NamecheapEnvironment;
use PaxofiCloud\Integration\Registrar\Spaceship\SpaceshipAvailability;
use PaxofiCloud\Integration\Registrar\Spaceship\SpaceshipClient;
use PaxofiCloud\Tests\Support\FakeProviderTransport;
use PaxofiCloud\Tests\Support\FixedClock;
use PaxofiCloud\Tests\Support\InMemoryAuditLog;
use PaxofiCloud\Tests\Support\RecordingLogger;
use PaxofiCloud\Tests\Support\StaticCredentialSource;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The own name checks of Namecheap, Dynadot and Spaceship (THREAT-MODEL-PROVISIONING.md PV-378 to PV-380, PV-T166). */
final class OwnNameChecksTest extends TestCase
{
    private const string UUID = '3f2504e0-4f89-41d3-9a0c-0305e82c3301';
    private const array DYNADOT = ['api_key' => 'dynadot-key-123456', 'api_secret' => 'dynadot-secret-123456'];
    private const array ROUTES = [
        'namecheap' => ['POST', '/xml.response'],
        'dynadot' => ['GET', '/domains/example.com/search'],
        'spaceship' => ['GET', '/domains/example.com/available'],
    ];

    private FakeProviderTransport $transport;

    protected function setUp(): void
    {
        $this->transport = new FakeProviderTransport();
    }

    private function check(string $registrar): AvailabilityChecker
    {
        // Writes are off: a check is a read, so the guard lets it through (DR-4).
        $guard = new RegistrarWriteGuard(false, new AuditTrail(new InMemoryAuditLog(), new FixedClock(new \DateTimeImmutable('2026-12-24T09:00:00Z')), new RecordingLogger()));
        $credentials = new StaticCredentialSource([
            'namecheap' => json_encode(['api_user' => 'paxofi', 'username' => 'paxofi', 'api_key' => str_repeat('a', 32), 'client_ip' => '8.8.4.4'], JSON_THROW_ON_ERROR),
            'dynadot' => json_encode(self::DYNADOT, JSON_THROW_ON_ERROR),
            'spaceship' => json_encode(['api_key' => 'spaceship-key-123456', 'api_secret' => 'spaceship-secret-1234567890'], JSON_THROW_ON_ERROR),
        ]);

        return match ($registrar) {
            'namecheap' => new NamecheapAvailability(new NamecheapClient($this->transport, $credentials, 'namecheap', NamecheapEnvironment::Live, $guard)),
            'dynadot' => new DynadotAvailability(new DynadotClient($this->transport, $credentials, 'dynadot', DynadotEnvironment::Live, $guard, static function (int $ms): void {
                self::fail('a check never waits inside the call');
            }, static fn (): string => self::UUID)),
            default => new SpaceshipAvailability(new SpaceshipClient($this->transport, $credentials, 'spaceship', $guard)),
        };
    }

    /** The answer as "status" or "status premium", or the failure reason after "!". */
    private function ask(string $registrar, int $status, string $body): string
    {
        [$method, $path] = self::ROUTES[$registrar];
        $this->transport->expectRaw($method, $path, $status, $body);
        try {
            $answer = $this->check($registrar)->checkAvailability(['example.com'])['example.com'] ?? null;
        } catch (RegistrarUnavailable $e) {
            return '!' . $e->reason;
        }

        return $answer === null ? 'none' : $answer->status . ($answer->premium ? ' premium' : '');
    }

    private static function xml(string $attributes): string
    {
        return '<?xml version="1.0" encoding="utf-8"?><ApiResponse Status="OK" xmlns="http://api.namecheap.com/xml.response"><Errors /><CommandResponse Type="namecheap.domains.check"><DomainCheckResult '
            . $attributes . ' /></CommandResponse></ApiResponse>';
    }

    private static function xmlError(string $number): string
    {
        return '<?xml version="1.0" encoding="utf-8"?><ApiResponse Status="ERROR" xmlns="http://api.namecheap.com/xml.response"><Errors><Error Number="' . $number . '">text</Error></Errors></ApiResponse>';
    }

    /** @return iterable<string, array{string, int, string, string}> */
    public static function replies(): iterable
    {
        $nc = 'Domain="example.com" ErrorNo="0" ';
        yield 'namecheap free' => ['namecheap', 200, self::xml($nc . 'Available="true" IsPremiumName="false" EapFee="0.0"'), 'available'];
        yield 'namecheap free, no fee named' => ['namecheap', 200, self::xml('Domain="EXAMPLE.com" Available="true" IsPremiumName="false"'), 'available'];
        yield 'namecheap taken' => ['namecheap', 200, self::xml($nc . 'Available="false" IsPremiumName="false"'), 'taken'];
        yield 'namecheap premium' => ['namecheap', 200, self::xml($nc . 'Available="true" IsPremiumName="true" PremiumRegistrationPrice="13000"'), 'available premium'];
        yield 'namecheap early access' => ['namecheap', 200, self::xml($nc . 'Available="true" IsPremiumName="false" EapFee="120.50"'), 'available premium'];
        yield 'namecheap no premium flag' => ['namecheap', 200, self::xml($nc . 'Available="true"'), 'unknown'];
        yield 'namecheap no answer' => ['namecheap', 200, self::xml($nc . 'IsPremiumName="false"'), 'unknown'];
        yield 'namecheap error on the name' => ['namecheap', 200, self::xml('Domain="example.com" ErrorNo="2030280" Available="true" IsPremiumName="false"'), 'unknown'];
        yield 'namecheap another name' => ['namecheap', 200, self::xml('Domain="other.com" Available="true" IsPremiumName="false"'), '!malformed'];
        yield 'namecheap extension not sold' => ['namecheap', 200, self::xmlError('2030280'), 'unknown'];
        yield 'namecheap key refused' => ['namecheap', 200, self::xmlError('1011150'), '!unauthorised'];
        yield 'namecheap other error' => ['namecheap', 200, self::xmlError('3031510'), '!provider_error'];
        yield 'namecheap not xml' => ['namecheap', 200, 'busy', '!malformed'];

        $dy = static fn (string $data, string $code = '200'): string => '{"code":' . $code . ',"message":"x","data":{"domain_name":"example.com"' . $data . '}}';
        yield 'dynadot free' => ['dynadot', 200, $dy(',"available":"Yes","premium":"no","price_list":[]'), 'available'];
        yield 'dynadot taken' => ['dynadot', 200, $dy(',"available":"No"'), 'taken'];
        yield 'dynadot premium' => ['dynadot', 200, $dy(',"available":"Yes","premium":"yes"'), 'available premium'];
        yield 'dynadot no premium flag' => ['dynadot', 200, $dy(',"available":"Yes"'), 'unknown'];
        yield 'dynadot another shape' => ['dynadot', 200, $dy(',"available":true,"premium":false'), 'unknown'];
        yield 'dynadot refused in the body' => ['dynadot', 200, $dy('', '400'), 'unknown'];
        yield 'dynadot key refused in the body' => ['dynadot', 200, $dy('', '401'), '!unauthorised'];
        yield 'dynadot no code' => ['dynadot', 200, '{"data":{"domain_name":"example.com","available":"Yes","premium":"no"}}', '!malformed'];
        yield 'dynadot another name' => ['dynadot', 200, '{"code":200,"data":{"domain_name":"other.com","available":"Yes","premium":"no"}}', '!malformed'];
        yield 'dynadot not json' => ['dynadot', 200, 'busy', '!malformed'];

        $sp = static fn (string $rest): string => '{"domain":"example.com"' . $rest . '}';
        yield 'spaceship free' => ['spaceship', 200, $sp(',"result":"available","premiumPricing":[]'), 'available'];
        yield 'spaceship taken' => ['spaceship', 200, $sp(',"result":"taken","premiumPricing":[]'), 'taken'];
        yield 'spaceship premium' => ['spaceship', 200, $sp(',"result":"available","premiumPricing":[{"operation":"register","price":900,"currency":"USD"}]'), 'available premium'];
        yield 'spaceship no premium list' => ['spaceship', 200, $sp(',"result":"available"'), 'unknown'];
        yield 'spaceship new result' => ['spaceship', 200, $sp(',"result":"checkTimedOut","premiumPricing":[]'), 'unknown'];
        yield 'spaceship another name' => ['spaceship', 200, '{"domain":"other.com","result":"available","premiumPricing":[]}', '!malformed'];
        yield 'spaceship not json' => ['spaceship', 200, 'busy', '!malformed'];

        foreach (array_keys(self::ROUTES) as $registrar) {
            foreach ([400 => 'unknown', 422 => 'unknown', 401 => '!unauthorised', 403 => '!unauthorised', 429 => '!rate_limited', 500 => '!provider_error', 503 => '!provider_error'] as $status => $expected) {
                yield $registrar . ' http ' . $status => [$registrar, $status, '', $expected];
            }
        }
    }

    #[DataProvider('replies')]
    public function testOnlyAnExactAnswerIsAvailable(string $registrar, int $status, string $body, string $expected): void
    {
        self::assertSame($expected, $this->ask($registrar, $status, $body));
        self::assertCount(1, $this->transport->sent, 'one call, never retried inside the check');
    }

    public function testOnlyTheNameIsSent(): void
    {
        $this->ask('namecheap', 500, '');
        $form = $this->transport->sent[0]['request']->form ?? [];
        self::assertSame(['namecheap.domains.check', 'example.com'], [$form['Command'] ?? null, $form['DomainList'] ?? null]);
        self::assertSame(['ApiUser', 'ApiKey', 'UserName', 'ClientIp', 'Command', 'DomainList'], array_keys($form));

        $this->ask('dynadot', 500, '');
        $request = $this->transport->sent[1]['request'];
        self::assertSame(['show_price' => 'true', 'currency' => 'usd'], $request->query);
        // DY-3: the signature covers the query too.
        $signed = DynadotCredential::from(new ProviderCredential('dynadot', json_encode(self::DYNADOT, JSON_THROW_ON_ERROR)))->sign('/restful/v2/domains/example.com/search?show_price=true&currency=usd', self::UUID, '');
        self::assertSame($signed, $request->headers['X-Signature'] ?? null);
    }

    public function testExactlyOneValidNameIsAskedAbout(): void
    {
        foreach (array_keys(self::ROUTES) as $registrar) {
            foreach ([[], ['a.com', 'b.com'], ['not a name']] as $names) {
                try {
                    $this->check($registrar)->checkAvailability($names);
                    self::fail('refused before any call');
                } catch (\InvalidArgumentException) {
                    self::addToAssertionCount(1);
                }
            }
        }
        self::assertSame([], $this->transport->sent);
    }
}
