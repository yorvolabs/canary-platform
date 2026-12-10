<?php

declare(strict_types=1);

namespace YorvoLabs\Canary\Bridge\Shopware\Tests\Unit\Administration\Controller;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Shopware\Core\PlatformRequest;
use Symfony\Component\Routing\Attribute\Route;
use YorvoLabs\Canary\Bridge\Shopware\Administration\Controller\CanaryAdminController;

/**
 * Pins the ACL privilege of every admin proxy route: reading needs
 * canary:viewer, the cache actions need canary:operator. A new route without a
 * privilege, or a new action left at canary:viewer, fails here.
 */
final class CanaryAdminControllerAclTest extends TestCase
{
    private const OPERATOR_ROUTES = [
        '/api/_action/canary/cache/opcache/reset',
        '/api/_action/canary/cache/shopware',
    ];

    /** @return array<string, list<string>> path → ACL privileges */
    private function routePrivileges(): array
    {
        $privileges = [];
        foreach ((new \ReflectionClass(CanaryAdminController::class))->getMethods() as $method) {
            foreach ($method->getAttributes(Route::class) as $attribute) {
                $route = $attribute->newInstance();
                self::assertIsString($route->path);
                $privileges[$route->path] = $route->defaults[PlatformRequest::ATTRIBUTE_ACL] ?? [];
            }
        }

        return $privileges;
    }

    #[Test]
    public function cache_actions_require_the_operator_privilege(): void
    {
        $privileges = $this->routePrivileges();

        foreach (self::OPERATOR_ROUTES as $path) {
            self::assertArrayHasKey($path, $privileges);
            self::assertSame(['canary:operator'], $privileges[$path], $path);
        }
    }

    #[Test]
    public function every_other_route_requires_the_viewer_privilege(): void
    {
        $others = array_diff_key($this->routePrivileges(), array_flip(self::OPERATOR_ROUTES));

        self::assertNotEmpty($others);
        foreach ($others as $path => $privilege) {
            self::assertSame(['canary:viewer'], $privilege, $path);
        }
    }

    #[Test]
    public function every_non_get_route_is_an_operator_route(): void
    {
        foreach ((new \ReflectionClass(CanaryAdminController::class))->getMethods() as $method) {
            foreach ($method->getAttributes(Route::class) as $attribute) {
                $route = $attribute->newInstance();
                self::assertIsString($route->path);
                if ($route->methods !== ['GET']) {
                    self::assertContains($route->path, self::OPERATOR_ROUTES, $route->path);
                }
            }
        }
    }
}
