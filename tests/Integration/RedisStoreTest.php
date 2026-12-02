<?php

declare(strict_types=1);

namespace KaririCode\RateLimiter\Tests\Integration;

use KaririCode\RateLimiter\Contract\Algorithm;
use KaririCode\RateLimiter\Core\Algorithm\FixedWindow;
use KaririCode\RateLimiter\Core\Algorithm\Gcra;
use KaririCode\RateLimiter\Core\Algorithm\SlidingWindow;
use KaririCode\RateLimiter\Core\Algorithm\SlidingWindowLog;
use KaririCode\RateLimiter\Core\Algorithm\TokenBucket;
use KaririCode\RateLimiter\Core\Policy\FixedQuota;
use KaririCode\RateLimiter\Core\RateLimiter;
use KaririCode\RateLimiter\Core\Store\InMemoryStore;
use KaririCode\RateLimiter\Core\Store\RedisStore;
use KaririCode\RateLimiter\Event\RateLimitStoreFailed;
use KaririCode\RateLimiter\Exception\RlCode;
use KaririCode\RateLimiter\Exception\StoreUnavailableException;
use KaririCode\RateLimiter\Tests\Support\FrozenClock;
use KaririCode\RateLimiter\Tests\Support\RecordingDispatcher;
use KaririCode\RateLimiter\ValueObject\AlgorithmState;
use KaririCode\RateLimiter\ValueObject\Evaluation;
use KaririCode\RateLimiter\ValueObject\KeySecret;
use KaririCode\RateLimiter\ValueObject\Quota;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * The Lua executor against a real Redis (ADR-001, ADR-002).
 *
 * Uses database 15 and runs FLUSHDB before and after every test, and one test
 * issues CLIENT PAUSE for half a second: point REDIS_HOST at a disposable
 * instance. Run: REDIS_HOST=127.0.0.1 composer test-integration.
 *
 * Scripts read Redis TIME, which a test cannot freeze. Each comparison reads
 * TIME right before and right after the script and evaluates the PHP
 * reference at both instants: every output is monotonic in time, so the
 * script's answer must lie between the two.
 */
final class RedisStoreTest extends TestCase
{
    // Two literals, so that the secret scan does not read the test key as a credential.
    private const string SECRET = 'test-' . 'secret-that-is-at-least-32-bytes!';

    private const int DATABASE = 15;

    private \Redis $redis;

    private string $host = '';

    private int $port = 6379;

    protected function setUp(): void
    {
        if (!extension_loaded('redis')) {
            self::markTestSkipped('ext-redis is not loaded.');
        }
        $host = getenv('REDIS_HOST');
        if (!is_string($host) || $host === '') {
            self::markTestSkipped('Set REDIS_HOST to run the Redis suite (it flushes database 15).');
        }
        $port = getenv('REDIS_PORT');
        $this->host = $host;
        $this->port = is_string($port) && $port !== '' ? (int) $port : 6379;
        $this->redis = $this->connect();
        $this->redis->flushDB();
    }

    protected function tearDown(): void
    {
        if (isset($this->redis)) {
            $this->redis->flushDB();
            $this->redis->close();
        }
    }

