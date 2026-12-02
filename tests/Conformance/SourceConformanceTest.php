<?php

declare(strict_types=1);

namespace KaririCode\RateLimiter\Tests\Conformance;

use KaririCode\Contract\Exception\Configuration;
use KaririCode\Contract\Exception\ContainerFailure;
use KaririCode\Contract\Exception\ExceptionInterface;
use KaririCode\Contract\Exception\NotFound;
use KaririCode\Contract\Exception\Protocol;
use KaririCode\Contract\Exception\Runtime;
use KaririCode\Contract\Exception\Validation;
use KaririCode\RateLimiter\Contract\LoadSignal;
use KaririCode\RateLimiter\Core\Algorithm\TokenBucket;
use KaririCode\RateLimiter\Core\Policy\AdaptiveQuota;
use KaririCode\RateLimiter\Core\Policy\FixedQuota;
use KaririCode\RateLimiter\Core\Policy\TieredQuota;
use KaririCode\RateLimiter\Core\RateLimiter;
use KaririCode\RateLimiter\Core\RateLimiterRegistry;
use KaririCode\RateLimiter\Core\Store\InMemoryStore;
use KaririCode\RateLimiter\Exception\RlCode;
use KaririCode\RateLimiter\Exception\StoreUnavailableException;
use KaririCode\RateLimiter\Integration\Http\RateLimitHeaders;
use KaririCode\RateLimiter\Integration\Http\RateLimitMiddleware;
use KaririCode\RateLimiter\Tests\Support\FrozenClock;
use KaririCode\RateLimiter\ValueObject\KeySecret;
use KaririCode\RateLimiter\ValueObject\Quota;
use KaririCode\RateLimiter\ValueObject\RateLimitResult;
use Nyholm\Psr7\Factory\Psr17Factory;
use PhpParser\Node;
use PhpParser\NodeFinder;
use PhpParser\ParserFactory;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Spec V4.3.3 source rules on every file of src/ (§29.2): the antipattern
 * list (§18), the documentation criteria (§17), the exception families
 * (§8.4, contract 2.11.0), the message rule (E-047) and the integrity of
 * ADR/SPEC references.
 */
final class SourceConformanceTest extends TestCase
{
    private const string ROOT = __DIR__ . '/../..';

    // Two literals, so that the secret scan does not read the test key as a credential.
    private const string SECRET = 'test-' . 'secret-that-is-at-least-32-bytes!';

    /** The only classes allowed to be non-readonly, with the reason (E-008 taxonomy). */
    private const array MUTABLE = [
        InMemoryStore::class => 'owns per-process state by design; documented as not shared',
    ];

    /** @var list<class-string> */
    private const array FAMILIES = [Validation::class, NotFound::class, Configuration::class, Protocol::class, ContainerFailure::class, Runtime::class];

    public function testEveryFileDeclaresStrictTypesAndExactlyOneMatchingType(): void
    {
        foreach (self::files() as $path => $type) {
            $source = self::read($path);
            self::assertStringContainsString('declare(strict_types=1);', $source, $path);
            self::assertSame(1, self::declarations($source), $path . ' declares exactly one type');
            self::assertTrue(
                class_exists($type) || interface_exists($type) || enum_exists($type),
                $path . ' loads as ' . $type . ' (3.1 did not: hooks on a readonly class are a compile error, E-040)',
            );
        }
    }

    public function testEveryTypeDocumentsTheFiveCriteria(): void
    {
        // §17: C1 role (the summary), C2 preconditions and thread-safety, C3 side effects, C4 example, C5 references.
        foreach (self::types() as $type) {
            $doc = (string) $type->getDocComment();
            self::assertNotSame('', $doc, $type->getName() . ' has a type docblock (C1)');
            foreach (['Preconditions:', 'Thread-safety:', 'Side effects:', 'Example', 'References:'] as $marker) {
                self::assertStringContainsString($marker, $doc, $type->getName() . ' documents ' . $marker);
            }
        }
    }

    public function testConcreteClassesAreFinalAndReadonlyUnlessListed(): void
    {
        $mutable = [];
        foreach (self::types() as $type) {
            if ($type->isInterface() || $type->isEnum()) {
                continue;
            }
            self::assertFalse($type->isAbstract(), $type->getName() . ' is concrete: the exceptions extend the kariricode/exception bases (ADR-009)');
            self::assertTrue($type->isFinal(), $type->getName() . ' is final');
            if (!$type->isReadOnly() && !$type->isSubclassOf(\Throwable::class)) {
                $mutable[] = $type->getName();
            }
        }

        self::assertSame(array_keys(self::MUTABLE), $mutable);
    }

