<?php

declare(strict_types=1);

namespace YorvoLabs\Canary\Bridge\Shopware\Command;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use YorvoLabs\Canary\Health\HealthCheckRunner;
use YorvoLabs\Canary\Health\HealthStatus;

/**
 * Runs the readiness checks (the same as GET {prefix}/health/ready) in-process.
 *
 * Made for Kubernetes exec readiness probes and Docker HEALTHCHECK: no HTTP,
 * so no token, HTTPS or IP allowlist is involved.
 *
 *   bin/console canary:health:ready          one line per check
 *   bin/console canary:health:ready --json   the health+json body
 *
 * Exit code 0 when the status is pass or warn, 1 when it is fail (the HTTP
 * endpoint answers 200 and 503 for the same cases).
 */
#[AsCommand(
    name: 'canary:health:ready',
    description: 'Run the Canary readiness checks; exit code 1 when one fails',
)]
final class HealthReadyCommand extends Command
{
    public function __construct(
        private readonly HealthCheckRunner $runner,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('json', null, InputOption::VALUE_NONE, 'Print the result as JSON');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $result = $this->runner->run();

        if ($input->getOption('json') === true) {
            $output->writeln((string) json_encode($result->toArray(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        } else {
            foreach ($result->results as $check) {
                $output->writeln(sprintf(
                    '%-4s  %s (%d ms)%s',
                    $check->status->value,
                    $check->name,
                    $check->durationMs,
                    $check->error !== null ? ': ' . $check->error : '',
                ));
            }
            $output->writeln('status: ' . $result->status->value);
        }

        return $result->status === HealthStatus::FAIL ? Command::FAILURE : Command::SUCCESS;
    }
}