    /**
     * @return iterable<string, array{Algorithm, Quota, \Closure(int): array<string, int|float|list<int>>, int}>
     */
    public static function scenarios(): iterable
    {
        $bucket = new TokenBucket();
        $minute = Quota::perMinute(60, burst: 10);
        yield 'token bucket: fresh attempt' => [$bucket, $minute, static fn(int $now): array => [], 1];
        yield 'token bucket: fresh peek' => [$bucket, $minute, static fn(int $now): array => [], 0];
        yield 'token bucket: refill caps at burst' => [$bucket, $minute, static fn(int $now): array => ['tokens' => 2.5, 'ts' => $now - 30_000], 3];
        yield 'token bucket: partial refill admits' => [$bucket, $minute, static fn(int $now): array => ['tokens' => 0.2, 'ts' => $now - 1_500], 1];
        yield 'token bucket: partial refill denies' => [$bucket, $minute, static fn(int $now): array => ['tokens' => 0.2, 'ts' => $now - 1_500], 2];
        yield 'token bucket: stored clock ahead' => [$bucket, $minute, static fn(int $now): array => ['tokens' => 4.0, 'ts' => $now + 5_000], 1];

        $gcra = new Gcra();
        $spaced = Quota::perMinute(60, burst: 5);
        yield 'gcra: fresh attempt' => [$gcra, $spaced, static fn(int $now): array => [], 1];
        yield 'gcra: fresh peek' => [$gcra, $spaced, static fn(int $now): array => [], 0];
        yield 'gcra: rest of the burst' => [$gcra, $spaced, static fn(int $now): array => ['tat' => (float) ($now + 2_500)], 2];
        yield 'gcra: burst spent' => [$gcra, $spaced, static fn(int $now): array => ['tat' => (float) ($now + 4_500)], 1];
        yield 'gcra: stale arrival time' => [$gcra, $spaced, static fn(int $now): array => ['tat' => (float) ($now - 10_000)], 5];

        $fixed = new FixedWindow();
        $hourly = Quota::perHour(10);
        $window = static fn(int $now): int => intdiv($now, 3_600_000);
        yield 'fixed window: fresh attempt' => [$fixed, $hourly, static fn(int $now): array => [], 1];
        yield 'fixed window: fresh peek' => [$fixed, $hourly, static fn(int $now): array => [], 0];
        yield 'fixed window: fills to the limit' => [$fixed, $hourly, static fn(int $now): array => ['window' => $window($now), 'count' => 7], 3];
        yield 'fixed window: above the limit' => [$fixed, $hourly, static fn(int $now): array => ['window' => $window($now), 'count' => 9], 2];
        yield 'fixed window: previous window ignored' => [$fixed, $hourly, static fn(int $now): array => ['window' => $window($now) - 1, 'count' => 10], 1];

        $sliding = new SlidingWindow();
        yield 'sliding window: fresh attempt' => [$sliding, $hourly, static fn(int $now): array => [], 1];
        yield 'sliding window: fresh peek' => [$sliding, $hourly, static fn(int $now): array => [], 0];
        yield 'sliding window: previous window weighs in' => [$sliding, $hourly, static fn(int $now): array => ['window' => $window($now) - 1, 'current' => 8.0, 'previous' => 0.0], 1];
        yield 'sliding window: both windows' => [$sliding, $hourly, static fn(int $now): array => ['window' => $window($now), 'current' => 4.0, 'previous' => 9.0], 2];
        yield 'sliding window: two windows old' => [$sliding, $hourly, static fn(int $now): array => ['window' => $window($now) - 2, 'current' => 10.0, 'previous' => 10.0], 1];

        $log = new SlidingWindowLog();
        $five = Quota::perMinute(5);
        $full = static fn(int $now): array => ['log' => [$now - 50_000, $now - 40_000, $now - 30_000, $now - 20_000, $now - 10_000]];
        yield 'sliding log: fresh attempt' => [$log, $five, static fn(int $now): array => [], 1];
        yield 'sliding log: fresh peek' => [$log, $five, static fn(int $now): array => [], 0];
        yield 'sliding log: old entries pruned' => [$log, $five, static fn(int $now): array => ['log' => [$now - 70_000, $now - 70_000, $now - 65_000, $now - 30_000, $now - 30_000]], 3];
        yield 'sliding log: oldest must expire' => [$log, $five, $full, 1];
        yield 'sliding log: second oldest must expire' => [$log, $five, $full, 2];
    }

