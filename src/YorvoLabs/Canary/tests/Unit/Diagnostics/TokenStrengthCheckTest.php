<?php

declare(strict_types=1);

namespace YorvoLabs\Canary\Tests\Unit\Diagnostics;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use YorvoLabs\Canary\Auth\ScopedToken;
use YorvoLabs\Canary\Auth\TokenScope;
use YorvoLabs\Canary\Configuration\Options;
use YorvoLabs\Canary\Diagnostics\TokenStrengthCheck;

final class TokenStrengthCheckTest extends TestCase
{
    /** @return iterable<string, array{string, bool}> */
    public static function tokens(): iterable
    {
        yield 'one character' => [str_repeat('a', 64), true];
        yield 'placeholder' => ['change-me-cache-' . str_repeat('b', 48), true];
        yield 'short pattern' => [str_repeat('abcd1234', 8), true];
        yield 'hex alphabet repeated' => [str_repeat('0123456789abcdef', 4), true];
        yield 'run of eight' => ['5f0c2a9e7b41d3c8' . str_repeat('7', 9) . 'a1b2c3d4e5f60718293a4b5c6d7e8f90123c0de', true];
        yield 'random hex' => ['9f86d081884c7d659a2feaa0c55ad015a3bf4f1b2b0b822cd15d6c15b0f00a08', false];
        yield 'random base64url' => ['Zq3J9vT_xW2mLr8Kp0bNc6Yd1Fh-5sGtUa7eQiOxRk4wVjM2nCz8BpDl0yAgHfEu', false];
    }

    #[Test]
    #[DataProvider('tokens')]
    public function it_flags_tokens_that_are_not_random(string $token, bool $weak): void
    {
        self::assertSame($weak, ScopedToken::fromEnv(TokenScope::CACHE, $token)->looksWeak());
    }

    #[Test]
    public function generated_tokens_are_not_flagged(): void
    {
        for ($i = 0; $i < 2000; $i++) {
            $token = bin2hex(random_bytes(32));
            self::assertFalse(ScopedToken::fromEnv(TokenScope::CACHE, $token)->looksWeak(), $token);
        }
    }

    #[Test]
    public function it_names_the_scopes_with_a_weak_token_but_not_the_tokens(): void
    {
        $weak = 'change-me-cache-' . str_repeat('b', 48);
        $options = Options::fromArray([
            'CANARY_TOKEN_MONITORING' => bin2hex(random_bytes(32)),
            'CANARY_TOKEN_CACHE'      => bin2hex(random_bytes(32)) . ',' . $weak,
        ]);

        $result = (new TokenStrengthCheck($options))->execute();

        self::assertFalse($result->pass);
        self::assertSame(['scopes' => ['cache']], $result->detail);
        self::assertStringNotContainsString($weak, (string) $result->message);
    }

    #[Test]
    public function it_passes_with_random_tokens_or_none(): void
    {
        self::assertTrue((new TokenStrengthCheck(Options::fromArray([])))->execute()->pass);
        self::assertTrue((new TokenStrengthCheck(Options::fromArray([
            'CANARY_TOKEN_DEPLOY' => bin2hex(random_bytes(32)),
        ])))->execute()->pass);
    }
}
