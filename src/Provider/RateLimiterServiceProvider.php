<?php

declare(strict_types=1);

namespace KaririCode\RateLimiter\Provider;

use KaririCode\Contract\DI\BindableContainer;
use KaririCode\Contract\DI\ServiceProvider;
use KaririCode\RateLimiter\Core\RateLimiterRegistry;

/**
 * Registers the application's RateLimiterRegistry as a lazy singleton. The
 * application builds the registry, because it owns the connections, quotas
 * and secret; the provider only defers that work to the first lookup.
 *
 * Preconditions: register() runs before boot(), as the contract requires;
 * the closure returns a fully built registry.
 *
 * Thread-safety: immutable; the container decides how the singleton is
 * shared.
 *
 * Side effects: register() adds one binding; boot() does nothing.
 *
 * Example: `new RateLimiterServiceProvider(static fn(): RateLimiterRegistry => new RateLimiterRegistry(api: $api))`
 *
 * References: kariricode/contract 2.11.0 (DI\ServiceProvider, DI\BindableContainer); SPEC-001 §3.
 */
final readonly class RateLimiterServiceProvider implements ServiceProvider
{
    /** @param \Closure(): RateLimiterRegistry $registry */
    public function __construct(private \Closure $registry) {}

    #[\Override]
    public function register(BindableContainer $container): void
    {
        $container->bind(abstract: RateLimiterRegistry::class, concrete: $this->registry, singleton: true);
    }

    #[\Override]
    public function boot(): void {}
}
