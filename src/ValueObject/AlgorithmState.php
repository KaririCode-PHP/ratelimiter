<?php

declare(strict_types=1);

namespace KaririCode\RateLimiter\ValueObject;

/**
 * Typed read access to the state an algorithm persisted earlier. Missing or
 * malformed fields read as absent, which every algorithm treats as a fresh
 * key, so a corrupted entry can never grant more than a fresh key would.
 *
 * Preconditions: none; any array shape is accepted and read defensively.
 *
 * Thread-safety: immutable.
 *
 * Side effects: none.
 *
 * Example: `(new AlgorithmState(['tokens' => 2.5, 'ts' => 0]))->number('tokens')` returns 2.5.
 *
 * References: SPEC-001 §6.
 */
final readonly class AlgorithmState
{
    /** @param array<string, int|float|list<int>> $values */
    public function __construct(private array $values = []) {}

    public function number(string $field): ?float
    {
        $value = $this->values[$field] ?? null;

        return is_int($value) || is_float($value) ? (float) $value : null;
    }

    /** @return list<int> */
    public function timestamps(string $field): array
    {
        $value = $this->values[$field] ?? [];

        return is_array($value) ? $value : [];
    }
}