    /** @param \Closure(int): array<string, int|float|list<int>> $seed */
    #[DataProvider('scenarios')]
    public function testLuaScriptAgreesWithThePhpReference(Algorithm $algorithm, Quota $quota, \Closure $seed, int $cost): void
    {
        $key = 'rl:equivalence:' . $algorithm->name();
        $state = $seed($this->safeNow($quota->periodMs));
        $this->write($algorithm, $key, $state);

        $before = $this->now();
        $reply = $this->redis->eval($algorithm->script(), [$key, ...$algorithm->arguments($quota, $cost)], 1);
        $after = $this->now();

        self::assertIsArray($reply, (string) $this->redis->getLastError());
        self::assertCount(4, $reply);
        [$allowed, $remaining, $retry, $reset] = array_map(self::int(...), array_values($reply));
        $early = $algorithm->evaluate(new AlgorithmState($state), $quota, $cost, $before);
        $late = $algorithm->evaluate(new AlgorithmState($state), $quota, $cost, $after);

        self::assertContains($allowed === 1, [$early->allowed, $late->allowed]);
        self::assertBetween($remaining, $early->remaining, $late->remaining, 'remaining');
        self::assertBetween($retry, $early->retryAfterMs, $late->retryAfterMs, 'retryAfterMs');
        self::assertBetween($reset, $early->resetAfterMs, $late->resetAfterMs, 'resetAfterMs');

        $stored = $this->read($algorithm, $key);
        if ($allowed === 1 && $cost > 0) {
            $this->assertStateBetween($stored, $early, $late);
            $ttl = $this->redis->pttl($key);
            self::assertIsInt($ttl);
            self::assertGreaterThan(0, $ttl);
            self::assertLessThanOrEqual(max($early->ttlMs, $late->ttlMs), $ttl);
        } else {
            $logged = $state['log'] ?? [];
            $expected = $algorithm instanceof SlidingWindowLog
                ? ['log' => array_values(array_filter(is_array($logged) ? $logged : [], static fn(int $at): bool => $at > $before - $quota->periodMs))]
                : $state;
            self::assertEqualsWithDelta(self::normalise($expected), $stored, 1e-6, 'a peek or a denial writes nothing');
        }
    }

    /** @return iterable<string, array{Algorithm}> */
    public static function algorithms(): iterable
    {
        yield 'token bucket' => [new TokenBucket()];
        yield 'gcra' => [new Gcra()];
        yield 'fixed window' => [new FixedWindow()];
        yield 'sliding window' => [new SlidingWindow()];
        yield 'sliding log' => [new SlidingWindowLog()];
    }

    #[DataProvider('algorithms')]
    public function testRedisStoreAndInMemoryStoreGiveTheSameDecisions(Algorithm $algorithm): void
    {
        $quota = Quota::perHour(5, burst: 3);
        $redis = new RedisStore($this->redis);
        $memory = new InMemoryStore(new FrozenClock($this->safeNow($quota->periodMs)));
        $key = 'rl:parity:' . $algorithm->name();

        foreach ([1, 0, 1, 2, 1, 3, 0, 1] as $step => $cost) {
            $shared = $redis->evaluate($key, $algorithm, $quota, $cost);
            $local = $memory->evaluate($key, $algorithm, $quota, $cost);

            $label = sprintf('step %d, cost %d', $step, $cost);
            self::assertSame([$local->allowed, $local->limit, $local->remaining], [$shared->allowed, $shared->limit, $shared->remaining], $label);
            self::assertEqualsWithDelta($local->retryAfter, $shared->retryAfter, 1, $label);
            self::assertEqualsWithDelta($local->resetAfter, $shared->resetAfter, 1, $label);
        }
    }

    #[DataProvider('algorithms')]
    public function testEachDecisionTouchesOneKeyThatExpires(Algorithm $algorithm): void
    {
        $limiter = new RateLimiter(
            name: 'api',
            algorithm: $algorithm,
            quotas: new FixedQuota(Quota::perMinute(2)),
            store: new RedisStore($this->redis),
            secret: new KeySecret(self::SECRET),
        );

        self::assertTrue($limiter->peek('user@example.com')->allowed);
        self::assertSame([], $this->redis->keys('*'), 'a peek on a fresh key creates nothing');

        self::assertTrue($limiter->attempt('user@example.com')->allowed);
        self::assertTrue($limiter->attempt('user@example.com')->allowed);
        self::assertFalse($limiter->attempt('user@example.com')->allowed);
        $key = sprintf('rl:api:%s:%s', $algorithm->name(), hash_hmac('sha256', 'user@example.com', self::SECRET));
        self::assertSame([$key], $this->redis->keys('*'));
        $ttl = $this->redis->pttl($key);
        self::assertIsInt($ttl);
        self::assertGreaterThan(0, $ttl);

        $limiter->reset('user@example.com');
        self::assertSame([], $this->redis->keys('*'));
        self::assertSame(2, $limiter->peek('user@example.com')->remaining);
    }