    public function testNoPropertyHooksAndNoMutableStaticState(): void
    {
        // E-040: no hook on a readonly property; §12: no static state survives between requests.
        foreach (self::types() as $type) {
            foreach ($type->getProperties() as $property) {
                if ($property->getDeclaringClass()->getName() !== $type->getName()) {
                    continue;
                }
                $name = $type->getName() . '::$' . $property->getName();
                self::assertFalse($property->hasHooks(), $name . ' has no hooks');
                self::assertFalse($property->isStatic(), $name . ' is not static');
            }
        }
    }

    public function testNoSerializationMagicOrVagueNames(): void
    {
        $banned = ['toarray', 'fromarray', 'tojson', 'jsonserialize', 'serialize', 'unserialize'];
        foreach (self::types() as $type) {
            $short = $type->getShortName();
            self::assertDoesNotMatchRegularExpression('/(Manager|Helper|Util|Utils)$/', $short, $type->getName());
            if ($type->isInterface()) {
                self::assertStringEndsNotWith('Interface', $short, 'interfaces carry no suffix');
            }
            self::assertFalse($type->implementsInterface(\JsonSerializable::class), 'E-001: ' . $type->getName());
            foreach ($type->getMethods() as $method) {
                if ($method->getDeclaringClass()->getName() !== $type->getName()) {
                    continue;
                }
                $name = strtolower($method->getName());
                self::assertNotContains($name, $banned, 'E-001: ' . $type->getName() . '::' . $method->getName());
                if (str_starts_with($name, '__')) {
                    self::assertSame('__construct', $name, 'no magic methods: ' . $type->getName());
                }
            }
        }
    }

    public function testEnumsArePure(): void
    {
        $enums = 0;
        foreach (self::types() as $type) {
            $name = $type->getName();
            if (enum_exists($name)) {
                // RlCode is the one exception: kariricode/exception's ErrorCode is an int-backed enum (ADR-009).
                self::assertSame($name === RlCode::class, (new \ReflectionEnum($name))->isBacked(), 'E-003: ' . $name);
                $enums++;
            }
        }
        self::assertSame(2, $enums, 'FailureMode and the error-code table RlCode are the only enums');
    }

    public function testInheritanceWithinTheComponentStaysShallow(): void
    {
        foreach (self::types() as $type) {
            $depth = 0;
            for ($parent = $type->getParentClass(); $parent !== false; $parent = $parent->getParentClass()) {
                $depth += $parent->isInternal() ? 0 : 1;
            }
            self::assertLessThanOrEqual(2, $depth, $type->getName());
        }
    }

    public function testCallsWithThreeOrMoreArgumentsNameThem(): void
    {
        $offenders = [];
        foreach (array_keys(self::files()) as $path) {
            foreach (self::unnamedCallLines(self::read($path)) as $line) {
                $offenders[] = $path . ':' . $line;
            }
        }

        self::assertSame([], $offenders, 'Spec V4.3.3 §30: a method call, static call or `new` with three or more arguments names them');
    }

    public function testEveryExceptionHasOneContractFamilyAndCodesFromTheEcosystemRange(): void
    {
        $exceptions = 0;
        foreach (self::types() as $type) {
            if (!$type->isSubclassOf(\Throwable::class)) {
                continue;
            }
            $exceptions++;
            $base = $type->getParentClass();
            self::assertNotFalse($base, $type->getName());
            self::assertSame('KaririCode\\Exception', $base->getNamespaceName(), $type->getName() . ' extends a kariricode/exception family base (ADR-009)');
            $families = array_values(array_filter(self::FAMILIES, static fn(string $family): bool => $type->implementsInterface($family)));
            self::assertCount(1, $families, $type->getName() . ' implements exactly one family (contract 2.11.0, §8.4)');
            $own = array_filter($type->getReflectionConstants(), static fn(\ReflectionClassConstant $constant): bool => $constant->getDeclaringClass()->getName() === $type->getName());
            self::assertSame([], $own, $type->getName() . ': codes live in RlCode, not in class constants');
        }

        self::assertSame(4, $exceptions);
        self::assertSame('RL', RlCode::prefix());
        $codes = array_map(static fn(RlCode $case): int => $case->value, RlCode::cases());
        foreach ($codes as $code) {
            self::assertTrue(RlCode::block()->contains($code), (string) $code);
        }
        self::assertSame('RL 8300–8399', self::composerExtra('error-code-range'), 'the block CODE-BLOCKS.md of kariricode/exception gives the RateLimiter');
        preg_match_all('/^\| RL-(\d{4}) \|/m', self::read('README.md'), $documented);
        $readme = array_map(intval(...), $documented[1]);
        sort($codes);
        sort($readme);
        self::assertSame($codes, $readme, 'README §10 lists every code');
    }

