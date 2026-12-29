<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Docs;

use PaxofiCloud\Domain\Providers\ProviderConnection;
use PHPUnit\Framework\TestCase;

/** Every secret a workflow or a server uses is in docs/engineering/SECRETS-AND-ACCESS.md, and nothing there is gone. */
final class SecretsRegisterTest extends TestCase
{
    private const string ROOT = __DIR__ . '/../../../';

    public function testEveryWorkflowSecretIsRegisteredAndEveryRegisteredOneIsUsed(): void
    {
        $used = self::names('/\bsecrets\.([A-Z][A-Z0-9_]+)/', ...self::files('.github/workflows/*.yml'));
        $rows = self::section('## 1. Set by a person in GitHub', '## 2.');
        preg_match_all('/^\|([^|]+)\|/m', $rows, $cells);
        preg_match_all('/`([A-Z][A-Z0-9_]+)`/', implode('', $cells[1]), $registered);
        $registered = array_values(array_unique($registered[1]));
        sort($registered);

        self::assertGreaterThan(30, count($used));
        self::assertSame($used, $registered);
    }

    public function testEveryServerFileIsRegisteredAndEveryRegisteredOneIsUsed(): void
    {
        $used = self::names('/(?<!\$)\b([a-z][a-z-]*\.env)\b/', 'deploy/staging/compose.yaml', 'deploy/production/compose.yaml', 'deploy/staging/host/paxoficloud-deploy');
        preg_match_all('/`([a-z-]+\.env)`/', self::section('## 3. Made on the server', '## 4.'), $registered);
        $registered = array_values(array_unique($registered[1]));
        sort($registered);

        self::assertGreaterThan(15, count($used));
        self::assertSame($used, $registered);
    }

    public function testEveryProviderHasARowSayingWhatItsKeyCanDo(): void
    {
        preg_match_all('/^\| `([a-z0-9]+)` \|(?: [^|]+ \|){3}$/m', self::section('## 7. What each provider key can do', '**If a provider itself'), $rows);

        self::assertSame(array_map(static fn (ProviderConnection $p): string => $p->value, ProviderConnection::cases()), $rows[1]);
    }

    /** @return list<string> */
    private static function names(string $pattern, string ...$files): array
    {
        $names = [];
        foreach ($files as $file) {
            preg_match_all($pattern, (string) file_get_contents(self::ROOT . $file), $found);
            $names = [...$names, ...$found[1]];
        }
        $names = array_values(array_diff(array_unique($names), ['GITHUB_TOKEN']));
        sort($names);

        return $names;
    }

    /** @return list<string> */
    private static function files(string $pattern): array
    {
        return array_map(static fn (string $path): string => substr($path, strlen(self::ROOT)), glob(self::ROOT . $pattern) ?: []);
    }

    private static function section(string $from, string $to): string
    {
        $text = (string) file_get_contents(self::ROOT . 'docs/engineering/SECRETS-AND-ACCESS.md');
        $start = strpos($text, $from);
        $end = strpos($text, $to);
        self::assertIsInt($start);
        self::assertIsInt($end);

        return substr($text, $start, $end - $start);
    }
}