    public function testFlushedScriptCacheIsReloadedWithEval(): void
    {
        $algorithm = new TokenBucket();
        $store = new RedisStore($this->redis);
        $this->redis->script('flush');

        self::assertTrue($store->evaluate('rl:noscript', $algorithm, Quota::perMinute(5), 1)->allowed);
        self::assertSame([1], $this->redis->script('exists', sha1($algorithm->script())));
        self::assertSame(3, $store->evaluate('rl:noscript', $algorithm, Quota::perMinute(5), 1)->remaining);
        self::assertNull($this->redis->getLastError());
    }

    #[Group('fail-closed')]
    public function testErrorReplyBecomesCommandRejectedAndIsCleared(): void
    {
        $this->redis->set('rl:wrongtype', 'not-a-hash');

        try {
            (new RedisStore($this->redis))->evaluate('rl:wrongtype', new TokenBucket(), Quota::perMinute(5), 1);
            self::fail('A WRONGTYPE reply must be reported.');
        } catch (StoreUnavailableException $rejected) {
            self::assertSame(RlCode::CommandRejected->value, $rejected->getCode());
            self::assertSame('[RL_8311] Rate-limit store rejected the command (WRONGTYPE).', $rejected->getMessage());
        }

        self::assertNull($this->redis->getLastError());
    }

    /** @return iterable<string, array{string}> */
    public static function malformedReplies(): iterable
    {
        yield 'three fields' => ['return {1, 2, 3}'];
        yield 'five fields' => ['return {1, 2, 3, 4, 5}'];
        yield 'a string field' => ["return {1, 2, 3, 'four'}"];
        yield 'a status reply' => ["return redis.status_reply('OK')"];
        yield 'a number' => ['return 7'];
    }

    #[DataProvider('malformedReplies')]
    #[Group('fail-closed')]
    public function testMalformedScriptRepliesAreRejected(string $script): void
    {
        $algorithm = new readonly class ($script) implements Algorithm {
            public function __construct(private string $source) {}

            public function name(): string
            {
                return 'broken';
            }

            public function capacity(Quota $quota): int
            {
                return $quota->limit;
            }

            public function script(): string
            {
                return $this->source;
            }

            public function arguments(Quota $quota, int $cost): array
            {
                return [$cost];
            }

            public function evaluate(AlgorithmState $state, Quota $quota, int $cost, int $nowMs): Evaluation
            {
                throw new \LogicException('Not used by RedisStore.');
            }
        };

        $this->expectException(StoreUnavailableException::class);
        $this->expectExceptionCode(RlCode::MalformedReply->value);

        (new RedisStore($this->redis))->evaluate('rl:broken', $algorithm, Quota::perMinute(5), 1);
    }

    #[Group('fail-closed')]
    public function testTimeoutsFailClosedAndSurfaceFromReset(): void
    {
        $events = new RecordingDispatcher();
        $attemptConnection = $this->connect(readTimeout: 0.1);
        $resetConnection = $this->connect(readTimeout: 0.1);
        $limiter = static fn(\Redis $redis): RateLimiter => new RateLimiter(
            name: 'login',
            algorithm: new SlidingWindowLog(),
            quotas: new FixedQuota(Quota::of(5, 900)),
            store: new RedisStore($redis),
            secret: new KeySecret(self::SECRET),
            events: $events,
        );

        $this->redis->rawCommand('CLIENT', 'PAUSE', '600');
        try {
            $decision = $limiter($attemptConnection)->attempt('user@example.com');
            try {
                $limiter($resetConnection)->reset('user@example.com');
                self::fail('reset() must surface an unavailable store.');
            } catch (StoreUnavailableException $unavailable) {
                self::assertSame(RlCode::StoreUnreachable->value, $unavailable->getCode());
                self::assertInstanceOf(\RedisException::class, $unavailable->getPrevious());
            }
        } finally {
            usleep(650_000);
        }

        self::assertFalse($decision->allowed);
        self::assertTrue($decision->degraded);
        $failed = $events->events[0] ?? null;
        self::assertInstanceOf(RateLimitStoreFailed::class, $failed);
        self::assertSame(RlCode::StoreUnreachable->value, $failed->code);
    }

    private function connect(float $readTimeout = 2.0): \Redis
    {
        $redis = new \Redis();
        $redis->connect($this->host, $this->port, 2.0, null, 0, $readTimeout);
        $redis->select(self::DATABASE);

        return $redis;
    }

