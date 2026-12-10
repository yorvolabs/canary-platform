<?php

declare(strict_types=1);

namespace YorvoLabs\Canary\Tests\Unit\RateLimit;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use YorvoLabs\Canary\Exception\RateLimiterUnavailableException;
use YorvoLabs\Canary\RateLimit\FileBasedRateLimiter;

final class FileBasedRateLimiterTest extends TestCase
{
    private string $storageDir;

    private int $now = 1_700_000_000;

    protected function setUp(): void
    {
        $this->storageDir = sys_get_temp_dir() . '/canary-test-' . uniqid();
    }

    protected function tearDown(): void
    {
        $base = sys_get_temp_dir();
        $dir = $this->storageDir;
        // Remove the test directory tree (it can contain a nested directory).
        while (str_starts_with($dir, $base . '/canary-test-')) {
            if (is_dir($dir)) {
                foreach (scandir($dir) ?: [] as $name) {
                    if (is_file($dir . '/' . $name)) {
                        unlink($dir . '/' . $name);
                    }
                }
                @rmdir($dir);
            }
            $dir = dirname($dir);
        }
    }

    #[Test]
    public function it_allows_requests_within_the_limit(): void
    {
        $result = (new FileBasedRateLimiter($this->storageDir))->check('test-key', 5);
        self::assertTrue($result->allowed);
        self::assertSame(4, $result->remaining);
    }

    #[Test]
    public function it_tracks_multiple_hits(): void
    {
        $limiter = new FileBasedRateLimiter($this->storageDir);
        for ($i = 0; $i < 3; $i++) {
            $limiter->check('test-key', 5);
        }
        $result = $limiter->check('test-key', 5);
        self::assertTrue($result->allowed);
        self::assertSame(1, $result->remaining);
    }

    #[Test]
    public function it_denies_requests_when_limit_is_exceeded(): void
    {
        $limiter = new FileBasedRateLimiter($this->storageDir);
        for ($i = 0; $i < 3; $i++) {
            $limiter->check('test-key', 3);
        }
        $result = $limiter->check('test-key', 3);
        self::assertFalse($result->allowed);
        self::assertGreaterThanOrEqual(1, $result->retryAfterSeconds);
    }

    #[Test]
    public function it_isolates_different_keys(): void
    {
        $limiter = new FileBasedRateLimiter($this->storageDir);
        for ($i = 0; $i < 2; $i++) {
            $limiter->check('key-a', 2);
        }
        self::assertFalse($limiter->check('key-a', 2)->allowed);
        self::assertTrue($limiter->check('key-b', 2)->allowed);
    }

    #[Test]
    public function it_creates_the_storage_directory_if_it_does_not_exist(): void
    {
        $nested = $this->storageDir . '/nested/deep';
        new FileBasedRateLimiter($nested);
        self::assertDirectoryExists($nested);
        rmdir($nested);
        rmdir(dirname($nested));
    }

    // ------------------------------------------------------------------
    // Bounded state
    // ------------------------------------------------------------------

    private function limiter(int $maxBuckets = FileBasedRateLimiter::DEFAULT_MAX_BUCKETS): FileBasedRateLimiter
    {
        return new FileBasedRateLimiter($this->storageDir, $maxBuckets, fn(): int => $this->now);
    }

    private function bucketCount(): int
    {
        return count($this->bucketFilesIn($this->storageDir));
    }

    /** @return list<string> */
    private function bucketFilesIn(string $dir): array
    {
        $names = is_dir($dir) ? scandir($dir) : [];

        return array_values(array_filter($names ?: [], static fn(string $n): bool => str_ends_with($n, '.json')));
    }

    #[Test]
    public function buckets_without_a_hit_for_two_windows_are_deleted(): void
    {
        $limiter = $this->limiter();
        $limiter->check('health:192.0.2.1', 5);
        $limiter->check('health:192.0.2.2', 5);
        self::assertSame(2, $this->bucketCount());

        $this->now += 121;
        $limiter->check('health:192.0.2.3', 5);

        self::assertSame(1, $this->bucketCount(), 'Only the bucket hit now remains');
    }

    #[Test]
    public function a_bucket_hit_within_two_windows_survives_the_sweep(): void
    {
        $limiter = $this->limiter();
        $limiter->check('health:192.0.2.1', 5);
        $this->now += 60;
        $limiter->check('health:192.0.2.2', 5);

        $this->now += 61; // first bucket idle 121 s, second 61 s
        $limiter->check('health:192.0.2.2', 5);

        self::assertSame(1, $this->bucketCount());
        // Hits at +60, +121 and now (+121): +60 is out of the window (it starts at +61).
        self::assertSame(3, $limiter->check('health:192.0.2.2', 5)->remaining, 'Its hits in the window are kept');
    }

