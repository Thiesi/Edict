<?php

declare(strict_types=1);

namespace Edict\Tests\Auth;

use Edict\Auth\OAuth\SecurityEventVerifier;
use PHPUnit\Framework\TestCase;

/**
 * The conversion of Google's published keys (JWK) into keys openssl can check
 * signatures with. Runs without a database.
 */
final class SecurityEventUnitTest extends TestCase
{
    public function testAKeyRebuiltFromItsJwkChecksTheSignaturesOfTheOriginal(): void
    {
        foreach ([2048, 4096] as $bits) {
            $key = openssl_pkey_new(['private_key_bits' => $bits, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
            self::assertNotFalse($key);
            $details = openssl_pkey_get_details($key);
            self::assertIsArray($details);
            $b64 = static fn(string $bytes): string => rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');

            $pem = SecurityEventVerifier::pem($b64($details['rsa']['n']), $b64($details['rsa']['e']));

            self::assertSame($details['key'], $pem, "$bits bits: the same public key as openssl's own");
            self::assertTrue(openssl_sign('event', $signature, $key, OPENSSL_ALGO_SHA256));
            $public = openssl_pkey_get_public($pem);
            self::assertNotFalse($public);
            self::assertSame(1, openssl_verify('event', $signature, $public, OPENSSL_ALGO_SHA256));
            self::assertSame(0, openssl_verify('another event', $signature, $public, OPENSSL_ALGO_SHA256));
        }
    }

    public function testAnUnreadableJwkGivesNoKey(): void
    {
        self::assertSame('', SecurityEventVerifier::pem('', 'AQAB'));
        self::assertSame('', SecurityEventVerifier::pem('!!!', 'AQAB'));
    }
}
