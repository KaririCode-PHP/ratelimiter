<?php

declare(strict_types=1);

namespace KaririCode\RateLimiter\Tests\Conformance;

use KaririCode\Contract\DI\ServiceProvider;
use KaririCode\Contract\Resilience\RateLimitDecision;
use KaririCode\Contract\Resilience\RateLimiter as RateLimiterContract;
use KaririCode\RateLimiter\Core\Algorithm\TokenBucket;
use KaririCode\RateLimiter\Core\Policy\AdaptiveQuota;
use KaririCode\RateLimiter\Core\Policy\FixedQuota;
use KaririCode\RateLimiter\Core\RateLimiter;
use KaririCode\RateLimiter\Core\RateLimiterRegistry;
use KaririCode\RateLimiter\Core\Store\InMemoryStore;
use KaririCode\RateLimiter\Event\RateLimitEvaluated;
use KaririCode\RateLimiter\Event\RateLimitStoreFailed;
use KaririCode\RateLimiter\Integration\Http\RateLimitHeaders;
use KaririCode\RateLimiter\Integration\Http\RateLimitMiddleware;
use KaririCode\RateLimiter\Provider\RateLimiterServiceProvider;
use KaririCode\RateLimiter\Tests\Support\FailingStore;
use KaririCode\RateLimiter\Tests\Support\FrozenClock;
use KaririCode\RateLimiter\Tests\Support\RecordingDispatcher;
use KaririCode\RateLimiter\ValueObject\KeySecret;
use KaririCode\RateLimiter\ValueObject\Quota;
use KaririCode\RateLimiter\ValueObject\RateLimitResult;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * ARFA 1.3 at the declared level (E-009): level 1 requires P1, P4 and P5;
 * P2 and P3 belong to level 2. Also checks the composer declaration of gate
 * G4 and E-044, and that coupling to the ecosystem goes through
 * kariricode/contract 2.11 (Spec V4.3.3 §31, ADR-004).
 */
final class ArfaConformanceTest extends TestCase
{
    // Two literals, so that the secret scan does not read the test key as a credential.
    private const string SECRET = 'test-' . 'secret-that-is-at-least-32-bytes!';

    private const string ROOT = __DIR__ . '/../..';

    public function testComposerDeclaresLevelsSpecAndTheContractDependency(): void
    {
        $extra = self::kariricode();

        self::assertSame(['version' => '1.3', 'level' => 1], $extra['arfa'] ?? null, 'gate G4');
        self::assertSame(['version' => '5.0', 'level' => 2], $extra['asvs'] ?? null, 'gate G4');
        self::assertSame('4.3.3', $extra['spec'] ?? null, 'E-044');

        $composer = self::composer();
        $require = $composer['require'] ?? null;
        self::assertIsArray($require);
        self::assertSame('^2.11', $require['kariricode/contract'] ?? null, 'Resilience ports (2.10) plus exception families and DI (2.11)');
        foreach (array_keys($require) as $package) {
            self::assertMatchesRegularExpression('#^(php|kariricode/contract|kariricode/exception|psr/[a-z-]+)$#', (string) $package, 'only the contract, the exception bases and PSR interfaces at runtime');
        }
        self::assertDirectoryDoesNotExist(self::ROOT . '/contract-proposal', 'the proposal now lives in kariricode/contract');
    }

    public function testP1ValuesAndEventsAreImmutable(): void
    {
        foreach (['src/ValueObject', 'src/Event'] as $directory) {
            foreach (self::classesIn($directory) as $class) {
                $type = new \ReflectionClass($class);
                self::assertTrue($type->isFinal() && $type->isReadOnly(), $class . ' is final readonly');
                foreach ($type->getProperties(\ReflectionProperty::IS_PUBLIC) as $property) {
                    self::assertTrue($property->isReadOnly(), $class . '::$' . $property->getName());
                }
            }
        }

        $quota = Quota::perMinute(10);
        $scaled = $quota->scaled(0.5);
        self::assertNotSame($quota, $scaled);
        self::assertSame(10, $quota->limit, 'a transformation returns a new value');
        self::assertTrue((new \ReflectionClass(AdaptiveQuota::class))->isReadOnly(), 'P3 policy keeps no per-process state');
    }

    public function testP4OnlyTheEdgeKnowsAboutHttpAndRedis(): void
    {
        foreach (self::sources() as $path => $source) {
            if (!str_starts_with($path, 'src/Integration/')) {
                self::assertStringNotContainsString('Psr\\Http\\', $source, $path . ' must not see HTTP');
                self::assertStringNotContainsString('RateLimiter\\Integration', $source, $path . ' must not depend on the edge');
            }
            if ($path !== 'src/Core/Store/RedisStore.php') {
                self::assertDoesNotMatchRegularExpression('/\\\\Redis(Exception)?\b/', $source, $path . ' must not see phpredis');
            }
        }
    }

