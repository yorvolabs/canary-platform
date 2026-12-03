<?php

declare(strict_types=1);

namespace YorvoLabs\Canary\Bridge\Shopware\Tests\Unit\Command;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use YorvoLabs\Canary\Bridge\Shopware\Command\HealthReadyCommand;
use YorvoLabs\Canary\Contract\HealthCheckInterface;
use YorvoLabs\Canary\Health\HealthCheckResult;
use YorvoLabs\Canary\Health\HealthCheckRunner;

final class HealthReadyCommandTest extends TestCase
{
    #[Test]
    public function exits_0_when_all_checks_pass(): void
    {
        $tester = $this->tester(HealthCheckResult::pass('database', 3));

        self::assertSame(Command::SUCCESS, $tester->execute([]));
        self::assertStringContainsString('pass  database (3 ms)', $tester->getDisplay());
        self::assertStringContainsString('status: pass', $tester->getDisplay());
    }

    #[Test]
    public function exits_0_on_warn(): void
    {
        $tester = $this->tester(
            HealthCheckResult::pass('database', 3),
            HealthCheckResult::warn('elasticsearch', 5, 'yellow'),
        );

        self::assertSame(Command::SUCCESS, $tester->execute([]));
        self::assertStringContainsString('warn  elasticsearch (5 ms): yellow', $tester->getDisplay());
    }

    #[Test]
    public function exits_1_when_a_check_fails(): void
    {
        $tester = $this->tester(
            HealthCheckResult::pass('database', 3),
            HealthCheckResult::fail('cache', 1, 'connection refused'),
        );

        self::assertSame(Command::FAILURE, $tester->execute([]));
        self::assertStringContainsString('status: fail', $tester->getDisplay());
    }

    #[Test]
    public function json_option_prints_the_health_body(): void
    {
        $tester = $this->tester(HealthCheckResult::fail('cache', 1, 'connection refused'));

        self::assertSame(Command::FAILURE, $tester->execute(['--json' => true]));
        $body = json_decode($tester->getDisplay(), true);
        self::assertIsArray($body);
        self::assertSame('fail', $body['status']);
        self::assertSame('cache', $body['checks'][0]['name'] ?? null);
    }

    private function tester(HealthCheckResult ...$results): CommandTester
    {
        $checks = array_map(
            static fn(HealthCheckResult $r): HealthCheckInterface => new class ($r) implements HealthCheckInterface {
                public function __construct(private readonly HealthCheckResult $result) {}

                public function getName(): string
                {
                    return $this->result->name;
                }

                public function execute(): HealthCheckResult
                {
                    return $this->result;
                }
            },
            $results,
        );

        return new CommandTester(new HealthReadyCommand(new HealthCheckRunner($checks)));
    }
}
