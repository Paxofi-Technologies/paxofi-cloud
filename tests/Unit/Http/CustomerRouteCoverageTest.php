<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Http;

use PaxofiCloud\Http\CustomerRoutes;
use PHPUnit\Framework\TestCase;

/**
 * THREAT-MODEL-IDENTITY §6.33, T-67: every customer API route has a rule, and
 * every rule names a real route, so a new route cannot ship without a
 * decision about who may call it.
 */
final class CustomerRouteCoverageTest extends TestCase
{
    /** @return list<string> */
    private static function registeredRoutes(): array
    {
        $source = file_get_contents(dirname(__DIR__, 3) . '/src/Infrastructure/Providers/HttpProvider.php');
        self::assertIsString($source);
        preg_match_all("~->(get|post)\\('(/api/v1[^']*)'~", $source, $plain, PREG_SET_ORDER);
        preg_match_all("~->controller\\('([A-Z]+)', '(/api/v1[^']*)'~", $source, $controllers, PREG_SET_ORDER);
        $routes = [];
        foreach ($plain as $match) {
            $routes[] = strtoupper($match[1]) . ' ' . $match[2];
        }
        foreach ($controllers as $match) {
            $routes[] = $match[1] . ' ' . $match[2];
        }
        self::assertSame(substr_count($source, "'/api/v1"), count($routes), 'every /api/v1 route is registered in a form this test reads');
        sort($routes);

        return $routes;
    }

    public function testEveryRegisteredRouteHasARuleAndEveryRuleARoute(): void
    {
        $rules = array_keys(CustomerRoutes::RULES);
        sort($rules);
        self::assertSame(self::registeredRoutes(), $rules);
    }

    public function testEveryRuleIsPublicPersonalOrAKnownPermission(): void
    {
        foreach (CustomerRoutes::RULES as $route => $rule) {
            self::assertTrue(
                $rule === CustomerRoutes::PUBLIC || $rule === CustomerRoutes::PERSONAL || CustomerRoutes::permission($rule) !== null,
                $route,
            );
        }
    }
}
