<?php

declare(strict_types=1);

namespace YorvoLabs\Canary\Tests\Unit\Configuration;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use YorvoLabs\Canary\Auth\TokenScope;
use YorvoLabs\Canary\Configuration\DeployThreshold;
use YorvoLabs\Canary\Configuration\Feature;
use YorvoLabs\Canary\Configuration\Options;
use YorvoLabs\Canary\Configuration\RateLimitGroup;
use YorvoLabs\Canary\Exception\RuntimeException;

final class OptionsTest extends TestCase
{
    private const VALID_TOKEN = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    // ------------------------------------------------------------------
    // Token parsing
    // ------------------------------------------------------------------

    #[Test]
    public function it_parses_a_valid_token(): void
    {
        $config = Options::fromArray([
            'CANARY_TOKEN_MONITORING' => self::VALID_TOKEN,
        ]);

        self::assertNotNull($config->getToken(TokenScope::MONITORING));
    }

    #[Test]
    public function it_throws_when_a_token_is_present_but_too_short(): void
    {
        try {
            Options::fromArray([
                'CANARY_TOKEN_MONITORING' => 'too-short',
            ]);
            self::fail('Expected a RuntimeException for a short token');
        } catch (RuntimeException $e) {
            self::assertSame(
                'Token for scope "monitoring" is too short (minimum 64 characters). '
                . "Generate one with a cryptographically secure generator, e.g. php -r 'echo bin2hex(random_bytes(32));' "
                . '(see docs/authentication.md#token-requirements).',
                $e->getMessage(),
            );
            // The core must not name commands that only a bridge provides.
            self::assertStringNotContainsString('bin/console', $e->getMessage());
        }
    }

    #[Test]
    public function it_treats_empty_token_value_as_not_configured(): void
    {
        $config = Options::fromArray([
            'CANARY_TOKEN_MONITORING' => '',
        ]);

        self::assertNull($config->getToken(TokenScope::MONITORING));
    }

    #[Test]
    public function it_treats_absent_token_as_not_configured(): void
    {
        $config = Options::fromArray([]);

        self::assertNull($config->getToken(TokenScope::MONITORING));
    }

    #[Test]
    public function it_builds_a_sparse_token_map_with_only_configured_scopes(): void
    {
        $config = Options::fromArray([
            'CANARY_TOKEN_MONITORING' => self::VALID_TOKEN,
        ]);

        $map = $config->getTokenMap();

        self::assertArrayHasKey(TokenScope::MONITORING->value, $map);
        self::assertArrayNotHasKey(TokenScope::CACHE->value, $map);
    }

    // ------------------------------------------------------------------
    // Environment detection
    // ------------------------------------------------------------------

    #[Test]
    public function it_detects_production_environment(): void
    {
        self::assertTrue(Options::fromArray(['APP_ENV' => 'prod'])->isProduction());
    }

    #[Test]
    public function it_detects_non_production_environment(): void
    {
        self::assertFalse(Options::fromArray(['APP_ENV' => 'dev'])->isProduction());
        self::assertFalse(Options::fromArray(['APP_ENV' => 'test'])->isProduction());
    }

    #[Test]
    public function it_defaults_to_production_when_app_env_is_absent(): void
    {
        self::assertTrue(Options::fromArray([])->isProduction());
    }

    // ------------------------------------------------------------------
    // Rate limits
    // ------------------------------------------------------------------

    #[Test]
    public function it_returns_configured_rate_limits(): void
    {
        $config = Options::fromArray([
            'CANARY_RATE_LIMIT_HEALTH'   => '30',
            'CANARY_RATE_LIMIT_MUTATION' => '5',
        ]);

        self::assertSame(30, $config->getRateLimit(RateLimitGroup::HEALTH));
        self::assertSame(5, $config->getRateLimit(RateLimitGroup::MUTATION));
    }

    /** @return iterable<string, array{mixed}> */
    public static function invalidRateLimits(): iterable
    {
        yield 'zero' => ['0'];
        yield 'negative' => ['-5'];
        yield 'not a number' => ['abc'];
        yield 'decimal' => ['1.5'];
        yield 'int zero' => [0];
    }