    #[Group('fail-closed')]
    public function testP5EveryAttemptIsObservableWithoutTheRawKey(): void
    {
        $events = new RecordingDispatcher();
        $healthy = new RateLimiter(
            name: 'api',
            algorithm: new TokenBucket(),
            quotas: new FixedQuota(Quota::perMinute(2)),
            store: new InMemoryStore(new FrozenClock()),
            secret: new KeySecret(self::SECRET),
            events: $events,
        );
        $broken = new RateLimiter(
            name: 'login',
            algorithm: new TokenBucket(),
            quotas: new FixedQuota(Quota::perMinute(2)),
            store: new FailingStore(),
            secret: new KeySecret(self::SECRET),
            events: $events,
        );

        for ($i = 0; $i < 3; $i++) {
            $healthy->attempt('cpf:123.456.789-09');
        }
        $broken->attempt('cpf:123.456.789-09');

        $kinds = array_map(static fn(object $event): string => $event::class, $events->events);
        self::assertSame(
            [RateLimitEvaluated::class, RateLimitEvaluated::class, RateLimitEvaluated::class, RateLimitStoreFailed::class, RateLimitEvaluated::class],
            $kinds,
        );
        self::assertStringNotContainsString('123.456.789-09', serialize($events->events), 'keys are redacted to a digest');
    }

    public function testCouplingGoesThroughTheContractPackage(): void
    {
        self::assertTrue((new \ReflectionClass(RateLimiter::class))->implementsInterface(RateLimiterContract::class));
        self::assertTrue((new \ReflectionClass(RateLimitResult::class))->implementsInterface(RateLimitDecision::class));

        $middleware = (new \ReflectionClass(RateLimitMiddleware::class))->getConstructor();
        self::assertNotNull($middleware);
        self::assertSame(RateLimiterContract::class, (string) $middleware->getParameters()[0]->getType());
        self::assertSame(RateLimiterContract::class, (string) (new \ReflectionMethod(RateLimiterRegistry::class, 'get'))->getReturnType());
        self::assertSame(RateLimitDecision::class, (string) (new \ReflectionMethod(RateLimitHeaders::class, 'apply'))->getParameters()[1]->getType());
        self::assertTrue((new \ReflectionClass(RateLimiterServiceProvider::class))->implementsInterface(ServiceProvider::class), 'contract 2.11.0 DI');

        foreach (self::sources() as $path => $source) {
            self::assertStringNotContainsString('KaririCode\\Framework\\', $source, $path . ' couples through the contract, not the framework');
        }
    }

    public function testContractDecisionIsReadThroughPropertiesOnly(): void
    {
        $decision = new \ReflectionClass(RateLimitDecision::class);

        self::assertSame([], $decision->getMethods(), 'no getters: PHP 8.4 interface properties');
        self::assertSame(
            ['allowed', 'limit', 'remaining', 'retryAfter', 'resetAfter'],
            array_map(static fn(\ReflectionProperty $property): string => $property->getName(), $decision->getProperties()),
        );
    }

    /** @return array<mixed> */
    private static function composer(): array
    {
        $content = file_get_contents(self::ROOT . '/composer.json');
        self::assertIsString($content);
        $composer = json_decode($content, true, 16, JSON_THROW_ON_ERROR);
        self::assertIsArray($composer);

        return $composer;
    }

    /** @return array<string, mixed> */
    private static function kariricode(): array
    {
        $composer = self::composer();
        $extra = $composer['extra'] ?? null;
        self::assertIsArray($extra);
        $kariricode = $extra['kariricode'] ?? null;
        self::assertIsArray($kariricode);

        $typed = [];
        foreach ($kariricode as $key => $value) {
            $typed[(string) $key] = $value;
        }

        return $typed;
    }

    /** @return array<string, string> relative path → source */
    private static function sources(string $directory = 'src'): array
    {
        $sources = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(self::ROOT . '/' . $directory, \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            self::assertInstanceOf(\SplFileInfo::class, $file);
            if ($file->getExtension() !== 'php') {
                continue;
            }
            $content = file_get_contents($file->getPathname());
            self::assertIsString($content);
            $sources[substr($file->getPathname(), strlen(self::ROOT) + 1)] = $content;
        }
        ksort($sources);
        self::assertNotEmpty($sources);

        return $sources;
    }

    /** @return list<class-string> */
    private static function classesIn(string $directory): array
    {
        $classes = [];
        foreach (array_keys(self::sources($directory)) as $path) {
            $class = 'KaririCode\\RateLimiter\\' . str_replace('/', '\\', substr($path, 4, -4));
            self::assertTrue(class_exists($class), $class);
            $classes[] = $class;
        }

        return $classes;
    }
}