    #[Test]
    public function a_client_calling_once_a_minute_keeps_its_own_bucket_at_the_cap(): void
    {
        $limiter = $this->limiter(maxBuckets: 2);
        $limiter->check('health:192.0.2.1', 1); // the monitor

        for ($minute = 1; $minute <= 5; $minute++) {
            $this->now += 60;
            // Others fill the group's cap and use up its overflow bucket.
            $limiter->check('health:198.51.100.' . $minute, 1);
            $limiter->check('health:203.0.113.' . $minute, 1);

            self::assertTrue($limiter->check('health:192.0.2.1', 1)->allowed, "minute $minute");
        }
    }

    #[Test]
    public function the_sweep_runs_at_most_once_per_window(): void
    {
        $limiter = $this->limiter();
        $limiter->check('health:192.0.2.1', 5); // first request sweeps

        $this->now += 121;
        $limiter->check('health:192.0.2.2', 5); // sweeps, deletes .1
        $limiter->check('health:192.0.2.3', 5);

        // .2 and .3 are stale only after another two windows.
        $this->now += 61;
        $limiter->check('health:192.0.2.4', 5);
        self::assertSame(3, $this->bucketCount());
    }

    #[Test]
    public function stale_files_left_by_an_older_version_are_deleted_on_the_first_request(): void
    {
        mkdir($this->storageDir, 0750, true);
        $legacy = $this->storageDir . '/' . hash('sha256', 'health:198.51.100.7') . '.json';
        file_put_contents($legacy, '[1]');
        touch($legacy, $this->now - 3600);

        $this->limiter()->check('health:192.0.2.1', 5);

        self::assertFileDoesNotExist($legacy);
    }

    #[Test]
    public function at_the_cap_new_keys_share_one_overflow_bucket_per_group(): void
    {
        $limiter = $this->limiter(maxBuckets: 2);
        self::assertTrue($limiter->check('mutation:192.0.2.1', 2)->allowed);
        self::assertTrue($limiter->check('mutation:192.0.2.2', 2)->allowed);

        self::assertFalse($limiter->check('mutation:192.0.2.1', 2)->shared, 'Own bucket');

        // Cap reached: .3 and .4 share the overflow bucket (limit 2).
        $overflow = $limiter->check('mutation:192.0.2.3', 2);
        self::assertTrue($overflow->allowed);
        self::assertTrue($overflow->shared, 'Overflow bucket');
        self::assertTrue($limiter->check('mutation:192.0.2.4', 2)->allowed);
        $denied = $limiter->check('mutation:192.0.2.5', 2);
        self::assertFalse($denied->allowed, 'The overflow bucket is limited');
        self::assertTrue($denied->shared);

        // Callers that already had a bucket keep it (.1 used 2 of 2 above).
        self::assertFalse($limiter->check('mutation:192.0.2.1', 2)->shared);

        self::assertSame(3, $this->bucketCount(), 'Two buckets plus the overflow bucket');
    }

    #[Test]
    public function each_group_has_its_own_cap(): void
    {
        $limiter = $this->limiter(maxBuckets: 2);
        for ($i = 1; $i <= 5; $i++) {
            $limiter->check('health:192.0.2.' . $i, 1);
        }

        // Health is at its cap; mutation callers still get their own buckets.
        self::assertTrue($limiter->check('mutation:198.51.100.1', 1)->allowed);
        self::assertTrue($limiter->check('mutation:198.51.100.2', 1)->allowed);
        self::assertTrue($limiter->check('mutation:198.51.100.3', 1)->allowed, 'mutation overflow');
        self::assertFalse($limiter->check('mutation:198.51.100.4', 1)->allowed, 'mutation overflow is full');
        self::assertFalse($limiter->check('health:192.0.2.9', 1)->allowed, 'health overflow is full');
    }