    #[Group('fail-closed')]
    public function testMessagesNeverRepeatTheRejectedValue(): void
    {
        // E-047: messages reach logs; they state the rule, never the input.
        $store = new InMemoryStore(new FrozenClock());
        $secret = new KeySecret(self::SECRET);
        $limiter = new RateLimiter(name: 'api', algorithm: new TokenBucket(), quotas: new FixedQuota(Quota::perMinute(3)), store: $store, secret: $secret);
        $factory = new Psr17Factory();
        $signal = new readonly class implements LoadSignal {
            public function pressure(): float
            {
                return 0.0;
            }
        };
        $attempts = [
            '7777' => static fn(): mixed => Quota::of(limit: -7777, periodSeconds: 60),
            '8888' => static fn(): mixed => Quota::of(limit: 1, periodSeconds: -8888),
            'INF' => static fn(): mixed => Quota::perMinute(1)->scaled(INF),
            'Sentinel' => static fn(): mixed => new RateLimiter(name: 'Sentinel:Name', algorithm: new TokenBucket(), quotas: new FixedQuota(Quota::perMinute(1)), store: $store, secret: $secret),
            'sentinel-short' => static fn(): mixed => new KeySecret('sentinel-short'),
            'sentinel-tier' => static fn(): mixed => new TieredQuota(tiers: ['pro' => Quota::perHour(1)], tierOf: static fn(string $key): string => 'pro', fallback: 'sentinel-tier'),
            '7.75' => static fn(): mixed => new AdaptiveQuota(base: new FixedQuota(Quota::perMinute(1)), signal: $signal, floor: 7.75),
            'SENTINEL' => static fn(): mixed => new RateLimitHeaders(policy: 'SENTINEL', windowSeconds: 60),
            '9191' => static fn(): mixed => new RateLimitHeaders(policy: 'api', windowSeconds: -9191),
            '5151' => static fn(): mixed => new RateLimitMiddleware(
                limiter: $limiter,
                keyOf: static fn(ServerRequestInterface $request): string => 'k',
                headers: new RateLimitHeaders(policy: 'api', windowSeconds: 60),
                responses: $factory,
                streams: $factory,
                cost: -5151,
            ),
            '4242' => static fn(): mixed => $limiter->attempt('k', -4242),
            '6363' => static fn(): mixed => $limiter->attempt('k', 6363),
            '9999' => static fn(): mixed => RateLimitResult::allowed(limit: 1, remaining: 9999, resetAfterMs: 0),
            'sentinel-limiter' => static fn(): mixed => (new RateLimiterRegistry(api: $limiter))->get('sentinel-limiter'),
            'db-7' => static fn(): mixed => throw StoreUnavailableException::commandRejected('WRONGTYPE Operation against key sentinel on db-7'),
        ];

        foreach ($attempts as $sentinel => $attempt) {
            try {
                $attempt();
                self::fail('Expected a rejection for ' . $sentinel);
            } catch (ExceptionInterface $rejected) {
                self::assertStringNotContainsString((string) $sentinel, $rejected->getMessage());
                self::assertMatchesRegularExpression('/^\[RL_83\d\d\] /', $rejected->getMessage());
                self::assertSame((int) substr($rejected->getMessage(), 4, 4), $rejected->getCode());
            }
        }
    }

    #[Group('fail-closed')]
    public function testCatchBlocksNeverFailOpenSilently(): void
    {
        // A catch either rethrows or hands the decision to the explicit FailureMode (ADR-003).
        foreach (array_keys(self::files()) as $path) {
            $source = self::code(self::read($path));
            $offset = 0;
            while (($at = strpos($source, 'catch (', $offset)) !== false) {
                $open = strpos($source, '{', $at);
                self::assertIsInt($open);
                $body = self::block($source, $open);
                self::assertMatchesRegularExpression('/\bthrow\b|onStoreFailure/', $body, $path . ' catch at byte ' . $at);
                $offset = $open + 1;
            }
        }
    }

