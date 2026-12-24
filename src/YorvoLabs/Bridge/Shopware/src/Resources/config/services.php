<?php

declare(strict_types=1);

use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\Adapter\Cache\CacheClearer;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

use function Symfony\Component\DependencyInjection\Loader\Configurator\service;
use function Symfony\Component\DependencyInjection\Loader\Configurator\service_closure;
use function Symfony\Component\DependencyInjection\Loader\Configurator\tagged_iterator;

use YorvoLabs\Canary\Auth\IpAllowlistChecker;
use YorvoLabs\Canary\Auth\RequestGuardSubscriber;
use YorvoLabs\Canary\Auth\TokenAuthenticator;
use YorvoLabs\Canary\Bridge\Shopware\Administration\CanaryControllerLocator;
use YorvoLabs\Canary\Bridge\Shopware\Administration\Controller\CanaryAdminController;
use YorvoLabs\Canary\Bridge\Shopware\Command\GenerateTokenCommand;
use YorvoLabs\Canary\Bridge\Shopware\Command\HealthReadyCommand;
use YorvoLabs\Canary\Bridge\Shopware\Configuration\ShopwareConfigProvider;
use YorvoLabs\Canary\Bridge\Shopware\Controller\Cache\AdapterFlushController;
use YorvoLabs\Canary\Bridge\Shopware\Controller\Cache\OpcacheController;
use YorvoLabs\Canary\Bridge\Shopware\Controller\Cache\ShopwareCacheController;
use YorvoLabs\Canary\Bridge\Shopware\Controller\Deploy\MaintenanceController;
use YorvoLabs\Canary\Bridge\Shopware\Controller\Deploy\PostDeployController;
use YorvoLabs\Canary\Bridge\Shopware\Controller\Deploy\PreDeployController;
use YorvoLabs\Canary\Bridge\Shopware\Controller\Diagnostics\ConfigController;
use YorvoLabs\Canary\Bridge\Shopware\Controller\Diagnostics\EnvController;
use YorvoLabs\Canary\Bridge\Shopware\Controller\Diagnostics\LogController;
use YorvoLabs\Canary\Bridge\Shopware\Controller\Diagnostics\PluginsController;
use YorvoLabs\Canary\Bridge\Shopware\Controller\Diagnostics\QueueController;
use YorvoLabs\Canary\Bridge\Shopware\Controller\Health\LivenessController;
use YorvoLabs\Canary\Bridge\Shopware\Controller\Health\MetricsController;
use YorvoLabs\Canary\Bridge\Shopware\Controller\Health\ReadinessController;
use YorvoLabs\Canary\Bridge\Shopware\Controller\Mail\TestMailController;
use YorvoLabs\Canary\Bridge\Shopware\DependencyInjection\AuthServiceFactory;
use YorvoLabs\Canary\Bridge\Shopware\Diagnostics\AppEnvCheck;
use YorvoLabs\Canary\Bridge\Shopware\Diagnostics\MailerTransportCheck;
use YorvoLabs\Canary\Bridge\Shopware\Diagnostics\QueueTransportCheck;
use YorvoLabs\Canary\Bridge\Shopware\Health\CacheAdapterCheck;
use YorvoLabs\Canary\Bridge\Shopware\Health\DatabaseCheck;
use YorvoLabs\Canary\Bridge\Shopware\Health\ElasticsearchCheck;
use YorvoLabs\Canary\Bridge\Shopware\Health\FilesystemCheck;
use YorvoLabs\Canary\Bridge\Shopware\Health\MailDeliveryCheck;
use YorvoLabs\Canary\Bridge\Shopware\Health\MessageQueueCheck;
use YorvoLabs\Canary\Bridge\Shopware\Health\ScheduledTasksCheck;
use YorvoLabs\Canary\Bridge\Shopware\Mail\MailErrorSummary;
use YorvoLabs\Canary\Bridge\Shopware\Mail\MailResultSubscriber;
use YorvoLabs\Canary\Bridge\Shopware\Mail\MailSettings;
use YorvoLabs\Canary\Bridge\Shopware\Mail\MailStateStore;
use YorvoLabs\Canary\Bridge\Shopware\Mail\MailTestQuota;
use YorvoLabs\Canary\Bridge\Shopware\Mail\TestMailSender;
use YorvoLabs\Canary\Bridge\Shopware\Maintenance\SalesChannelMaintenance;
use YorvoLabs\Canary\Bridge\Shopware\Queue\MessengerQueueStats;
use YorvoLabs\Canary\Bridge\Shopware\Routing\RouteScopeWhitelist;
use YorvoLabs\Canary\Configuration\Options;
use YorvoLabs\Canary\Contract\AuditLoggerInterface;
use YorvoLabs\Canary\Contract\RateLimiterInterface;
use YorvoLabs\Canary\Deploy\DeployHookRunner;
use YorvoLabs\Canary\Diagnostics\DiagnosticsRunner;
use YorvoLabs\Canary\Diagnostics\NonCriticalChecksCheck;
use YorvoLabs\Canary\Diagnostics\SensitiveValueMasker;
use YorvoLabs\Canary\Diagnostics\TokenStrengthCheck;
use YorvoLabs\Canary\Health\HealthCheckRunner;
use YorvoLabs\Canary\RateLimit\FileBasedRateLimiter;
use YorvoLabs\Canary\Response\PrometheusFormatter;
use YorvoLabs\Canary\Response\ResponseFactory;

