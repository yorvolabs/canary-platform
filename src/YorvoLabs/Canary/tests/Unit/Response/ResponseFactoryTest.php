<?php

declare(strict_types=1);

namespace YorvoLabs\Canary\Tests\Unit\Response;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use YorvoLabs\Canary\Response\ResponseFactory;

final class ResponseFactoryTest extends TestCase
{
    #[Test]
    public function result_keeps_the_data_and_sets_ok_from_the_status(): void
    {
        $factory = new ResponseFactory();

        foreach ([[200, true], [409, false], [503, false]] as [$status, $ok]) {
            $response = $factory->result(['result' => 'x'], $status, 'canary-1');
            $body     = json_decode((string) $response->getContent(), true);

            self::assertSame($status, $response->getStatusCode());
            self::assertSame($ok, $body['ok']);
            self::assertSame(['result' => 'x'], $body['data']);
            self::assertSame('canary-1', $response->headers->get('X-Canary-RequestId'));
            self::assertSame('no-store, private', $response->headers->get('Cache-Control'));
        }
    }
}