    #[Test]
    #[DataProvider('invalidRateLimits')]
    public function it_rejects_a_rate_limit_below_one_or_not_a_number(mixed $value): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('CANARY_RATE_LIMIT_MUTATION must be a whole number of at least 1');
        Options::fromArray(['CANARY_RATE_LIMIT_MUTATION' => $value]);
    }

    #[Test]
    public function an_empty_rate_limit_means_the_default(): void
    {
        $options = Options::fromArray(['CANARY_RATE_LIMIT_HEALTH' => '', 'CANARY_RATE_LIMIT_MUTATION' => 7]);
        self::assertSame(60, $options->getRateLimit(RateLimitGroup::HEALTH));
        self::assertSame(7, $options->getRateLimit(RateLimitGroup::MUTATION));
    }

    #[Test]
    public function it_returns_default_rate_limits_when_not_configured(): void
    {
        $config = Options::fromArray([]);

        self::assertSame(60, $config->getRateLimit(RateLimitGroup::HEALTH));
        self::assertSame(10, $config->getRateLimit(RateLimitGroup::MUTATION));
    }

    // ------------------------------------------------------------------
    // Deploy thresholds
    // ------------------------------------------------------------------

    #[Test]
    public function it_returns_default_deploy_thresholds_when_not_configured(): void
    {
        $config = Options::fromArray([]);

        self::assertSame(100, $config->getDeployThreshold(DeployThreshold::QUEUE));
        self::assertSame(0, $config->getDeployThreshold(DeployThreshold::FAILED));
    }

    #[Test]
    public function it_returns_configured_deploy_thresholds(): void
    {
        $config = Options::fromArray([
            'CANARY_DEPLOY_QUEUE_THRESHOLD'  => '50',
            'CANARY_DEPLOY_FAILED_THRESHOLD' => '5',
        ]);

        self::assertSame(50, $config->getDeployThreshold(DeployThreshold::QUEUE));
        self::assertSame(5, $config->getDeployThreshold(DeployThreshold::FAILED));
    }

    #[Test]
    public function all_deploy_threshold_cases_are_accessible(): void
    {
        $config = Options::fromArray([]);

        foreach (DeployThreshold::cases() as $threshold) {
            self::assertGreaterThanOrEqual(0, $config->getDeployThreshold($threshold));
        }
    }

    // ------------------------------------------------------------------
    // Mail failure threshold
    // ------------------------------------------------------------------

    #[Test]
    public function it_reads_the_mail_failure_threshold(): void
    {
        self::assertSame(2, Options::fromArray([])->getMailFailureThreshold());
        self::assertSame(2, Options::fromArray(['CANARY_MAIL_FAILURE_THRESHOLD' => ''])->getMailFailureThreshold());
        self::assertSame(5, Options::fromArray(['CANARY_MAIL_FAILURE_THRESHOLD' => '5'])->getMailFailureThreshold());
    }

    #[Test]
    public function it_rejects_a_mail_failure_threshold_below_one(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('CANARY_MAIL_FAILURE_THRESHOLD');

        Options::fromArray(['CANARY_MAIL_FAILURE_THRESHOLD' => '0']);
    }

    // ------------------------------------------------------------------
    // Scheduled task limit
    // ------------------------------------------------------------------

    #[Test]
    public function it_reads_the_scheduled_task_limit(): void
    {
        self::assertSame(120, Options::fromArray([])->getScheduledTaskOverdueMinutes());
        self::assertSame(120, Options::fromArray(['CANARY_SCHEDULED_TASK_OVERDUE_MINUTES' => ''])->getScheduledTaskOverdueMinutes());
        self::assertSame(30, Options::fromArray(['CANARY_SCHEDULED_TASK_OVERDUE_MINUTES' => '30'])->getScheduledTaskOverdueMinutes());
    }

    #[Test]
    public function it_rejects_a_scheduled_task_limit_below_one(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('CANARY_SCHEDULED_TASK_OVERDUE_MINUTES');

        Options::fromArray(['CANARY_SCHEDULED_TASK_OVERDUE_MINUTES' => '0']);
    }

    #[Test]
    public function it_reads_the_mail_test_recipient_without_validating_it(): void
    {
        self::assertSame('', Options::fromArray([])->getMailTestRecipient());
        self::assertSame('ops@example.com', Options::fromArray(['CANARY_MAIL_TEST_RECIPIENT' => ' ops@example.com '])->getMailTestRecipient());
        self::assertSame('typo', Options::fromArray(['CANARY_MAIL_TEST_RECIPIENT' => 'typo'])->getMailTestRecipient());
    }

    #[Test]
    public function it_reads_the_non_critical_checks(): void
    {
        self::assertSame([], Options::fromArray([])->getNonCriticalChecks());
        self::assertSame(
            ['elasticsearch', 'message_queue'],
            Options::fromArray(['CANARY_NON_CRITICAL_CHECKS' => ' elasticsearch , message_queue,'])->getNonCriticalChecks(),
        );
    }

    // ------------------------------------------------------------------
    // Feature flags
    // ------------------------------------------------------------------

    #[Test]
    public function it_enables_all_features_when_canary_features_is_empty(): void
    {
        $config = Options::fromArray([]);

        foreach (Feature::cases() as $feature) {
            self::assertTrue($config->isFeatureEnabled($feature));
        }
    }

    #[Test]
    public function it_enables_only_the_configured_features(): void
    {
        $config = Options::fromArray([
            'CANARY_FEATURES' => 'health,cache',
        ]);

        self::assertTrue($config->isFeatureEnabled(Feature::HEALTH));
        self::assertTrue($config->isFeatureEnabled(Feature::CACHE));
        self::assertFalse($config->isFeatureEnabled(Feature::DIAGNOSTICS));
        self::assertFalse($config->isFeatureEnabled(Feature::DEPLOY));
        self::assertFalse($config->isFeatureEnabled(Feature::MAIL));
    }

    #[Test]
    public function it_trims_whitespace_from_feature_flag_values(): void
    {
        $config = Options::fromArray([
            'CANARY_FEATURES' => ' health , cache ',
        ]);

        self::assertTrue($config->isFeatureEnabled(Feature::HEALTH));
        self::assertTrue($config->isFeatureEnabled(Feature::CACHE));
    }

    // ------------------------------------------------------------------
    // CIDR parsing
    // ------------------------------------------------------------------

    #[Test]
    public function it_parses_allowed_cidrs(): void
    {
        $config = Options::fromArray([
            'CANARY_ALLOWED_CIDRS' => '127.0.0.1/32,10.0.0.0/8',
        ]);

        self::assertSame(['127.0.0.1/32', '10.0.0.0/8'], $config->getAllowedCidrs());
    }

    #[Test]
    public function it_returns_empty_cidr_list_when_not_configured(): void
    {
        self::assertSame([], Options::fromArray([])->getAllowedCidrs());
    }

    #[Test]
    public function public_liveness_is_off_by_default(): void
    {
        self::assertFalse(Options::fromArray([])->isLivenessPublic());
        self::assertFalse(Options::fromArray(['CANARY_PUBLIC_LIVENESS' => ''])->isLivenessPublic());
        self::assertFalse(Options::fromArray(['CANARY_PUBLIC_LIVENESS' => 'false'])->isLivenessPublic());
        self::assertFalse(Options::fromArray(['CANARY_PUBLIC_LIVENESS' => '0'])->isLivenessPublic());
    }

    #[Test]
    public function public_liveness_accepts_the_usual_true_values(): void
    {
        foreach (['1', 'true', 'TRUE', 'yes', 'on', true] as $value) {
            self::assertTrue(Options::fromArray(['CANARY_PUBLIC_LIVENESS' => $value])->isLivenessPublic(), var_export($value, true));
        }
    }

    #[Test]
    public function a_token_setting_can_hold_several_comma_separated_tokens(): void
    {
        $new    = str_repeat('n', 64);
        $old    = str_repeat('o', 64);
        $config = Options::fromArray(['CANARY_TOKEN_DEPLOY' => " {$new} , {$old} ,"]);

        $tokens = $config->getTokens(TokenScope::DEPLOY);
        self::assertCount(2, $tokens);
        self::assertTrue($tokens[0]->matches($new));
        self::assertTrue($tokens[1]->matches($old));
        self::assertTrue($config->getToken(TokenScope::DEPLOY)?->matches($new));
        self::assertCount(2, $config->getAllTokens());
        self::assertSame([], $config->getTokens(TokenScope::CACHE));

        // Deprecated map: first token per scope.
        $map = $config->getTokenMap();
        self::assertSame([TokenScope::DEPLOY->value], array_keys($map));
        self::assertTrue($map[TokenScope::DEPLOY->value]->matches($new));
    }

    #[Test]
    public function a_short_token_in_a_list_is_rejected(): void
    {
        $this->expectException(RuntimeException::class);

        Options::fromArray(['CANARY_TOKEN_DEPLOY' => str_repeat('n', 64) . ',short']);
    }

    #[Test]
    public function a_list_of_only_separators_is_not_configured(): void
    {
        $config = Options::fromArray(['CANARY_TOKEN_DEPLOY' => ' , ']);

        self::assertNull($config->getToken(TokenScope::DEPLOY));
        self::assertSame([], $config->getAllTokens());
    }
}