return static function (ContainerConfigurator $container): void {
    // Empty-string fallback for optional env vars (Elasticsearch hosts, transport DSNs).
    // Used by the default env processor so checks skip gracefully when vars are absent.
    $container->parameters()->set('canary.env_default', '');

    $services = $container->services();

    // ── Core canary services (yorvolabs/canary) ───────────────────────────────

    // ShopwareConfigProvider: reads plugin admin UI config; values override env vars.
    $services->set(ShopwareConfigProvider::class)
        ->args([service(SystemConfigService::class)]);

    // Options: built from Shopware admin UI config (primary) + env var fallback.
    $services->set(Options::class)
        ->factory([Options::class, 'fromProvider'])
        ->args([service(ShopwareConfigProvider::class)]);

    $services->set(TokenAuthenticator::class)
        ->factory([AuthServiceFactory::class, 'createTokenAuthenticator'])
        ->args([service(Options::class)]);

    $services->set(IpAllowlistChecker::class)
        ->factory([AuthServiceFactory::class, 'createIpAllowlistChecker'])
        ->args([service(Options::class)]);

    $services->set(FileBasedRateLimiter::class)
        ->args(['%kernel.project_dir%/var/canary/rate-limit']);

    // RateLimiterInterface alias → FileBasedRateLimiter (no Redis dependency).
    // Override this alias in your own services.php to swap implementations.
    $services->alias(RateLimiterInterface::class, FileBasedRateLimiter::class);

    $services->set(ResponseFactory::class);

    $services->set(PrometheusFormatter::class)
        ->args(['canary']);

    // RequestGuardSubscriber guards all Canary requests at kernel.request priority 256.
    $services->set(RequestGuardSubscriber::class)
        ->args([
            service(Options::class),
            service(TokenAuthenticator::class),
            service(IpAllowlistChecker::class),
            service(RateLimiterInterface::class),
            service(ResponseFactory::class),
            service(AuditLoggerInterface::class),
        ])
        ->tag('kernel.event_subscriber');

    // ── Health checks — collected via canary.health_check tag ─────────────────

    $services->set(HealthCheckRunner::class)
        ->args([
            tagged_iterator('canary.health_check'),
            service(Options::class),
        ]);

    $services->set(DatabaseCheck::class)
        ->args([service(Connection::class)])
        ->tag('canary.health_check');

    $services->set(CacheAdapterCheck::class)
        ->args([service('cache.object')])
        ->tag('canary.health_check');

    $services->set(FilesystemCheck::class)
        ->args(['%kernel.project_dir%'])
        ->tag('canary.health_check');

    // Always registered; skips TCP probing when SHOPWARE_ES_HOSTS is empty.
    // The default processor falls back to canary.env_default (empty string)
    // when the env var is absent, avoiding a runtime exception.
    $services->set(ElasticsearchCheck::class)
        ->args(['%env(default:canary.env_default:SHOPWARE_ES_HOSTS)%'])
        ->tag('canary.health_check');

    $services->set(MessageQueueCheck::class)
        ->args([
            service(MessengerQueueStats::class),
            service(Options::class),
        ])
        ->tag('canary.health_check');

    // mail_delivery: MailResultSubscriber records the result of every mail the shop sends,
    // MailDeliveryCheck reports it. The subscriber runs during checkout, so it must not
    // depend on Options (which throws on an invalid setting).
    $services->set(MailStateStore::class)
        ->args([service(Connection::class)]);

    $services->set(MailErrorSummary::class)
        ->args([service(SensitiveValueMasker::class)]);

    $services->set(MailResultSubscriber::class)
        ->args([
            service(MailStateStore::class),
            service(MailErrorSummary::class),
            service('logger'),
        ])
        ->tag('kernel.event_subscriber');

    $services->set(MailSettings::class)
        ->args([
            service(SystemConfigService::class),
            service('parameter_bag'),
        ]);

    // Test mail endpoint. The transport is a closure: building it throws when the
    // mailer settings are invalid, which must be a result and not an error 500.
    $services->set(MailTestQuota::class)
        ->args([service(Connection::class)]);

    $services->set(TestMailSender::class)
        ->args([
            service_closure('mailer.transports'),
            service(MailResultSubscriber::class),
        ]);

    $services->set(TestMailController::class)
        ->args([
            service(ResponseFactory::class),
            service(Options::class),
            service(MailSettings::class),
            service(MailTestQuota::class),
            service(TestMailSender::class),
            service(MailErrorSummary::class),
        ])
        ->tag('controller.service_arguments');

    $services->set(MailDeliveryCheck::class)
        ->args([
            service(MailStateStore::class),
            service(Options::class),
        ])
        ->tag('canary.health_check');

    $services->set(ScheduledTasksCheck::class)
        ->args([
            service(Connection::class),
            service(Options::class),
        ])
        ->tag('canary.health_check');

    // Deploy hook runner — collects hooks tagged canary.deploy_hook.
    $services->set(DeployHookRunner::class)
        ->args([tagged_iterator('canary.deploy_hook')]);

    // ── Controllers ───────────────────────────────────────────────────────────

    $services->set(LivenessController::class)
        ->args([service(ResponseFactory::class)])
        ->tag('controller.service_arguments');

    $services->set(ReadinessController::class)
        ->args([
            service(HealthCheckRunner::class),
            service(ResponseFactory::class),
        ])
        ->tag('controller.service_arguments');

    $services->set(MetricsController::class)
        ->args([
            service(HealthCheckRunner::class),
            service(ResponseFactory::class),
            service(PrometheusFormatter::class),
            service(Connection::class),
            service(MessengerQueueStats::class),
            service('customer.repository'),
            service('product.repository'),
        ])
        ->tag('controller.service_arguments');

    $services->set(OpcacheController::class)
        ->args([service(ResponseFactory::class)])
        ->tag('controller.service_arguments');

    // cache.http is optional — if HTTP caching is not configured, the pool
    // is null and ShopwareCacheController skips it in the full-clear response.
    $services->set(ShopwareCacheController::class)
        ->args([
            service(ResponseFactory::class),
            service('cache.object'),
            service('cache.http')->nullOnInvalid(),
        ])
        ->tag('controller.service_arguments');

    // Full flush: Shopware's CacheClearer (the admin's "Clear caches"), then OPcache. ADMIN only.
    $services->set(AdapterFlushController::class)
        ->args([
            service(ResponseFactory::class),
            service(CacheClearer::class),
        ])
        ->tag('controller.service_arguments');

    // ── Deploy controllers ────────────────────────────────────────────────────

    $services->set(SalesChannelMaintenance::class)
        ->args([
            service('sales_channel.repository'),
            service(SystemConfigService::class),
        ]);

    $services->set(PreDeployController::class)
        ->args([
            service(ResponseFactory::class),
            service(SalesChannelMaintenance::class),
            service(MessengerQueueStats::class),
            service(Options::class),
            service(DeployHookRunner::class),
        ])
        ->tag('controller.service_arguments');

    $services->set(PostDeployController::class)
        ->args([
            service(ResponseFactory::class),
            service(HealthCheckRunner::class),
            service('cache.object'),
            service('cache.http')->nullOnInvalid(),
            service(DeployHookRunner::class),
        ])
        ->tag('controller.service_arguments');

    $services->set(MaintenanceController::class)
        ->args([
            service(ResponseFactory::class),
            service(SalesChannelMaintenance::class),
        ])
        ->tag('controller.service_arguments');

    // Bypasses Shopware's route-scope validation for all Canary controllers.
    // Auth is handled by RequestGuardSubscriber; the scope check would always
    // fail because Canary routes have no sales channel or API context.
    $services->set(RouteScopeWhitelist::class)
        ->tag('shopware.route_scope_whitelist');

    // ── Diagnostics ───────────────────────────────────────────────────────────

    // MessengerQueueStats: message counts of every Messenger transport (like messenger:stats).
    $services->set(MessengerQueueStats::class)
        ->args([
            service('messenger.receiver_locator'),
            service('messenger.failure_transports.default')->nullOnInvalid(),
        ]);

    // SensitiveValueMasker: replaces sensitive keys with [REDACTED].
    $services->set(SensitiveValueMasker::class);

    // DiagnosticsRunner: collects checks tagged canary.diagnostic.
    $services->set(DiagnosticsRunner::class)
        ->args([tagged_iterator('canary.diagnostic')]);

    // Built-in diagnostic checks
    $services->set(TokenStrengthCheck::class)
        ->args([service(Options::class)])
        ->tag('canary.diagnostic');

    $services->set(NonCriticalChecksCheck::class)
        ->args([
            service(Options::class),
            service(HealthCheckRunner::class),
        ])
        ->tag('canary.diagnostic');

    $services->set(AppEnvCheck::class)
        ->args(['%kernel.environment%'])
        ->tag('canary.diagnostic');

    $services->set(QueueTransportCheck::class)
        ->args(['%env(default:canary.env_default:MESSENGER_TRANSPORT_DSN)%'])
        ->tag('canary.diagnostic');

    $services->set(MailerTransportCheck::class)
        ->args([
            '%env(default:canary.env_default:MAILER_DSN)%',
            service(MailSettings::class),
        ])
        ->tag('canary.diagnostic');

    // Diagnostic controllers
    $services->set(EnvController::class)
        ->args([
            service(ResponseFactory::class),
            service(SensitiveValueMasker::class),
            '%kernel.shopware_version%',
            '%kernel.environment%',
        ])
        ->tag('controller.service_arguments');

    $services->set(ConfigController::class)
        ->args([
            service(ResponseFactory::class),
            service(SensitiveValueMasker::class),
            service(DiagnosticsRunner::class),
            service(Connection::class),
        ])
        ->tag('controller.service_arguments');

    $services->set(LogController::class)
        ->args([
            service(ResponseFactory::class),
            '%kernel.project_dir%/var/log',
            service(SensitiveValueMasker::class),
        ])
        ->tag('controller.service_arguments');

    $services->set(QueueController::class)
        ->args([
            service(ResponseFactory::class),
            service(Connection::class),
            service(MessengerQueueStats::class),
        ])
        ->tag('controller.service_arguments');

    $services->set(PluginsController::class)
        ->args([
            service(ResponseFactory::class),
            service('plugin.repository'),
        ])
        ->tag('controller.service_arguments');

    // ── Admin UI proxy ────────────────────────────────────────────────────────

    $services->set(CanaryControllerLocator::class)
        ->args([
            service(EnvController::class),
            service(ConfigController::class),
            service(LogController::class),
            service(QueueController::class),
            service(PluginsController::class),
            service(ReadinessController::class),
            service(MetricsController::class),
            service(OpcacheController::class),
            service(ShopwareCacheController::class),
        ]);

    $services->set(CanaryAdminController::class)
        ->args([
            service(CanaryControllerLocator::class),
            service(Options::class),
            service(DeployHookRunner::class),
            '%kernel.project_dir%/var/canary/rate-limit',
            service(ResponseFactory::class),
            '%kernel.project_dir%/var/log',
            '%env(APP_URL)%',
            service(SensitiveValueMasker::class),
        ])
        ->tag('controller.service_arguments');

    // ── CLI commands ──────────────────────────────────────────────────────────

    $services->set(GenerateTokenCommand::class)
        ->tag('console.command');

    $services->set(HealthReadyCommand::class)
        ->args([service(HealthCheckRunner::class)])
        ->tag('console.command');
};