    #[Group('fail-closed')]
    public function testNoDebugOutputSuperglobalsSuppressionsOrWeakRandomness(): void
    {
        $bannedTokens = [T_EVAL => 'eval', T_EXIT => 'exit/die', T_ECHO => 'echo', T_PRINT => 'print', T_INLINE_HTML => 'inline HTML'];
        $bannedCalls = ['var_dump', 'print_r', 'debug_zval_dump', 'error_log', 'rand', 'mt_rand', 'uniqid', 'lcg_value', 'shuffle', 'array_rand'];
        foreach (array_keys(self::files()) as $path) {
            $source = self::read($path);
            self::assertDoesNotMatchRegularExpression('/@phpstan-ignore|@psalm-suppress/', $source, $path);
            $tokens = token_get_all($source);
            foreach ($tokens as $i => $token) {
                if (!is_array($token)) {
                    continue;
                }
                self::assertArrayNotHasKey($token[0], $bannedTokens, $path . ':' . $token[2]);
                if ($token[0] === T_VARIABLE) {
                    self::assertDoesNotMatchRegularExpression('/^\$(_[A-Z]+|GLOBALS)$/', $token[1], $path . ':' . $token[2]);
                }
                if ($token[0] === T_STRING && in_array(strtolower($token[1]), $bannedCalls, true) && self::isFunctionCall($tokens, $i)) {
                    self::fail(sprintf('%s:%d calls %s()', $path, $token[2], $token[1]));
                }
            }
        }
    }

    public function testAlgorithmsNeverReadTheApplicationClock(): void
    {
        // ADR-002: the clock is Redis TIME (or the store's PSR-20 clock), never the node's.
        $clockCalls = ['time', 'microtime', 'hrtime', 'date', 'gmdate', 'gettimeofday', 'date_create'];
        foreach (array_keys(self::files()) as $path) {
            if (!str_starts_with($path, 'src/Core/Algorithm/')) {
                continue;
            }
            $tokens = token_get_all(self::read($path));
            foreach ($tokens as $i => $token) {
                if (!is_array($token) || !in_array($token[0], [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED], true)) {
                    continue;
                }
                self::assertDoesNotMatchRegularExpression('/DateTime|Clock/', $token[1], $path . ':' . $token[2]);
                if (in_array(strtolower(ltrim($token[1], '\\')), $clockCalls, true)) {
                    self::assertFalse(self::isFunctionCall($tokens, $i), sprintf('%s:%d calls %s()', $path, $token[2], $token[1]));
                }
            }
        }
    }

    public function testAdrAndSpecReferencesResolve(): void
    {
        $documents = array_merge(
            array_keys(self::files()),
            ['README.md', 'CHANGELOG.md', 'SECURITY.md'],
            self::markdown('docs'),
        );
        $spec = self::read(self::single('docs/spec/SPEC-001-*.md'));

        foreach ($documents as $document) {
            $text = self::read($document);
            preg_match_all('/\b(ADR|SPEC)-(\d{3})\b/', $text, $references, PREG_SET_ORDER);
            foreach ($references as [$reference, $kind]) {
                $folder = $kind === 'ADR' ? 'docs/adr/' : 'docs/spec/';
                self::assertCount(1, glob(self::ROOT . '/' . $folder . $reference . '-*.md') ?: [], $document . ' → ' . $reference);
            }
            preg_match_all('/SPEC-001 (G-\d{2})/', $text, $gaps);
            foreach ($gaps[1] as $gap) {
                self::assertStringContainsString('**' . $gap . '**', $spec, $document . ' → ' . $gap);
            }
            if (str_ends_with($document, '.md')) {
                preg_match_all('/\]\((?!https?:|#|mailto:)([^)#\s]+)(?:#[^)]*)?\)/', $text, $links);
                foreach ($links[1] as $link) {
                    self::assertFileExists(self::ROOT . '/' . dirname($document) . '/' . $link, $document . ' → ' . $link);
                }
            }
        }
    }

    /** @return list<int> start lines of the calls with three or more arguments, spreads aside, one of them positional */
    private static function unnamedCallLines(string $code): array
    {
        $calls = (new NodeFinder())->find(
            (new ParserFactory())->createForHostVersion()->parse($code) ?? [],
            static fn(Node $node): bool => $node instanceof Node\Expr\MethodCall
                || $node instanceof Node\Expr\NullsafeMethodCall
                || $node instanceof Node\Expr\StaticCall
                || ($node instanceof Node\Expr\New_ && !$node->class instanceof Node\Stmt\Class_),
        );
        $lines = [];
        foreach ($calls as $call) {
            if (!$call instanceof Node\Expr\CallLike || $call->isFirstClassCallable()) {
                continue;
            }
            $arguments = array_filter($call->getArgs(), static fn(Node\Arg $argument): bool => !$argument->unpack);
            if (count($arguments) >= 3 && array_filter($arguments, static fn(Node\Arg $argument): bool => $argument->name === null) !== []) {
                $lines[] = $call->getStartLine();
            }
        }

        return $lines;
    }

