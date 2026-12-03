<?php

declare(strict_types=1);

namespace YorvoLabs\Canary\Tests\Unit\Auth;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use YorvoLabs\Canary\Auth\ScopedToken;
use YorvoLabs\Canary\Auth\TokenScope;

final class ScopedTokenTest extends TestCase
{
    #[Test]
    public function fingerprint_is_a_hash_prefix_not_part_of_the_token(): void
    {
        $token       = str_repeat('a1', 32);
        $fingerprint = ScopedToken::fromEnv(TokenScope::DEPLOY, $token)->fingerprint();

        self::assertSame(substr(hash('sha256', $token), 0, 12), $fingerprint);
        self::assertStringNotContainsString($fingerprint, $token);
        self::assertNotSame($fingerprint, ScopedToken::fromEnv(TokenScope::DEPLOY, str_repeat('b2', 32))->fingerprint());
    }

    #[Test]
    public function list_from_env_splits_on_commas_and_keeps_the_order(): void
    {
        $tokens = ScopedToken::listFromEnv(TokenScope::CACHE, str_repeat('x', 64) . ",\n" . str_repeat('y', 64));

        self::assertCount(2, $tokens);
        self::assertTrue($tokens[0]->matches(str_repeat('x', 64)));
        self::assertTrue($tokens[1]->matches(str_repeat('y', 64)));
        self::assertSame(TokenScope::CACHE, $tokens[1]->scope);
        self::assertSame([], ScopedToken::listFromEnv(TokenScope::CACHE, ''));
    }
}