    #[Test]
    public function a_bucket_created_by_another_request_does_not_take_a_second_slot(): void
    {
        $limiter = $this->limiter(maxBuckets: 2);
        $limiter->check('mutation:192.0.2.1', 5);

        // Simulates the race: another worker created .2's bucket between this
        // worker's is_file() and its reservation. The slot is not counted twice.
        $other = $this->limiter(maxBuckets: 2);
        $other->check('mutation:192.0.2.2', 5);
        $limiter->check('mutation:192.0.2.2', 5);

        $state = json_decode((string) file_get_contents($this->storageDir . '/_state'), true);
        self::assertSame(['mutation' => 2], $state['counts']);
        self::assertTrue($limiter->check('mutation:192.0.2.3', 5)->allowed);
        self::assertSame(3, $this->bucketCount(), '.3 is in overflow: two buckets plus overflow');
    }

    #[Test]
    public function expiry_and_the_cap_work_with_glob_metacharacters_in_the_path(): void
    {
        $this->storageDir .= '/var[1]*?';
        $limiter = $this->limiter(maxBuckets: 2);
        for ($i = 1; $i <= 5; $i++) {
            $limiter->check('health:192.0.2.' . $i, 1);
        }
        self::assertCount(3, $this->bucketFilesIn($this->storageDir), 'Two buckets plus overflow');

        $this->now += 121;
        $limiter->check('health:192.0.2.9', 1);
        self::assertCount(1, $this->bucketFilesIn($this->storageDir));
    }

    #[Test]
    public function an_older_state_file_is_recounted_on_the_first_request(): void
    {
        mkdir($this->storageDir, 0750, true);
        file_put_contents($this->storageDir . '/_state', json_encode(['count' => 9999, 'sweptAt' => $this->now]));

        $limiter = $this->limiter(maxBuckets: 1);
        $limiter->check('health:192.0.2.1', 1);

        self::assertSame(1, $this->bucketCount(), 'The stale count did not send the first caller to overflow');
    }

    #[Test]
    public function it_throws_when_a_lock_is_not_free_in_time(): void
    {
        $limiter = $this->limiter();
        $limiter->check('health:192.0.2.1', 5);

        $held = fopen($this->storageDir . '/_state', 'c+');
        self::assertNotFalse($held);
        flock($held, LOCK_EX);

        try {
            $this->expectException(RateLimiterUnavailableException::class);
            $this->now += 61; // due for a sweep, which needs the state lock
            $limiter->check('health:192.0.2.1', 5);
        } finally {
            flock($held, LOCK_UN);
            fclose($held);
        }
    }

    #[Test]
    public function the_cap_is_shared_between_limiter_instances(): void
    {
        $this->limiter(maxBuckets: 1)->check('mutation:192.0.2.1', 1);
        $this->limiter(maxBuckets: 1)->check('mutation:192.0.2.2', 1);

        // .2 went to the overflow bucket, so .3 finds it full.
        self::assertFalse($this->limiter(maxBuckets: 1)->check('mutation:192.0.2.3', 1)->allowed);
    }

    #[Test]
    public function slots_freed_by_the_sweep_are_available_again(): void
    {
        $limiter = $this->limiter(maxBuckets: 1);
        $limiter->check('mutation:192.0.2.1', 1);
        $limiter->check('mutation:192.0.2.2', 1); // overflow, now full

        // The sweep deletes .1 and the old overflow bucket.
        $this->now += 121;
        self::assertTrue($limiter->check('mutation:192.0.2.3', 1)->allowed, '.3 gets the freed slot');
        self::assertTrue($limiter->check('mutation:192.0.2.4', 1)->allowed, '.4 starts a fresh overflow bucket');
        self::assertFalse($limiter->check('mutation:192.0.2.5', 1)->allowed, '.5 shares it with .4');
    }

    #[Test]
    public function unreadable_bucket_content_counts_as_empty(): void
    {
        mkdir($this->storageDir, 0750, true);
        $bucket = $this->storageDir . '/health.' . hash('sha256', 'health:192.0.2.1') . '.json';
        file_put_contents($bucket, 'not json');
        touch($bucket, $this->now);

        self::assertSame(4, $this->limiter()->check('health:192.0.2.1', 5)->remaining);
    }

    #[Test]
    public function it_throws_when_the_storage_cannot_be_used(): void
    {
        // A regular file where the directory should be: nothing can be created in it.
        mkdir($this->storageDir, 0750, true);
        touch($this->storageDir . '/blocker');
        $limiter = new FileBasedRateLimiter($this->storageDir . '/blocker/rate-limit');

        $this->expectException(RateLimiterUnavailableException::class);
        $limiter->check('health:192.0.2.1', 5);
    }

    #[Test]
    public function it_rejects_a_cap_below_one(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new FileBasedRateLimiter($this->storageDir, 0);
    }
}