    /** @return array<string, string> path relative to the root → expected type name */
    private static function files(): array
    {
        $files = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(self::ROOT . '/src', \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            self::assertInstanceOf(\SplFileInfo::class, $file);
            if ($file->getExtension() !== 'php') {
                continue;
            }
            $relative = substr($file->getPathname(), strlen(self::ROOT . '/src') + 1, -4);
            $files['src/' . $relative . '.php'] = 'KaririCode\\RateLimiter\\' . str_replace('/', '\\', $relative);
        }
        ksort($files);
        self::assertNotEmpty($files);

        return $files;
    }

    /** @return list<\ReflectionClass<object>> */
    private static function types(): array
    {
        $types = [];
        foreach (self::files() as $type) {
            if (class_exists($type) || interface_exists($type) || enum_exists($type)) {
                $types[] = new \ReflectionClass($type);
            }
        }

        return $types;
    }

    /** @return list<string> */
    private static function markdown(string $directory): array
    {
        $files = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(self::ROOT . '/' . $directory, \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            self::assertInstanceOf(\SplFileInfo::class, $file);
            if ($file->getExtension() === 'md') {
                $files[] = substr($file->getPathname(), strlen(self::ROOT) + 1);
            }
        }
        sort($files);

        return $files;
    }

    private static function single(string $pattern): string
    {
        $matches = glob(self::ROOT . '/' . $pattern) ?: [];
        self::assertCount(1, $matches, $pattern);

        return substr($matches[0], strlen(self::ROOT) + 1);
    }

    private static function read(string $path): string
    {
        $content = file_get_contents(self::ROOT . '/' . $path);
        self::assertIsString($content, $path);

        return $content;
    }

    private static function composerExtra(string $field): mixed
    {
        $composer = json_decode(self::read('composer.json'), true, 16, JSON_THROW_ON_ERROR);
        self::assertIsArray($composer);
        $extra = $composer['extra'] ?? null;
        self::assertIsArray($extra);
        $kariricode = $extra['kariricode'] ?? null;
        self::assertIsArray($kariricode);

        return $kariricode[$field] ?? null;
    }

    private static function declarations(string $source): int
    {
        $tokens = array_values(array_filter(
            token_get_all($source),
            static fn(array|string $token): bool => !is_array($token) || !in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true),
        ));
        $count = 0;
        foreach ($tokens as $i => $token) {
            if (!is_array($token) || !in_array($token[0], [T_CLASS, T_INTERFACE, T_TRAIT, T_ENUM], true)) {
                continue;
            }
            $previous = $tokens[$i - 1] ?? null;
            $count += is_array($previous) && in_array($previous[0], [T_DOUBLE_COLON, T_NEW], true) ? 0 : 1;
        }

        return $count;
    }

    /** The source without comments, so docblock examples are not read as code. */
    private static function code(string $source): string
    {
        $code = '';
        foreach (token_get_all($source) as $token) {
            $code .= is_array($token) ? (in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true) ? '' : $token[1]) : $token;
        }

        return $code;
    }

    /** Text of the brace-delimited block opening at $open. */
    private static function block(string $source, int $open): string
    {
        $depth = 0;
        $length = strlen($source);
        for ($i = $open; $i < $length; $i++) {
            $depth += match ($source[$i]) {
                '{' => 1,
                '}' => -1,
                default => 0,
            };
            if ($depth === 0) {
                return substr($source, $open, $i - $open + 1);
            }
        }
        self::fail('Unbalanced braces.');
    }

    /** @param list<array{int, string, int}|string> $tokens */
    private static function isFunctionCall(array $tokens, int $at): bool
    {
        $next = null;
        for ($i = $at + 1; $next === null && isset($tokens[$i]); $i++) {
            $next = is_array($tokens[$i]) && $tokens[$i][0] === T_WHITESPACE ? null : $tokens[$i];
        }
        $previous = null;
        for ($i = $at - 1; $previous === null && $i >= 0; $i--) {
            $previous = is_array($tokens[$i]) && $tokens[$i][0] === T_WHITESPACE ? null : $tokens[$i];
        }

        return $next === '(' && !(is_array($previous) && in_array($previous[0], [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION], true));
    }
}
