<?php

declare(strict_types=1);

namespace Edict\Auth\OAuth;

use Edict\Clock;
use Edict\Database\Row;

/**
 * Checks a security event token from Google's Cross-Account Protection (RISC):
 * signed with one of Google's published keys, issued by Google and addressed to
 * this site's Google client. Unlike an ID token, it arrives from anyone who can
 * send a POST, so the signature check is what makes it Google's.
 *
 * The keys are kept in the database. They are fetched again when the copy is a
 * day old, or when a token names a key that isn't in it, but not more than once
 * every five minutes, so made-up key IDs can't make Edict call Google at will.
 */
final readonly class SecurityEventVerifier
{
    public const DISCOVERY_URL = 'https://accounts.google.com/.well-known/risc-configuration';
    public const MAX_TOKEN_BYTES = 16_384;
    private const CACHE_NAME = 'google-risc';
    private const REFRESH_AFTER = 86_400;
    private const MIN_REFETCH = 300;

    public function __construct(private HttpClient $http, private \PDO $pdo, private Clock $clock) {}

    /**
     * @return array<mixed> the token's claims
     *
     * @throws SecurityEventRejected if the token is not acceptable
     * @throws OAuthException if Google's keys could not be fetched
     */
    public function verify(string $token, string $clientId): array
    {
        $parts = explode('.', $token);
        if (strlen($token) > self::MAX_TOKEN_BYTES || count($parts) !== 3) {
            throw new SecurityEventRejected('not a signed token');
        }
        [$header, $claims, $signature] = [self::json($parts[0]), self::json($parts[1]), self::base64Url($parts[2])];
        if ($header === null || $claims === null || $signature === null) {
            throw new SecurityEventRejected('unreadable token');
        }
        $kid = $header['kid'] ?? null;
        if (($header['alg'] ?? null) !== 'RS256' || !is_string($kid) || $kid === '') {
            throw new SecurityEventRejected('not signed with RS256 and a key ID');
        }
        // Checked before anything else, so tokens for other sites cost no request to Google.
        $audience = $claims['aud'] ?? null;
        if (!in_array($clientId, is_array($audience) ? $audience : [$audience], true)) {
            throw new SecurityEventRejected('addressed to another client');
        }

        $keys = $this->keys($kid);
        $key = $keys['keys'][$kid] ?? null;
        if ($key === null) {
            throw new SecurityEventRejected('signed with an unknown key');
        }
        $public = openssl_pkey_get_public(self::pem($key['n'], $key['e']));
        if ($public === false || openssl_verify($parts[0] . '.' . $parts[1], $signature, $public, OPENSSL_ALGO_SHA256) !== 1) {
            throw new SecurityEventRejected('bad signature');
        }
        if (($claims['iss'] ?? null) !== $keys['issuer']) {
            throw new SecurityEventRejected('issued by someone else');
        }

        // No expiry check: Google's security event tokens don't expire.
        return $claims;
    }

    /**
     * @return array{issuer: string, keys: array<string, array{n: string, e: string}>}
     */
    private function keys(string $kid): array
    {
        $now = $this->clock->now();
        $stmt = $this->pdo->prepare('SELECT value::text AS value, extract(epoch FROM fetched_at)::bigint AS fetched FROM signing_key_cache WHERE name = ?');
        $stmt->execute([self::CACHE_NAME]);
        $row = $stmt->fetch();
        $cached = is_array($row) ? self::cached(Row::str($row, 'value')) : null;
        $age = is_array($row) ? $now - Row::int($row, 'fetched') : PHP_INT_MAX;

        $stale = $age >= self::REFRESH_AFTER || ($cached !== null && !isset($cached['keys'][$kid]) && $age >= self::MIN_REFETCH);
        if ($cached !== null && !$stale) {
            return $cached;
        }
        if ($cached === null && $age < self::MIN_REFETCH) {
            throw new OAuthException("Google's signing keys were unusable a moment ago");
        }

        try {
            $fresh = $this->fetch();
        } catch (OAuthException $e) {
            // Google unreachable: a day-old copy is still better than none.
            if ($cached !== null) {
                return $cached;
            }

            throw $e;
        } finally {
            // Also after a failure, so a broken answer from Google isn't requested again at once.
            $this->pdo->prepare(
                'INSERT INTO signing_key_cache (name, value, fetched_at) VALUES (?, ?, to_timestamp(?))
                 ON CONFLICT (name) DO UPDATE SET value = EXCLUDED.value, fetched_at = EXCLUDED.fetched_at',
            )->execute([self::CACHE_NAME, json_encode($fresh ?? $cached ?? ['issuer' => '', 'keys' => []], JSON_THROW_ON_ERROR), $now]);
        }

        return $fresh;
    }

    /**
     * @return array{issuer: string, keys: array<string, array{n: string, e: string}>}
     */
    private function fetch(): array
    {
        $discovery = $this->document(self::DISCOVERY_URL);
        $issuer = $discovery['issuer'] ?? null;
        $jwksUri = $discovery['jwks_uri'] ?? null;
        if (!is_string($issuer) || $issuer === '' || !is_string($jwksUri) || !str_starts_with($jwksUri, 'https://')) {
            throw new OAuthException("Google's RISC configuration has no issuer or key address");
        }

        $keys = [];
        $set = $this->document($jwksUri)['keys'] ?? null;
        foreach (is_array($set) ? $set : [] as $jwk) {
            if (is_array($jwk) && ($jwk['kty'] ?? null) === 'RSA' && is_string($jwk['kid'] ?? null) && is_string($jwk['n'] ?? null) && is_string($jwk['e'] ?? null)) {
                $keys[$jwk['kid']] = ['n' => $jwk['n'], 'e' => $jwk['e']];
            }
        }
        if ($keys === []) {
            throw new OAuthException("Google's key set has no RSA keys");
        }

        return ['issuer' => $issuer, 'keys' => $keys];
    }

    /**
     * @return array<mixed>
     */
    private function document(string $url): array
    {
        $response = $this->http->get($url);
        $body = json_decode($response['body'], true);
        if ($response['status'] !== 200 || !is_array($body)) {
            throw new OAuthException(sprintf('%s answered %d', (string) parse_url($url, PHP_URL_HOST), $response['status']));
        }

        return $body;
    }

    /**
     * @return array{issuer: string, keys: array<string, array{n: string, e: string}>}|null
     */
    private static function cached(string $json): ?array
    {
        $value = json_decode($json, true);
        if (!is_array($value) || !is_string($value['issuer'] ?? null) || $value['issuer'] === '' || !is_array($value['keys'] ?? null)) {
            return null;
        }
        $keys = [];
        foreach ($value['keys'] as $kid => $key) {
            if (is_array($key) && is_string($key['n'] ?? null) && is_string($key['e'] ?? null)) {
                $keys[(string) $kid] = ['n' => $key['n'], 'e' => $key['e']];
            }
        }

        return $keys === [] ? null : ['issuer' => $value['issuer'], 'keys' => $keys];
    }

    /**
     * An RSA public key from a JWK's modulus and exponent, as the PEM that openssl
     * reads: a SubjectPublicKeyInfo with the rsaEncryption algorithm.
     */
    public static function pem(string $n, string $e): string
    {
        $modulus = self::base64Url($n);
        $exponent = self::base64Url($e);
        if ($modulus === null || $exponent === null) {
            return '';
        }
        $rsaKey = self::der(0x30, self::derInteger($modulus) . self::derInteger($exponent));
        $algorithm = (string) hex2bin('300d06092a864886f70d0101010500');
        $info = self::der(0x30, $algorithm . self::der(0x03, "\x00" . $rsaKey));

        return "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($info), 64, "\n") . "-----END PUBLIC KEY-----\n";
    }

    private static function der(int $tag, string $content): string
    {
        $length = strlen($content);
        if ($length < 0x80) {
            return chr($tag) . chr($length) . $content;
        }
        $bytes = ltrim(pack('N', $length), "\x00");

        return chr($tag) . chr(0x80 | strlen($bytes)) . $bytes . $content;
    }

    private static function derInteger(string $bytes): string
    {
        $bytes = ltrim($bytes, "\x00");
        // A leading 1 bit would make it negative.
        if ($bytes === '' || ord($bytes[0]) > 0x7f) {
            $bytes = "\x00" . $bytes;
        }

        return self::der(0x02, $bytes);
    }

    /**
     * @return array<mixed>|null
     */
    private static function json(string $part): ?array
    {
        $json = self::base64Url($part);
        $value = $json === null ? null : json_decode($json, true);

        return is_array($value) ? $value : null;
    }

    private static function base64Url(string $value): ?string
    {
        $decoded = base64_decode(strtr($value, '-_', '+/'), true);

        return $decoded === false || $decoded === '' ? null : $decoded;
    }
}
