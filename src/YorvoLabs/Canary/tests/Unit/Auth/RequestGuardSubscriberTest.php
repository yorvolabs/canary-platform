<?php

declare(strict_types=1);

namespace YorvoLabs\Canary\Tests\Unit\Auth;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\KernelEvents;
use YorvoLabs\Canary\Audit\AuditRecord;
use YorvoLabs\Canary\Auth\IpAllowlistChecker;
use YorvoLabs\Canary\Auth\RequestGuardSubscriber;
use YorvoLabs\Canary\Auth\ScopedToken;
use YorvoLabs\Canary\Auth\TokenAuthenticator;
use YorvoLabs\Canary\Auth\TokenScope;
use YorvoLabs\Canary\Configuration\Options;
use YorvoLabs\Canary\Contract\AuditLoggerInterface;
use YorvoLabs\Canary\Contract\RateLimiterInterface;
use YorvoLabs\Canary\RateLimit\FileBasedRateLimiter;
use YorvoLabs\Canary\RateLimit\InMemoryRateLimiter;
use YorvoLabs\Canary\RateLimit\RateLimitResult;
use YorvoLabs\Canary\Response\ResponseFactory;

final class RequestGuardSubscriberTest extends TestCase
{
    private const MONITORING_TOKEN = 'monitoring-token-aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    private const CACHE_TOKEN      = 'cache-token-bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';

    /** @var list<AuditRecord> */
    private array $auditRecords = [];

    protected function setUp(): void
    {
        $this->auditRecords = [];
    }

    /**
     * @param list<string> $cidrs
     * @param list<string> $enabledFeatures
     */
    private function makeSubscriber(
        bool $production = true,
        array $cidrs = [],
        int $rateLimit = 60,
        array $enabledFeatures = [],
        bool $publicLiveness = false,
    ): RequestGuardSubscriber {
        $tokenMap = [
            TokenScope::MONITORING->value => ScopedToken::fromEnv(TokenScope::MONITORING, self::MONITORING_TOKEN),
            TokenScope::CACHE->value      => ScopedToken::fromEnv(TokenScope::CACHE, self::CACHE_TOKEN),
        ];

        $rawConfig = [
            'APP_ENV'                    => $production ? 'prod' : 'dev',
            'CANARY_RATE_LIMIT_HEALTH'   => $rateLimit,
            'CANARY_RATE_LIMIT_MUTATION' => $rateLimit,
        ];
        if ($enabledFeatures !== []) {
            $rawConfig['CANARY_FEATURES'] = implode(',', $enabledFeatures);
        }
        if ($publicLiveness) {
            $rawConfig['CANARY_PUBLIC_LIVENESS'] = 'true';
        }
        $config = Options::fromArray($rawConfig);
        $ipChecker   = new IpAllowlistChecker($cidrs);
        $rateLimiter = new InMemoryRateLimiter();

        $auditRecords = &$this->auditRecords;
        $auditLogger  = new class ($auditRecords) implements AuditLoggerInterface {
            /** @var list<AuditRecord> */
            private array $records; // @phpstan-ignore property.onlyWritten
            /** @param list<AuditRecord> $records */
            public function __construct(array &$records)
            {
                $this->records = &$records;
            }
            public function log(AuditRecord $record): void
            {
                $this->records[] = $record;
            }
        };

        return new RequestGuardSubscriber(
            $config,
            new TokenAuthenticator($tokenMap),
            $ipChecker,
            $rateLimiter,
            new ResponseFactory(),
            $auditLogger,
        );
    }

    private function subscriberWith(RateLimiterInterface $limiter, int $rateLimit = 60, bool $publicLiveness = false): RequestGuardSubscriber
    {
        $config = ['APP_ENV' => 'dev', 'CANARY_RATE_LIMIT_HEALTH' => $rateLimit, 'CANARY_RATE_LIMIT_MUTATION' => $rateLimit];
        if ($publicLiveness) {
            $config['CANARY_PUBLIC_LIVENESS'] = 'true';
        }

        return new RequestGuardSubscriber(
            Options::fromArray($config),
            new TokenAuthenticator([
                TokenScope::MONITORING->value => ScopedToken::fromEnv(TokenScope::MONITORING, self::MONITORING_TOKEN),
                TokenScope::CACHE->value      => ScopedToken::fromEnv(TokenScope::CACHE, self::CACHE_TOKEN),
            ]),
            new IpAllowlistChecker([]),
            $limiter,
            new ResponseFactory(),
            new class implements AuditLoggerInterface {
                public function log(AuditRecord $record): void {}
            },
        );
    }

