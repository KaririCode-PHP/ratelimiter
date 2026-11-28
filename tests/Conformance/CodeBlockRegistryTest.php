<?php

declare(strict_types=1);

namespace KaririCode\RateLimiter\Tests\Conformance;

use KaririCode\Exception\ErrorCodeTable;
use KaririCode\RateLimiter\Exception\RlCode;
use PHPUnit\Framework\TestCase;

/**
 * RlCode against the ecosystem registry of record, CODE-BLOCKS.md of
 * kariricode/exception, read from the installed package (ADR-009).
 */
final class CodeBlockRegistryTest extends TestCase
{
    private const string REGISTRY = __DIR__ . '/../../vendor/kariricode/exception/CODE-BLOCKS.md';

    public function testRlCodeIsAValidCodeTable(): void
    {
        $table = new ErrorCodeTable(RlCode::class);

        self::assertSame('RL', $table->prefix);
        self::assertSame([8300, 8399], [$table->block->first, $table->block->last]);
    }

    public function testTheRegistryGivesThisPackageItsBlockAndPrefix(): void
    {
        $rows = array_values(array_filter(
            file(self::REGISTRY, FILE_IGNORE_NEW_LINES) ?: [],
            static fn(string $line): bool => str_contains($line, '| kariricode/rate-limiter |'),
        ));

        self::assertCount(1, $rows, 'one block for kariricode/rate-limiter');
        self::assertMatchesRegularExpression('/\A\| 8300–8399 \| RL \| kariricode\/rate-limiter \| (released|claimed) \|/u', $rows[0]);
    }

    public function testCodesFollowTheDocumentedLayout(): void
    {
        $ranges = [
            'caller error' => [8300, 8309],
            'store failure' => [8310, 8319],
            'registry lookup' => [8320, 8329],
            'configuration' => [8330, 8339],
        ];

        foreach (RlCode::cases() as $case) {
            $inRange = array_filter($ranges, static fn(array $range): bool => $case->value >= $range[0] && $case->value <= $range[1]);
            self::assertCount(1, $inRange, $case->name . ' sits in a documented range');
        }
    }
}
