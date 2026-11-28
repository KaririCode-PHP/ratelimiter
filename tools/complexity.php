<?php

declare(strict_types=1);

/**
 * Spec V4.3.3 §13 complexity budgets, measured on the AST (nikic/php-parser)
 * the way KC CircuitBreaker does (ADR-006). Cognitive complexity (<= 15) is
 * checked by PHPStan with tomasvotruba/cognitive-complexity
 * (phpstan-complexity.neon), in the same `composer complexity` run.
 *
 *   cyclomatic complexity / method  <= 10  McCabe, "modified" variant: a switch or
 *                                          match counts as one decision
 *   nesting depth / method          <= 3
 *   parameters / method             <= 4   breaches only through tools/complexity-baseline.json,
 *                                          which can only shrink
 *   named arguments                        a method call, static call or `new` with 3 or
 *                                          more arguments names all of them (spreads excepted)
 *   public methods / class          <= 10  soft: reported, never failing
 *
 * Usage: php tools/complexity.php src   — exit 1 on any hard violation.
 */

use PhpParser\Node;
use PhpParser\NodeFinder;
use PhpParser\ParserFactory;

require dirname(__DIR__) . '/vendor/autoload.php';

const MAX_CYCLOMATIC = 10;
const MAX_NESTING = 3;
const MAX_PARAMETERS = 4;
const MAX_PUBLIC = 10;
const NAMED_FROM = 3;

$decisions = [
    Node\Stmt\If_::class, Node\Stmt\ElseIf_::class, Node\Stmt\For_::class, Node\Stmt\Foreach_::class,
    Node\Stmt\While_::class, Node\Stmt\Do_::class, Node\Stmt\Catch_::class, Node\Expr\Ternary::class,
    Node\Expr\BinaryOp\Coalesce::class, Node\Expr\BinaryOp\BooleanAnd::class, Node\Expr\BinaryOp\BooleanOr::class,
    Node\Expr\BinaryOp\LogicalAnd::class, Node\Expr\BinaryOp\LogicalOr::class, Node\Expr\BinaryOp\LogicalXor::class,
    Node\Stmt\Switch_::class, Node\Expr\Match_::class,
];
$nesters = [
    Node\Stmt\If_::class, Node\Stmt\For_::class, Node\Stmt\Foreach_::class, Node\Stmt\While_::class,
    Node\Stmt\Do_::class, Node\Stmt\Switch_::class, Node\Stmt\TryCatch::class, Node\Expr\Match_::class,
];

$cyclomatic = static function (Node\Stmt\ClassMethod $method) use ($decisions): int {
    $found = (new NodeFinder())->find((array) $method->getStmts(), static fn(Node $node): bool => in_array($node::class, $decisions, true));

    return 1 + count($found);
};

$nesting = static function (array $nodes, int $depth = 0) use (&$nesting, $nesters): int {
    $max = $depth;
    foreach ($nodes as $node) {
        if (!$node instanceof Node) {
            continue;
        }
        $inner = in_array($node::class, $nesters, true) ? $depth + 1 : $depth;
        $max = max($max, $inner);
        foreach ($node->getSubNodeNames() as $name) {
            $child = $node->{$name};
            $max = max($max, $nesting(is_array($child) ? $child : [$child], $inner));
        }
    }

    return $max;
};

$unnamedCalls = static function (array $nodes): array {
    $calls = (new NodeFinder())->find($nodes, static fn(Node $node): bool => $node instanceof Node\Expr\MethodCall
        || $node instanceof Node\Expr\NullsafeMethodCall
        || $node instanceof Node\Expr\StaticCall
        || ($node instanceof Node\Expr\New_ && !$node->class instanceof Node\Stmt\Class_));
    $lines = [];
    foreach ($calls as $call) {
        $args = array_filter($call->args, static fn($arg): bool => $arg instanceof Node\Arg && !$arg->unpack);
        if (count($args) >= NAMED_FROM && array_filter($args, static fn(Node\Arg $arg): bool => $arg->name === null) !== []) {
            $lines[] = $call->getStartLine();
        }
    }

    return $lines;
};

$baselineFile = __DIR__ . '/complexity-baseline.json';
$baseline = is_file($baselineFile)
    ? json_decode((string) file_get_contents($baselineFile), true, flags: JSON_THROW_ON_ERROR)['parameters'] ?? []
    : [];
$seen = [];
$parser = (new ParserFactory())->createForHostVersion();
$violations = [];
$warnings = [];
$measured = 0;
$files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($argv[1] ?? 'src', FilesystemIterator::SKIP_DOTS));

foreach ($files as $file) {
    if (!$file instanceof SplFileInfo || $file->getExtension() !== 'php') {
        continue;
    }
    $ast = $parser->parse((string) file_get_contents($file->getPathname())) ?? [];
    $namespace = (new NodeFinder())->findFirstInstanceOf($ast, Node\Stmt\Namespace_::class)?->name?->toString() ?? '';

    foreach ($unnamedCalls($ast) as $line) {
        $violations[] = "{$file->getPathname()}:{$line} call with " . NAMED_FROM . '+ arguments must name them';
    }

    foreach ((new NodeFinder())->findInstanceOf($ast, Node\Stmt\ClassLike::class) as $class) {
        $name = $class->name?->toString() ?? '(anonymous)';
        $public = 0;

        foreach ($class->getMethods() as $method) {
            $measured++;
            $id = ltrim("{$namespace}\\{$name}", '\\') . "::{$method->name}";
            $where = "{$file->getPathname()}: {$name}::{$method->name}()";
            $public += $method->isPublic() ? 1 : 0;

            $ccn = $cyclomatic($method);
            if ($ccn > MAX_CYCLOMATIC) {
                $violations[] = "{$where} cyclomatic {$ccn} > " . MAX_CYCLOMATIC;
            }

            $depth = $nesting((array) $method->getStmts());
            if ($depth > MAX_NESTING) {
                $violations[] = "{$where} nesting {$depth} > " . MAX_NESTING;
            }

            $params = count($method->params);
            if ($params > MAX_PARAMETERS) {
                $seen[$id] = true;
                if (($baseline[$id] ?? null) !== $params) {
                    $violations[] = "{$where} parameters {$params} > " . MAX_PARAMETERS . (isset($baseline[$id]) ? " (baseline says {$baseline[$id]})" : ' (not in the baseline)');
                }
            }
        }

        if ($public > MAX_PUBLIC) {
            $warnings[] = "{$file->getPathname()}: {$name} has {$public} public methods (soft budget " . MAX_PUBLIC . ')';
        }
    }
}

foreach (array_diff_key($baseline, $seen) as $id => $params) {
    $violations[] = "baseline entry {$id} ({$params}) no longer breaches the budget: remove it";
}
foreach ($warnings as $warning) {
    fwrite(STDERR, "warning: {$warning}\n");
}
foreach ($violations as $violation) {
    fwrite(STDERR, "violation: {$violation}\n");
}
echo $violations === []
    ? "complexity: {$measured} methods within budgets, " . count($baseline) . " accepted parameter breaches\n"
    : 'complexity: ' . count($violations) . " violation(s)\n";
exit($violations === [] ? 0 : 1);