    private function makeEvent(
        string $path,
        string $method = 'GET',
        string $ip = '127.0.0.1',
        bool $https = true,
        ?string $token = null,
    ): RequestEvent {
        $uri     = ($https ? 'https' : 'http') . '://example.com' . $path;
        $request = Request::create($uri, $method, [], [], [], ['REMOTE_ADDR' => $ip]);
        if ($token !== null) {
            $request->headers->set('Authorization', "Bearer {$token}");
        }
        $kernel = $this->createStub(HttpKernelInterface::class);
        return new RequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST);
    }

    #[Test]
    public function it_ignores_non_canary_paths(): void
    {
        $event = $this->makeEvent('/storefront/home');
        $this->makeSubscriber()->onKernelRequest($event);
        self::assertFalse($event->hasResponse());
        self::assertEmpty($this->auditRecords);
    }

    #[Test]
    public function it_rejects_non_https_in_production(): void
    {
        $event = $this->makeEvent('/canary/health/live', https: false, token: self::MONITORING_TOKEN);
        $this->makeSubscriber(production: true)->onKernelRequest($event);
        self::assertTrue($event->hasResponse());
        self::assertSame(403, $event->getResponse()->getStatusCode());
        self::assertCount(1, $this->auditRecords);
    }

    #[Test]
    public function it_allows_non_https_in_development(): void
    {
        $event = $this->makeEvent('/canary/health/live', https: false, token: self::MONITORING_TOKEN);
        $this->makeSubscriber(production: false)->onKernelRequest($event);
        // Valid token in dev over HTTP — subscriber must not set a response at all
        self::assertFalse($event->hasResponse(), 'Non-HTTPS must not be rejected in dev environment');
    }

    #[Test]
    public function it_rejects_ips_not_in_the_allowlist(): void
    {
        $event = $this->makeEvent('/canary/health/live', ip: '192.168.1.1', https: false, token: self::MONITORING_TOKEN);
        $this->makeSubscriber(production: false, cidrs: ['10.0.0.0/8'])->onKernelRequest($event);
        self::assertTrue($event->hasResponse());
        self::assertSame(403, $event->getResponse()->getStatusCode());
    }

    #[Test]
    public function it_returns_401_when_no_token_is_provided(): void
    {
        $event = $this->makeEvent('/canary/health/live', https: false);
        $this->makeSubscriber(production: false)->onKernelRequest($event);
        self::assertTrue($event->hasResponse());
        self::assertSame(401, $event->getResponse()->getStatusCode());
    }

    #[Test]
    public function it_returns_401_when_token_is_invalid(): void
    {
        $event = $this->makeEvent('/canary/health/live', https: false, token: str_repeat('z', 64));
        $this->makeSubscriber(production: false)->onKernelRequest($event);
        self::assertTrue($event->hasResponse());
        self::assertSame(401, $event->getResponse()->getStatusCode());
    }

    #[Test]
    public function it_passes_a_valid_request_through(): void
    {
        $event = $this->makeEvent('/canary/health/live', https: false, token: self::MONITORING_TOKEN);
        $this->makeSubscriber(production: false)->onKernelRequest($event);
        self::assertFalse($event->hasResponse());
        self::assertSame(TokenScope::MONITORING, $event->getRequest()->attributes->get('_canary_scope'));
    }

    #[Test]
    public function it_returns_429_when_rate_limit_is_exceeded(): void
    {
        $sub = $this->makeSubscriber(production: false, rateLimit: 2);
        for ($i = 0; $i < 2; $i++) {
            $sub->onKernelRequest($this->makeEvent('/canary/health/live', https: false, token: self::MONITORING_TOKEN));
        }
        $event = $this->makeEvent('/canary/health/live', https: false, token: self::MONITORING_TOKEN);
        $sub->onKernelRequest($event);
        self::assertTrue($event->hasResponse());
        self::assertSame(429, $event->getResponse()->getStatusCode());
        self::assertNotEmpty($event->getResponse()->headers->get('Retry-After'));
    }

    #[Test]
    public function it_adds_mandatory_security_headers_to_rejection_responses(): void
    {
        $event = $this->makeEvent('/canary/health/live', https: false);
        $this->makeSubscriber(production: false)->onKernelRequest($event);
        $response = $event->getResponse();
        self::assertNotNull($response);
        $headers = $response->headers;
        self::assertSame('no-store, private', $headers->get('Cache-Control'));
        self::assertSame('nosniff', $headers->get('X-Content-Type-Options'));
        self::assertNotEmpty($headers->get('X-Canary-RequestId'));
    }

    #[Test]
    public function it_writes_an_audit_record_for_every_canary_request(): void
    {
        $sub = $this->makeSubscriber(production: false);

        // Rejected: recorded immediately by the guard.
        $sub->onKernelRequest($this->makeEvent('/canary/health/live', https: false));
        self::assertCount(1, $this->auditRecords);

        // Passed: recorded once the response is known.
        $passed = $this->makeEvent('/canary/health/live', https: false, token: self::MONITORING_TOKEN);
        $sub->onKernelRequest($passed);
        self::assertCount(1, $this->auditRecords, 'A passed request is not recorded before the response'); // @phpstan-ignore staticMethod.alreadyNarrowedType

        $sub->onKernelResponse($this->makeResponseEvent($passed, new Response('', 204)));
        self::assertCount(2, $this->auditRecords);
        self::assertSame(204, $this->auditRecords[1]->statusCode);
        self::assertSame(TokenScope::MONITORING, $this->auditRecords[1]->scope);
        self::assertNull($this->auditRecords[1]->failureReason);
        self::assertSame(
            ScopedToken::fromEnv(TokenScope::MONITORING, self::MONITORING_TOKEN)->fingerprint(),
            $this->auditRecords[1]->tokenFingerprint,
        );
        self::assertNull($this->auditRecords[0]->tokenFingerprint);
    }

    #[Test]
    public function it_does_not_audit_a_rejected_request_twice(): void
    {
        $sub   = $this->makeSubscriber(production: false);
        $event = $this->makeEvent('/canary/health/live', https: false);
        $sub->onKernelRequest($event);
        $response = $event->getResponse();
        self::assertNotNull($response);

        $sub->onKernelResponse($this->makeResponseEvent($event, $response));

        self::assertCount(1, $this->auditRecords);
        self::assertSame(401, $this->auditRecords[0]->statusCode);
    }

    #[Test]
    public function it_audits_a_passed_request_only_once(): void
    {
        $sub   = $this->makeSubscriber(production: false);
        $event = $this->makeEvent('/canary/health/live', https: false, token: self::MONITORING_TOKEN);
        $sub->onKernelRequest($event);

        $sub->onKernelResponse($this->makeResponseEvent($event, new Response('', 200)));
        $sub->onKernelResponse($this->makeResponseEvent($event, new Response('', 200)));

        self::assertCount(1, $this->auditRecords);
    }

    private function makeResponseEvent(RequestEvent $requestEvent, Response $response): ResponseEvent
    {
        return new ResponseEvent(
            $requestEvent->getKernel(),
            $requestEvent->getRequest(),
            HttpKernelInterface::MAIN_REQUEST,
            $response,
        );
    }

    #[Test]
    public function it_subscribes_to_kernel_request_at_priority_256(): void
    {
        $events = RequestGuardSubscriber::getSubscribedEvents();
        self::assertArrayHasKey(KernelEvents::REQUEST, $events);
        self::assertSame('onKernelRequest', $events[KernelEvents::REQUEST][0]);
        self::assertSame(256, $events[KernelEvents::REQUEST][1]);
    }

    #[Test]
    public function it_subscribes_to_kernel_response_at_the_lowest_priority(): void
    {
        $events = RequestGuardSubscriber::getSubscribedEvents();
        self::assertArrayHasKey(KernelEvents::RESPONSE, $events);
        self::assertSame('onKernelResponse', $events[KernelEvents::RESPONSE][0]);
        self::assertSame(-1024, $events[KernelEvents::RESPONSE][1]);
    }

    #[Test]
    public function it_returns_404_for_a_disabled_feature_group(): void
    {
        // Only health is enabled — cache group should 404
        $sub = $this->makeSubscriber(production: false, enabledFeatures: ['health']);
        $event = $this->makeEvent('/canary/cache/opcache', https: false, token: self::CACHE_TOKEN);
        $sub->onKernelRequest($event);

        self::assertTrue($event->hasResponse());
        self::assertSame(404, $event->getResponse()->getStatusCode());
        // Disabled feature 404s must not produce an audit record
        self::assertEmpty($this->auditRecords);
    }

    #[Test]
    public function it_passes_through_when_feature_group_is_enabled(): void
    {
        $sub = $this->makeSubscriber(production: false, enabledFeatures: ['health']);
        $event = $this->makeEvent('/canary/health/live', https: false, token: self::MONITORING_TOKEN);
        $sub->onKernelRequest($event);

        self::assertFalse($event->hasResponse());
    }

    #[Test]
    public function it_enables_all_features_when_none_are_explicitly_configured(): void
    {
        $sub = $this->makeSubscriber(production: false, enabledFeatures: []);
        $event = $this->makeEvent('/canary/cache/opcache', https: false, token: self::CACHE_TOKEN);
        $sub->onKernelRequest($event);

        // Empty feature list means all features enabled — valid token must pass through
        self::assertFalse($event->hasResponse(), 'All features should be enabled when CANARY_FEATURES is empty');
    }

    #[Test]
    public function public_liveness_answers_without_token_https_or_allowlist(): void
    {
        $sub   = $this->makeSubscriber(production: true, cidrs: ['10.0.0.0/8'], publicLiveness: true);
        $event = $this->makeEvent('/canary/health/live', ip: '192.168.1.1', https: false);
        $sub->onKernelRequest($event);

        self::assertFalse($event->hasResponse());
        self::assertNotSame('', $event->getRequest()->attributes->getString('_canary_request_id'));
        self::assertNull($event->getRequest()->attributes->get('_canary_scope'));
        self::assertSame([], $this->auditRecords, 'Passed public liveness requests are not audited');
    }

    #[Test]
    public function public_liveness_does_not_open_other_endpoints(): void
    {
        $sub = $this->makeSubscriber(production: true, cidrs: ['10.0.0.0/8'], publicLiveness: true);

        $ready = $this->makeEvent('/canary/health/ready', ip: '10.0.0.1');
        $sub->onKernelRequest($ready);
        self::assertSame(401, $ready->getResponse()?->getStatusCode());

        $post = $this->makeEvent('/canary/health/live', method: 'POST', ip: '10.0.0.1');
        $sub->onKernelRequest($post);
        self::assertSame(401, $post->getResponse()?->getStatusCode());

        $suffix = $this->makeEvent('/canary/health/live/x', ip: '10.0.0.1');
        $sub->onKernelRequest($suffix);
        self::assertSame(401, $suffix->getResponse()?->getStatusCode());
    }

    #[Test]
    public function public_liveness_is_not_rate_limited_and_keeps_no_state(): void
    {
        $limiter = new RecordingRateLimiter();
        $sub = $this->subscriberWith($limiter, rateLimit: 1, publicLiveness: true);

        for ($i = 0; $i < 5; $i++) {
            $event = $this->makeEvent('/canary/health/live', ip: '198.51.100.' . $i, https: false);
            $sub->onKernelRequest($event);
            self::assertFalse($event->hasResponse());
        }

        self::assertSame([], $limiter->keys, 'The limiter is never called for public liveness');
    }

    #[Test]
    public function a_caller_with_a_valid_token_gets_its_own_bucket_when_the_shared_one_is_used_up(): void
    {
        // Every per-IP key lands in a used-up shared bucket (group at its cap).
        $limiter = new RecordingRateLimiter(sharedDenyForIpKeys: true);
        $sub = $this->subscriberWith($limiter);

        $event = $this->makeEvent('/canary/cache/opcache', token: self::CACHE_TOKEN);
        $sub->onKernelRequest($event);

        self::assertFalse($event->hasResponse(), 'Passed via the token bucket');
        self::assertCount(3, $limiter->keys);
        self::assertSame('mutation:127.0.0.1', $limiter->keys[0]);
        self::assertSame('authtry:mutation', $limiter->keys[1], 'The check is counted in the budget first');
        self::assertMatchesRegularExpression('/^token:mutation:[0-9a-f]+$/', $limiter->keys[2]);
    }

    #[Test]
    public function with_the_file_limiter_a_full_group_does_not_lock_out_a_caller_with_a_token(): void
    {
        $dir = sys_get_temp_dir() . '/canary-guard-' . uniqid();
        $sub = $this->subscriberWith(new FileBasedRateLimiter($dir, 1), rateLimit: 1);

        try {
            // 198.51.100.1 takes the group's only bucket; .2 and .3 share the overflow bucket.
            foreach (['198.51.100.1' => 401, '198.51.100.2' => 401, '198.51.100.3' => 429] as $ip => $status) {
                $event = $this->makeEvent('/canary/cache/opcache', ip: $ip);
                $sub->onKernelRequest($event);
                self::assertSame($status, $event->getResponse()?->getStatusCode(), $ip);
            }

            // A new caller with a valid token still gets through, once (limit 1).
            $event = $this->makeEvent('/canary/cache/opcache', ip: '203.0.113.9', token: self::CACHE_TOKEN);
            $sub->onKernelRequest($event);
            self::assertFalse($event->hasResponse());

            $again = $this->makeEvent('/canary/cache/opcache', ip: '203.0.113.10', token: self::CACHE_TOKEN);
            $sub->onKernelRequest($again);
            self::assertSame(429, $again->getResponse()?->getStatusCode(), 'The token bucket is limited too');
        } finally {
            array_map('unlink', glob($dir . '/*') ?: []);
            @unlink($dir . '/_state');
            @rmdir($dir);
        }
    }

    #[Test]
    public function token_checks_in_a_full_group_are_limited_by_a_budget(): void
    {
        $dir = sys_get_temp_dir() . '/canary-guard-' . uniqid();
        $limiter = new RecordingRateLimiter(inner: new FileBasedRateLimiter($dir, 1));
        // Limit 1, one CACHE token and no ADMIN token: the budget is 1 check per minute.
        $sub = $this->subscriberWith($limiter, rateLimit: 1);

        try {
            // Fill the group: one own bucket, then the shared bucket is used up.
            foreach (['198.51.100.1', '198.51.100.2', '198.51.100.3'] as $ip) {
                $sub->onKernelRequest($this->makeEvent('/canary/cache/opcache', ip: $ip));
            }

            // Many wrong guesses from new addresses: only the first is checked.
            for ($i = 0; $i < 20; $i++) {
                $event = $this->makeEvent('/canary/cache/opcache', ip: '203.0.113.' . $i, token: 'guess-' . $i . '-' . str_repeat('x', 64));
                $sub->onKernelRequest($event);
                self::assertSame(429, $event->getResponse()?->getStatusCode());
            }

            // With the budget used up, even the right token is not checked.
            $valid = $this->makeEvent('/canary/cache/opcache', ip: '203.0.113.200', token: self::CACHE_TOKEN);
            $sub->onKernelRequest($valid);
            self::assertSame(429, $valid->getResponse()?->getStatusCode());

            self::assertSame(21, count(array_filter($limiter->keys, static fn(string $k): bool => $k === 'authtry:mutation')), 'The budget is consulted for each request with a token in this state');
            self::assertSame([], array_values(array_filter($limiter->keys, static fn(string $k): bool => str_starts_with($k, 'token:'))), 'No token passed, so no token bucket');
        } finally {
            array_map('unlink', glob($dir . '/*') ?: []);
            @unlink($dir . '/_state');
            @rmdir($dir);
        }
    }

    #[Test]
    public function the_token_check_budget_grows_with_the_number_of_tokens(): void
    {
        $limiter = new RecordingRateLimiter(sharedDenyForIpKeys: true);
        $sub = new RequestGuardSubscriber(
            Options::fromArray(['APP_ENV' => 'dev', 'CANARY_RATE_LIMIT_MUTATION' => 7]),
            new TokenAuthenticator([
                TokenScope::CACHE->value => ScopedToken::fromEnv(TokenScope::CACHE, self::CACHE_TOKEN),
            ]),
            new IpAllowlistChecker([]),
            $limiter,
            new ResponseFactory(),
            new class implements AuditLoggerInterface {
                public function log(AuditRecord $record): void {}
            },
        );
        $sub->onKernelRequest($this->makeEvent('/canary/cache/opcache', token: self::CACHE_TOKEN));

        self::assertSame(['authtry:mutation' => 7], array_intersect_key($limiter->limits, ['authtry:mutation' => true]), 'Rate limit 7 × one token (Options built without tokens counts as 1)');
    }

    #[Test]
    public function callers_without_a_valid_token_stay_in_the_used_up_shared_bucket(): void
    {
        $limiter = new RecordingRateLimiter(sharedDenyForIpKeys: true);
        $sub = $this->subscriberWith($limiter);

        foreach ([null, 'wrong-token-' . str_repeat('x', 64), self::MONITORING_TOKEN] as $token) {
            $event = $this->makeEvent('/canary/cache/opcache', token: $token);
            $sub->onKernelRequest($event);
            self::assertSame(429, $event->getResponse()?->getStatusCode());
        }
        self::assertSame(
            ['mutation:127.0.0.1', 'mutation:127.0.0.1', 'authtry:mutation', 'mutation:127.0.0.1', 'authtry:mutation'],
            $limiter->keys,
            'No budget is used without a token, and no token bucket without a valid token for the scope',
        );
    }

    #[Test]
    public function a_caller_over_its_own_limit_gets_no_token_bucket(): void
    {
        // Denied in its own bucket (not shared): the token does not help.
        $limiter = new RecordingRateLimiter(ownDenyForIpKeys: true);
        $sub = $this->subscriberWith($limiter);

        $event = $this->makeEvent('/canary/cache/opcache', token: self::CACHE_TOKEN);
        $sub->onKernelRequest($event);

        self::assertSame(429, $event->getResponse()?->getStatusCode());
        self::assertSame(['mutation:127.0.0.1'], $limiter->keys);
    }

    #[Test]
    public function public_liveness_is_404_when_health_is_disabled(): void
    {
        $sub   = $this->makeSubscriber(production: true, enabledFeatures: ['cache'], publicLiveness: true);
        $event = $this->makeEvent('/canary/health/live', https: false);
        $sub->onKernelRequest($event);

        self::assertSame(404, $event->getResponse()?->getStatusCode());
    }

    #[Test]
    public function liveness_needs_a_token_by_default(): void
    {
        $event = $this->makeEvent('/canary/health/live');
        $this->makeSubscriber(production: true)->onKernelRequest($event);

        self::assertSame(401, $event->getResponse()?->getStatusCode());
    }

    #[Test]
    public function a_failing_audit_logger_does_not_change_the_response(): void
    {
        $sub = new RequestGuardSubscriber(
            Options::fromArray(['APP_ENV' => 'dev']),
            new TokenAuthenticator([
                TokenScope::CACHE->value => ScopedToken::fromEnv(TokenScope::CACHE, self::CACHE_TOKEN),
            ]),
            new IpAllowlistChecker([]),
            new InMemoryRateLimiter(),
            new ResponseFactory(),
            new class implements AuditLoggerInterface {
                public function log(AuditRecord $record): void
                {
                    throw new \RuntimeException('Permission denied');
                }
            },
        );

        $previous = ini_set('error_log', '/dev/null');
        try {
            // A rejection is still answered with its own status.
            $rejected = $this->makeEvent('/canary/cache/opcache');
            $sub->onKernelRequest($rejected);
            self::assertSame(401, $rejected->getResponse()?->getStatusCode());

            // A passed request keeps the controller's response.
            $passed = $this->makeEvent('/canary/cache/opcache', token: self::CACHE_TOKEN);
            $sub->onKernelRequest($passed);
            self::assertFalse($passed->hasResponse());

            $response = new Response('ok', 200);
            $sub->onKernelResponse(new ResponseEvent(
                $this->createStub(HttpKernelInterface::class),
                $passed->getRequest(),
                HttpKernelInterface::MAIN_REQUEST,
                $response,
            ));
            self::assertSame(200, $response->getStatusCode());
        } finally {
            ini_set('error_log', $previous === false ? '' : $previous);
        }
    }
}

