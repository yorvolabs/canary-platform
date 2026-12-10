<?php

declare(strict_types=1);

namespace YorvoLabs\Canary\Tests\Unit\Diagnostics;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use YorvoLabs\Canary\Diagnostics\SensitiveValueMasker;

final class SensitiveValueMaskerTest extends TestCase
{
    private SensitiveValueMasker $masker;

    protected function setUp(): void
    {
        $this->masker = new SensitiveValueMasker();
    }

    #[Test]
    public function it_redacts_default_sensitive_key_patterns(): void
    {
        $result = $this->masker->mask([
            'CANARY_TOKEN_MONITORING' => 'abc123',
            'DATABASE_PASSWORD'       => 'secret',
            'MAILER_DSN'              => 'smtp://user:pass@host',
            'JWT_SECRET'              => 'very-secret',
            'PRIVATE_KEY'             => 'rsa-key',
            'AUTH_TOKEN'              => 'bearer-xyz',
        ]);

        foreach ($result as $value) {
            self::assertSame('[REDACTED]', $value);
        }
    }

    #[Test]
    public function it_leaves_non_sensitive_keys_untouched(): void
    {
        $result = $this->masker->mask([
            'APP_ENV'              => 'prod',
            'SHOPWARE_ES_HOSTS'    => 'elasticsearch:9200',
            'PHP_VERSION'          => '8.4',
            'MEMORY_LIMIT'         => '256M',
        ]);

        self::assertSame('prod', $result['APP_ENV']);
        self::assertSame('elasticsearch:9200', $result['SHOPWARE_ES_HOSTS']);
        self::assertSame('8.4', $result['PHP_VERSION']);
        self::assertSame('256M', $result['MEMORY_LIMIT']);
    }

    #[Test]
    public function it_recurses_into_nested_arrays(): void
    {
        $result = $this->masker->mask([
            'shopware' => [
                'version' => '6.6.8.0',
                'db_password' => 'should-be-redacted',
            ],
        ]);

        self::assertSame('6.6.8.0', $result['shopware']['version']);
        self::assertSame('[REDACTED]', $result['shopware']['db_password']);
    }

    #[Test]
    public function it_redacts_non_scalar_values_under_sensitive_keys(): void
    {
        $result = $this->masker->mask([
            'auth_config' => ['username' => 'admin', 'password' => 'secret'],
        ]);

        self::assertSame('[REDACTED]', $result['auth_config']);
    }

    #[Test]
    public function it_applies_custom_additional_patterns(): void
    {
        $masker = new SensitiveValueMasker(['apikey', 'webhook']);

        $result = $masker->mask([
            'STRIPE_APIKEY'   => 'sk_live_abc',
            'WEBHOOK_SECRET'  => 'whsec_xyz',
            'APP_ENV'         => 'prod',
        ]);

        self::assertSame('[REDACTED]', $result['STRIPE_APIKEY']);
        self::assertSame('[REDACTED]', $result['WEBHOOK_SECRET']);
        self::assertSame('prod', $result['APP_ENV']);
    }

    #[Test]
    public function it_is_case_insensitive_for_key_matching(): void
    {
        $result = $this->masker->mask([
            'Token'    => 'a',
            'TOKEN'    => 'b',
            'token'    => 'c',
            'ToKeN'    => 'd',
        ]);

        foreach ($result as $value) {
            self::assertSame('[REDACTED]', $value);
        }
    }

    /** @return iterable<string, array{string, string}> */
    public static function textCases(): iterable
    {
        yield 'email'                 => ['login failed for jane.doe@example.com', 'login failed for [EMAIL]'];
        yield 'ipv4'                  => ['request from 203.0.113.42 denied', 'request from [IP] denied'];
        yield 'ipv6 full'             => ['client 2001:0db8:85a3:0000:0000:8a2e:0370:7334 blocked', 'client [IP] blocked'];
        yield 'ipv6 compressed'       => ['client 2001:db8::8a2e:370:7334 blocked', 'client [IP] blocked'];
        yield 'ipv6 in brackets'      => ['GET [2001:db8::1]:443/health', 'GET [[IP]]:443/health'];
        yield 'ipv6 with zone'        => ['peer fe80::1ff:fe23:4567:890a%eth0 up', 'peer [IP] up'];
        yield 'ipv4-mapped ipv6'      => ['from ::ffff:192.0.2.128 ok', 'from [IP] ok'];
        yield 'ipv6 upper case'       => ['ip=2001:DB8:0:0:8:800:200C:417A', 'ip=[IP]'];
        yield 'ipv6 in json'          => ['{"ip":"2a02:1810:4d02:9800::1"}', '{"ip":"[IP]"}'];
        yield 'two addresses'         => ['2001:db8::1 -> 203.0.113.7', '[IP] -> [IP]'];
        yield 'php static call'       => ['at App\\Kernel::handle() line 12', 'at App\\Kernel::handle() line 12'];
        yield 'php class constant'    => ['Foo::BAR and Foo::class', 'Foo::BAR and Foo::class'];
        yield 'time of day'           => ['started 10:15:30, done 23:59:59', 'started 10:15:30, done 23:59:59'];
        yield 'mac address'           => ['nic 00:1a:2b:3c:4d:5e', 'nic 00:1a:2b:3c:4d:5e'];
        yield 'iso timestamp'         => ['2026-12-10T16:13:51+00:00', '2026-12-10T16:13:51+00:00'];
        yield 'url with port'         => ['http://localhost:8080/canary', 'http://localhost:8080/canary'];
    }

    #[Test]
    #[\PHPUnit\Framework\Attributes\DataProvider('textCases')]
    public function it_masks_pii_in_text_and_leaves_lookalikes(string $input, string $expected): void
    {
        self::assertSame($expected, (new SensitiveValueMasker())->maskText($input));
    }
}
