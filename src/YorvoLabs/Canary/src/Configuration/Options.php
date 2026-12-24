<?php

declare(strict_types=1);

namespace YorvoLabs\Canary\Configuration;

use YorvoLabs\Canary\Auth\ScopedToken;
use YorvoLabs\Canary\Auth\TokenScope;
use YorvoLabs\Canary\Contract\ConfigProviderInterface;
use YorvoLabs\Canary\Exception\RuntimeException;

/**
 * Immutable configuration value object.
 *
 * Built by the platform layer (DI extension in the Shopware bridge) from
 * environment variables and/or plugin config. The core library never reads
 * env vars directly — all configs arrive through this object.
 *
 * Two sources (see fromProvider()):
 *   1. A config provider, e.g. the Shopware plugin settings: a value set
 *      there overrides the environment variable.
 *   2. Environment variables: used for every setting the provider leaves
 *      empty (CI/CD, infrastructure-as-code).
 *
 * fromEnv() is provided as a convenience for standalone use and testing.
 */
final class Options
{
    /**
     * @param array<string, non-empty-list<ScopedToken>> $tokens Only configured scopes; absent = not set.
     * @param list<string>               $allowedCidrs
     * @param list<string>               $enabledFeatures
     * @param list<string>               $nonCriticalChecks
     * @param array<string, int>         $rateLimits        Keyed by rate-limit group name.
     * @param array<string, int>         $deployThresholds  Keyed by threshold name.
     */
    private function __construct(
        private readonly bool $production,
        private readonly string $routePrefix,
        private readonly array $tokens,
        private readonly array $allowedCidrs,
        private readonly array $enabledFeatures,
        private readonly array $rateLimits,
        private readonly array $deployThresholds,
        private readonly bool $publicLiveness,
        private readonly int $mailFailureThreshold,
        private readonly int $scheduledTaskOverdueMinutes,
        private readonly string $mailTestRecipient,
        private readonly array $nonCriticalChecks,
    ) {}

    /**
     * Build from a flat key-value array. The bridge DI extension calls this
     * after merging env vars with plugin config.
     *
     * @param array<string, mixed> $config
     * @throws RuntimeException if a token value is present but too short, or a
     *                          rate limit, the mail failure threshold or the
     *                          scheduled task limit is not a whole number of at
     *                          least 1
     */
    public static function fromArray(array $config): self
    {
        $tokens = [];
        foreach (TokenScope::cases() as $scope) {
            $raw = $config[$scope->envVar()] ?? null;

            if ($raw === null || $raw === '') {
                continue;
            }

            // Several tokens, comma-separated, allow rotation without downtime.
            // Fail loudly — a token that is present but too short is a
            // misconfiguration, not a missing value. Silently ignoring it
            // would leave an endpoint unprotected without any indication.
            $scopeTokens = ScopedToken::listFromEnv($scope, (string) $raw);
            if ($scopeTokens !== []) {
                $tokens[$scope->value] = $scopeTokens;
            }
        }

        return new self(
            production: ($config['APP_ENV'] ?? 'prod') === 'prod',
            routePrefix: RoutePrefix::fromString((string) ($config['CANARY_ROUTE_PREFIX'] ?? ''))->withLeadingSlash(),
            tokens: $tokens,
            allowedCidrs: self::splitCsvConfig($config, 'CANARY_ALLOWED_CIDRS'),
            enabledFeatures: self::splitCsvConfig($config, 'CANARY_FEATURES'),
            rateLimits: [
                RateLimitGroup::HEALTH->value   => self::positiveInt($config, 'CANARY_RATE_LIMIT_HEALTH', 60),
                RateLimitGroup::MUTATION->value => self::positiveInt($config, 'CANARY_RATE_LIMIT_MUTATION', 10),
            ],
            deployThresholds: [
                DeployThreshold::QUEUE->value  => (int) ($config['CANARY_DEPLOY_QUEUE_THRESHOLD'] ?? 100),
                DeployThreshold::FAILED->value => (int) ($config['CANARY_DEPLOY_FAILED_THRESHOLD'] ?? 0),
            ],
            publicLiveness: filter_var($config['CANARY_PUBLIC_LIVENESS'] ?? false, FILTER_VALIDATE_BOOLEAN),
            mailFailureThreshold: self::positiveInt($config, 'CANARY_MAIL_FAILURE_THRESHOLD', 2),
            scheduledTaskOverdueMinutes: self::positiveInt($config, 'CANARY_SCHEDULED_TASK_OVERDUE_MINUTES', 120),
            mailTestRecipient: is_string($config['CANARY_MAIL_TEST_RECIPIENT'] ?? null) ? trim($config['CANARY_MAIL_TEST_RECIPIENT']) : '',
            nonCriticalChecks: self::splitCsvConfig($config, 'CANARY_NON_CRITICAL_CHECKS'),
        );
    }

    /**
     * Convenience factory that reads directly from $_ENV / getenv().
     * Useful for standalone use and tests without a DI container.
     */
    public static function fromEnv(): self
    {
        return self::fromArray(self::readEnvArray());
    }

    /**
     * Builds Options by merging environment variables with a higher-priority config
     * provider (e.g. Shopware admin UI config). Provider values override env vars.
     */
    public static function fromProvider(ConfigProviderInterface $provider): self
    {
        $envConfig      = self::readEnvArray();
        $providerConfig = array_filter(
            $provider->getConfig(),
            fn(string|int|bool $v) => $v !== '',
        );

        return self::fromArray(array_merge($envConfig, $providerConfig));
    }