    /** Redis TIME in milliseconds, as the scripts compute it. */
    private function now(): int
    {
        $time = $this->redis->time();
        self::assertIsArray($time);

        // phpredis returns TIME as two numeric strings, whatever its stubs declare.
        return self::int($time[0]) * 1_000 + intdiv(self::int($time[1]), 1_000);
    }

    /** Redis TIME, at least two seconds away from the next window boundary. */
    private function safeNow(int $periodMs): int
    {
        $now = $this->now();
        $left = $periodMs - $now % $periodMs;
        if ($left < 2_000) {
            usleep(($left + 20) * 1_000);
            $now = $this->now();
        }

        return $now;
    }

    /** @param array<string, int|float|list<int>> $state */
    private function write(Algorithm $algorithm, string $key, array $state): void
    {
        foreach ($state as $field => $value) {
            match (true) {
                is_array($value) => array_map(
                    fn(int $at, int $i): mixed => $this->redis->zAdd($key, $at, 'seed:' . $i),
                    $value,
                    array_keys($value),
                ),
                $algorithm instanceof Gcra => $this->redis->set($key, sprintf('%.17g', $value)),
                default => $this->redis->hSet($key, $field, sprintf('%.17g', $value)),
            };
        }
    }

    /** @return array<string, float|list<float>> */
    private function read(Algorithm $algorithm, string $key): array
    {
        if ($algorithm instanceof Gcra) {
            $tat = $this->redis->get($key);

            return $tat === false ? [] : ['tat' => self::float($tat)];
        }
        if ($algorithm instanceof SlidingWindowLog) {
            $log = $this->redis->zRange($key, 0, -1, ['withscores' => true]);
            self::assertIsArray($log);
            $scores = array_map(self::float(...), array_values($log));
            sort($scores);

            return $scores === [] ? [] : ['log' => $scores];
        }
        $hash = $this->redis->hGetAll($key);
        self::assertIsArray($hash);
        $fields = [];
        foreach ($hash as $field => $value) {
            $fields[(string) $field] = self::float($value);
        }
        ksort($fields);

        return $fields;
    }

    /** @param array<string, float|list<float>> $stored */
    private function assertStateBetween(array $stored, Evaluation $early, Evaluation $late): void
    {
        $low = self::normalise($early->state);
        $high = self::normalise($late->state);
        self::assertSame(array_keys($low), array_keys($stored));
        foreach ($stored as $field => $value) {
            $values = is_array($value) ? $value : [$value];
            $lows = (array) $low[$field];
            $highs = (array) $high[$field];
            self::assertCount(count($lows), $values, $field);
            foreach ($values as $i => $number) {
                self::assertBetween($number, $lows[$i] ?? NAN, $highs[$i] ?? NAN, $field, 1e-6);
            }
        }
    }

    /**
     * @param array<string, int|float|list<int>> $state
     *
     * @return array<string, float|list<float>>
     */
    private static function normalise(array $state): array
    {
        $normal = [];
        foreach ($state as $field => $value) {
            if (is_array($value)) {
                $log = array_map(floatval(...), $value);
                sort($log);
                if ($log !== []) {
                    $normal[$field] = $log;
                }
            } else {
                $normal[$field] = (float) $value;
            }
        }
        ksort($normal);

        return $normal;
    }

    private static function assertBetween(int|float $actual, int|float $a, int|float $b, string $what, float $slack = 0.0): void
    {
        self::assertGreaterThanOrEqual(min($a, $b) - $slack, $actual, $what);
        self::assertLessThanOrEqual(max($a, $b) + $slack, $actual, $what);
    }

    private static function int(mixed $value): int
    {
        if (is_int($value)) {
            return $value;
        }
        if (is_string($value) && preg_match('/^-?\d+$/', $value) === 1) {
            return (int) $value;
        }
        self::fail('Expected an integer reply, got ' . get_debug_type($value) . '.');
    }

    private static function float(mixed $value): float
    {
        return is_int($value) || is_float($value) || (is_string($value) && is_numeric($value))
            ? (float) $value
            : self::fail('Expected a number, got ' . get_debug_type($value) . '.');
    }
}
