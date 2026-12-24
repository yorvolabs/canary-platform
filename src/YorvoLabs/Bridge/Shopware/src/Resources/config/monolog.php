<?php

declare(strict_types=1);

use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

use function Symfony\Component\DependencyInjection\Loader\Configurator\service;

use YorvoLabs\Canary\Bridge\Shopware\Audit\MonologAuditLogger;
use YorvoLabs\Canary\Contract\AuditLoggerInterface;

return static function (ContainerConfigurator $container): void {
    $services = $container->services();

    // MonologAuditLogger is wired here (not in services.php) so that the
    // monolog.logger tag can co-locate with the service definition.
    //
    // The monolog.logger tag instructs Symfony's MonologBundle to replace
    // the injected $logger argument with a channel-specific logger instance
    // (monolog.logger.canary_audit). The channel is created on-demand by
    // MonologBundle — no separate channel registration is required.
    //
    // To configure log rotation / handlers for this channel, add to your
    // Shopware config/packages/monolog.yaml:
    //
    //     monolog:
    //         handlers:
    //             canary_audit:
    //                 type: rotating_file
    //                 path: "%kernel.logs_dir%/canary_audit.log"
    //                 level: info
    //                 max_files: 30
    //                 channels: [canary_audit]
    $services->set(MonologAuditLogger::class)
        ->args([service('logger')])
        ->tag('monolog.logger', ['channel' => 'canary_audit']);

    $services->alias(AuditLoggerInterface::class, MonologAuditLogger::class);
};