    /** @return array<string, mixed> */
    private static function readEnvArray(): array
    {
        $keys = [
            'APP_ENV',
            'CANARY_ROUTE_PREFIX',
            'CANARY_ALLOWED_CIDRS',
            'CANARY_RATE_LIMIT_HEALTH',
            'CANARY_RATE_LIMIT_MUTATION',
            'CANARY_FEATURES',
            'CANARY_DEPLOY_QUEUE_THRESHOLD',
            'CANARY_DEPLOY_FAILED_THRESHOLD',
            'CANARY_PUBLIC_LIVENESS',
            'CANARY_MAIL_FAILURE_THRESHOLD',
            'CANARY_SCHEDULED_TASK_OVERDUE_MINUTES',
            'CANARY_MAIL_TEST_RECIPIENT',
            'CANARY_NON_CRITICAL_CHECKS',
            ...array_map(fn(TokenScope $s) => $s->envVar(), TokenScope::cases()),
        ];

        $config = [];
        foreach ($keys as $key) {
            $envValue = getenv($key);
            $value    = $_ENV[$key] ?? ($envValue !== false ? $envValue : null);
            if ($value !== null) {
                $config[$key] = $value;
            }
        }

        return $config;
    }

    public function isProduction(): bool
    {
        return $this->production;
    }

    /**
     * URL prefix for all Canary endpoints (e.g. "/canary" or "/ops").
     * Normalised to have a leading slash and no trailing slash.
     * Defaults to RoutePrefix::DEFAULT when CANARY_ROUTE_PREFIX is not set.
     */
    public function getRoutePrefix(): string
    {
        return $this->routePrefix;
    }

    /** @return list<string> */
    public function getAllowedCidrs(): array
    {
        return $this->allowedCidrs;
    }

    /**
     * The first configured token of the scope, or null when none is.
     * A scope can have several tokens; see getTokens().
     */
    public function getToken(TokenScope $scope): ScopedToken|null
    {
        return $this->tokens[$scope->value][0] ?? null;
    }

    /**
     * Every configured token of the scope (several during a rotation).
     *
     * @return list<ScopedToken>
     */
    public function getTokens(TokenScope $scope): array
    {
        return $this->tokens[$scope->value] ?? [];
    }

    /**
     * Every configured token of every scope, for TokenAuthenticator.
     *
     * @return list<ScopedToken>
     */
    public function getAllTokens(): array
    {
        return array_merge(...array_values($this->tokens));
    }

    /**
     * @deprecated since 1.4, use getAllTokens() or getTokens(): this map holds
     *             only the first token of each scope.
     *
     * @return array<string, ScopedToken>
     */
    public function getTokenMap(): array
    {
        return array_map(static fn(array $tokens): ScopedToken => $tokens[0], $this->tokens);
    }

    public function getRateLimit(RateLimitGroup $group): int
    {
        return $this->rateLimits[$group->value];
    }

    /**
     * CANARY_PUBLIC_LIVENESS: GET {prefix}/health/live answers without token,
     * HTTPS or IP allowlist (rate limiting still applies), so that a kubelet
     * httpGet probe or load balancer health check can call it. Off by default.
     */
    public function isLivenessPublic(): bool
    {
        return $this->publicLiveness;
    }

    public function getDeployThreshold(DeployThreshold $key): int
    {
        return $this->deployThresholds[$key->value];
    }

    /**
     * CANARY_MAIL_FAILURE_THRESHOLD: failed mails in a row from which the
     * bridge's mail delivery health check warns. At least 1.
     */
    public function getMailFailureThreshold(): int
    {
        return $this->mailFailureThreshold;
    }

    /**
     * CANARY_SCHEDULED_TASK_OVERDUE_MINUTES: how late a scheduled task may be
     * before the bridge's scheduled tasks health check warns. At least 1.
     */
    public function getScheduledTaskOverdueMinutes(): int
    {
        return $this->scheduledTaskOverdueMinutes;
    }

    /**
     * CANARY_MAIL_TEST_RECIPIENT: the only address test mails go to; empty
     * means that none are sent. Not validated here: a typo must not take down
     * every endpoint, so the bridge's test mail endpoint reports it.
     */
    public function getMailTestRecipient(): string
    {
        return $this->mailTestRecipient;
    }

    /**
     * CANARY_NON_CRITICAL_CHECKS: names of the health checks whose failure is
     * only a warning, so that it does not fail readiness. Not validated here:
     * NonCriticalChecksCheck reports unknown names.
     *
     * @return list<string>
     */
    public function getNonCriticalChecks(): array
    {
        return $this->nonCriticalChecks;
    }

    /**
     * A setting of at least 1, such as a rate limit. Unset or empty means $default.
     * Fails loudly, like a short token: a typo such as "abc" or a 0 would
     * otherwise, for a rate limit, deny every request without any indication why.
     *
     * @param array<string, mixed> $config
     * @throws RuntimeException
     */
    private static function positiveInt(array $config, string $key, int $default): int
    {
        $raw = $config[$key] ?? null;
        if ($raw === null || $raw === '') {
            return $default;
        }

        $value = filter_var($raw, FILTER_VALIDATE_INT);
        if ($value === false || $value < 1) {
            throw new RuntimeException(sprintf(
                '%s must be a whole number of at least 1, got "%s".',
                $key,
                is_scalar($raw) ? (string) $raw : get_debug_type($raw),
            ));
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $config
     * @return list<string>
     */
    private static function splitCsvConfig(array $config, string $key): array
    {
        $raw = (string) ($config[$key] ?? '');
        if ($raw === '') {
            return [];
        }
        return array_values(array_filter(array_map('trim', explode(',', $raw))));
    }

    public function isFeatureEnabled(Feature $feature): bool
    {
        // Empty list = all features enabled.
        if ($this->enabledFeatures === []) {
            return true;
        }

        return in_array($feature->value, $this->enabledFeatures, strict: true);
    }
}
