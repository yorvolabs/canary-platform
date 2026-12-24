<?php

declare(strict_types=1);

namespace YorvoLabs\Canary\Tests\Unit\Diagnostics;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use YorvoLabs\Canary\Configuration\Options;
use YorvoLabs\Canary\Contract\HealthCheckInterface;
use YorvoLabs\Canary\Diagnostics\DiagnosticsResult;
use YorvoLabs\Canary\Diagnostics\NonCriticalChecksCheck;
use YorvoLabs\Canary\Health\HealthCheckRunner;

final class NonCriticalChecksCheckTest extends TestCase
{
    #[Test]
    public function it_passes_without_the_setting_and_with_known_names(): void
    {
        self::assertTrue($this->execute('')->pass);

        $result = $this->execute('elasticsearch');
        self::assertTrue($result->pass);
        self::assertStringContainsString('elasticsearch', (string) $result->message);
    }

    #[Test]
    public function it_names_unknown_checks(): void
    {
        $result = $this->execute('elasticsearch, elastic');

        self::assertFalse($result->pass);
        self::assertSame(['unknown' => ['elastic'], 'known' => ['database', 'elasticsearch']], $result->detail);
    }

    private function execute(string $setting): DiagnosticsResult
    {
        $checks = [];
        foreach (['database', 'elasticsearch'] as $name) {
            $check = $this->createStub(HealthCheckInterface::class);
            $check->method('getName')->willReturn($name);
            $checks[] = $check;
        }

        return (new NonCriticalChecksCheck(
            Options::fromArray(['CANARY_NON_CRITICAL_CHECKS' => $setting]),
            new HealthCheckRunner($checks),
        ))->execute();
    }
}