/**
 * Records the keys it is asked about. Per-IP keys ("<group>:<ip>") can be
 * denied as if counted in a used-up shared bucket or in the caller's own one;
 * every other key is allowed.
 */
final class RecordingRateLimiter implements RateLimiterInterface
{
    /** @var list<string> */
    public array $keys = [];

    /** @var array<string, int> last limit asked for, per key */
    public array $limits = [];

    public function __construct(
        private readonly bool $sharedDenyForIpKeys = false,
        private readonly bool $ownDenyForIpKeys = false,
        private readonly RateLimiterInterface|null $inner = null,
    ) {}

    public function check(string $key, int $limit): RateLimitResult
    {
        $this->keys[] = $key;
        $this->limits[$key] = $limit;
        if ($this->inner !== null) {
            return $this->inner->check($key, $limit);
        }
        if (!str_starts_with($key, RequestGuardSubscriber::TOKEN_BUCKET_GROUP . ':')
            && !str_starts_with($key, RequestGuardSubscriber::TOKEN_CHECK_GROUP . ':')) {
            if ($this->sharedDenyForIpKeys) {
                return RateLimitResult::deny(30, shared: true);
            }
            if ($this->ownDenyForIpKeys) {
                return RateLimitResult::deny(30);
            }
        }

        return RateLimitResult::allow($limit - 1);
    }
}
