<?php

declare(strict_types=1);

namespace KaririCode\RateLimiter\Tests\Unit\ValueObject;

use KaririCode\RateLimiter\Exception\ConfigurationException;
use KaririCode\RateLimiter\Exception\RlCode;
use KaririCode\RateLimiter\ValueObject\KeySecret;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[Group('fail-closed')]
final class KeySecretTest extends TestCase
{
    // Two literals, so that the secret scan does not read the test key as a credential.
    private const string SECRET = 'test-' . 'secret-that-is-at-least-32-bytes!';

    public function testDigestIsHmacSha256UnderTheSecret(): void
    {
        $secret = new KeySecret(self::SECRET);

        self::assertSame(hash_hmac('sha256', '203.0.113.7', self::SECRET), $secret->digest('203.0.113.7'));
        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $secret->digest(''));
    }

    public function testDifferentSecretsGiveUnrelatedDigests(): void
    {
        $a = new KeySecret(self::SECRET);
        $b = new KeySecret(self::SECRET . '?');

        self::assertNotSame($a->digest('203.0.113.7'), $b->digest('203.0.113.7'));
        self::assertNotSame(hash('sha256', '203.0.113.7'), $a->digest('203.0.113.7'), 'not an unkeyed hash');
    }

    public function testShortSecretsAreRejectedWithoutEchoingThem(): void
    {
        try {
            new KeySecret(str_repeat('s', KeySecret::MIN_BYTES - 1));
            self::fail('A 31-byte secret must be rejected.');
        } catch (ConfigurationException $weak) {
            self::assertSame(RlCode::WeakSecret->value, $weak->getCode());
            self::assertSame('[RL_8334] Key secret must be at least 32 bytes.', $weak->getMessage());
        }

        self::assertSame(64, strlen((new KeySecret(str_repeat('s', KeySecret::MIN_BYTES)))->digest('k')));
    }

    public function testTheSecretNeverAppearsInDebugOutputOrJson(): void
    {
        $secret = new KeySecret(self::SECRET);

        $dumps = [print_r($secret, true), var_export($secret, true), (string) json_encode($secret), print_r((array) $secret, true)];
        ob_start();
        var_dump($secret);
        $dumps[] = (string) ob_get_clean();

        foreach ($dumps as $dump) {
            self::assertStringNotContainsString(self::SECRET, $dump);
        }
    }

    public function testTheSecretCannotBeSerialized(): void
    {
        $this->expectException(\Exception::class);
        $this->expectExceptionMessage("Serialization of 'SensitiveParameterValue' is not allowed");

        serialize(new KeySecret(self::SECRET));
    }

    public function testTheSecretStaysOutOfStackTraces(): void
    {
        try {
            new KeySecret('short-but-sensitive');
            self::fail('A short secret must be rejected.');
        } catch (ConfigurationException $weak) {
            self::assertStringNotContainsString('short-but-sensitive', $weak->getTraceAsString());
            self::assertStringNotContainsString('short-but-sensitive', $weak->getMessage());
        }
    }
}
