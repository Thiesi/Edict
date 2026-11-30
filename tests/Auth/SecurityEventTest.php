<?php

declare(strict_types=1);

namespace Edict\Tests\Auth;

use Edict\Auth\Accounts;
use Edict\Auth\OAuth\ProviderIdentity;
use Edict\Auth\OAuth\SecurityEventVerifier;
use Edict\Auth\SecurityEvents;
use Edict\Auth\SessionStore;
use Edict\Tests\DbTestCase;
use Psr\Http\Message\ResponseInterface;
use Slim\Psr7\Factory\StreamFactory;

/**
 * Google's Cross-Account Protection: Google posts a signed token when a Google
 * account is at risk, and Edict ends that login's sessions.
 */
final class SecurityEventTest extends DbTestCase
{
    private const PATH = '/auth/google/security-events';
    private const ISSUER = 'https://accounts.google.com/';
    private const JWKS = 'https://www.googleapis.com/oauth2/v3/certs';
    private const SUB = '110169484474386276334';

    private static \OpenSSLAsymmetricKey $googleKey;
    private static \OpenSSLAsymmetricKey $otherKey;

    public static function setUpBeforeClass(): void
    {
        self::$googleKey = self::newKey();
        self::$otherKey = self::newKey();
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->http->documents = [
            SecurityEventVerifier::DISCOVERY_URL => self::json(['issuer' => self::ISSUER, 'jwks_uri' => self::JWKS]),
            self::JWKS => self::json(['keys' => [self::jwk(self::$googleKey, 'key-1')]]),
        ];
    }

    private static function newKey(): \OpenSSLAsymmetricKey
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        self::assertNotFalse($key);

        return $key;
    }

    /**
     * @return array<string, string>
     */
    private static function jwk(\OpenSSLAsymmetricKey $key, string $kid): array
    {
        $details = openssl_pkey_get_details($key);
        self::assertIsArray($details);

        return ['kty' => 'RSA', 'alg' => 'RS256', 'use' => 'sig', 'kid' => $kid, 'n' => self::b64($details['rsa']['n']), 'e' => self::b64($details['rsa']['e'])];
    }

    /**
     * @param array<mixed> $value
     *
     * @return array{status: int, body: string}
     */
    private static function json(array $value): array
    {
        return ['status' => 200, 'body' => json_encode($value, JSON_THROW_ON_ERROR)];
    }

    private static function b64(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    /**
     * @param array<string, mixed> $event
     * @param array<string, mixed> $claims overrides
     */
    private static function token(string $type, array $event = [], array $claims = [], ?\OpenSSLAsymmetricKey $key = null, string $kid = 'key-1'): string
    {
        $payload = $claims + [
            'iss' => self::ISSUER,
            'aud' => 'google-client',
            'iat' => 1_800_000_000,
            'jti' => bin2hex(random_bytes(8)),
            'events' => [$type => $event + ['subject' => ['subject_type' => 'iss-sub', 'iss' => self::ISSUER, 'sub' => self::SUB]]],
        ];
        $signed = self::b64((string) json_encode(['alg' => 'RS256', 'kid' => $kid, 'typ' => 'secevent+jwt'])) . '.' . self::b64((string) json_encode($payload));
        self::assertTrue(openssl_sign($signed, $signature, $key ?? self::$googleKey, OPENSSL_ALGO_SHA256));

        return $signed . '.' . self::b64($signature);
    }

    private function send(string $token): ResponseInterface
    {
        return $this->raw('POST', self::PATH, (new StreamFactory())->createStream($token), [], ['Content-Type' => 'application/secevent+jwt']);
    }

    private function account(string $provider = 'google', string $subject = self::SUB): int
    {
        $id = $this->service(Accounts::class)->findOrCreate(new ProviderIdentity($provider, $subject, 'Ada'))['id'];
        $this->service(SessionStore::class)->create($id, SessionStore::READER_TTL);

        return $id;
    }

    private function sessions(int $userId): int
    {
        $stmt = $this->pdo->prepare('SELECT count(*) FROM session WHERE user_id = ?');
        $stmt->execute([$userId]);

        return (int) $stmt->fetchColumn();
    }

    private function notices(): int
    {
        $stmt = $this->pdo->query("SELECT count(*) FROM job WHERE type = 'security-notice'");
        self::assertNotFalse($stmt);

        return (int) $stmt->fetchColumn();
    }

    private function keyFetches(): int
    {
        return count(array_filter($this->http->requests, static fn(array $r): bool => $r['url'] === self::JWKS));
    }

    public function testSigningOutEverywhereAtGoogleEndsTheReadersSessions(): void
    {
        $reader = $this->account();
        $other = $this->account('google', 'someone-else');

        $response = $this->send(self::token(SecurityEvents::SESSIONS_REVOKED));

        self::assertSame(202, $response->getStatusCode());
        self::assertSame(0, $this->sessions($reader));
        self::assertSame(1, $this->sessions($other));
        self::assertSame([['provider' => 'google', 'subject' => self::SUB]], $this->service(Accounts::class)->identities($reader), 'the login stays');
        self::assertSame(0, $this->notices());
    }

    public function testWithdrawnAccessAndADisabledAccountEndSessionsToo(): void
    {
        $reader = $this->account();
        self::assertSame(202, $this->send(self::token(SecurityEvents::TOKENS_REVOKED))->getStatusCode());
        self::assertSame(0, $this->sessions($reader));

        $this->service(SessionStore::class)->create($reader, SessionStore::READER_TTL);
        self::assertSame(202, $this->send(self::token(SecurityEvents::ACCOUNT_DISABLED, ['reason' => 'bulk-account']))->getStatusCode());
        self::assertSame(0, $this->sessions($reader));
    }

    public function testAHijackedAdminLoginEndsEveryAdminSessionAndTellsTheOwner(): void
    {
        $insert = $this->pdo->query("INSERT INTO app_user (display_name, is_admin) VALUES ('owner', true) RETURNING id");
        self::assertNotFalse($insert);
        $admin = (int) $insert->fetchColumn();
        self::assertSame('added', $this->service(Accounts::class)->allowForAdmin('google', self::SUB));
        $this->service(SessionStore::class)->create($admin, SessionStore::ADMIN_TTL);

        $response = $this->send(self::token(SecurityEvents::ACCOUNT_DISABLED, ['reason' => 'hijacking']));

        self::assertSame(202, $response->getStatusCode());
        self::assertSame(0, $this->sessions($admin));
        self::assertSame(1, $this->notices());
        self::assertSame([['provider' => 'google', 'subject' => self::SUB]], $this->service(Accounts::class)->adminIdentities());
    }

    public function testAnEventDeliveredTwiceIsActedOnOnce(): void
    {
        $reader = $this->account();
        $token = self::token(SecurityEvents::SESSIONS_REVOKED);
        self::assertSame(202, $this->send($token)->getStatusCode());
        $this->service(SessionStore::class)->create($reader, SessionStore::READER_TTL);

        $again = $this->send($token);

        self::assertSame(202, $again->getStatusCode());
        self::assertSame(1, $this->sessions($reader), 'a session opened since then stays');
    }

    public function testOtherEventsAndUnknownAccountsAreAcceptedAndChangeNothing(): void
    {
        $reader = $this->account();

        self::assertSame(202, $this->send(self::token('https://schemas.openid.net/secevent/risc/event-type/verification', ['state' => 'test']))->getStatusCode());
        self::assertSame(202, $this->send(self::token('https://schemas.openid.net/secevent/risc/event-type/account-enabled'))->getStatusCode());
        self::assertSame(202, $this->send(self::token(SecurityEvents::SESSIONS_REVOKED, ['subject' => ['subject_type' => 'iss-sub', 'iss' => self::ISSUER, 'sub' => 'nobody']]))->getStatusCode());

        self::assertSame(1, $this->sessions($reader));
    }

    public function testATwitchLoginWithTheSameIdIsNotTouched(): void
    {
        $reader = $this->account('twitch', self::SUB);

        self::assertSame(202, $this->send(self::token(SecurityEvents::SESSIONS_REVOKED))->getStatusCode());

        self::assertSame(1, $this->sessions($reader));
    }

    public function testTokensNotSignedByGoogleAreRefused(): void
    {
        $reader = $this->account();
        $real = self::token(SecurityEvents::SESSIONS_REVOKED);
        $parts = explode('.', $real);
        $claims = json_decode((string) base64_decode(strtr($parts[1], '-_', '+/'), true), true);
        self::assertIsArray($claims);
        self::assertIsArray($claims['events']);
        $claims['events'] = [SecurityEvents::ACCOUNT_DISABLED => $claims['events'][SecurityEvents::SESSIONS_REVOKED]];

        $refused = [
            'another key' => self::token(SecurityEvents::SESSIONS_REVOKED, key: self::$otherKey),
            'an unknown key ID' => self::token(SecurityEvents::SESSIONS_REVOKED, key: self::$otherKey, kid: 'key-2'),
            'a changed payload' => $parts[0] . '.' . self::b64((string) json_encode($claims)) . '.' . $parts[2],
            'another issuer' => self::token(SecurityEvents::SESSIONS_REVOKED, claims: ['iss' => 'https://evil.example/']),
            'no signature' => $parts[0] . '.' . $parts[1] . '.',
            'garbage' => 'not-a-token',
            'nothing' => '',
        ];
        foreach ($refused as $what => $token) {
            self::assertSame(400, $this->send($token)->getStatusCode(), $what);
        }

        self::assertSame(1, $this->sessions($reader));
    }

    public function testATokenForAnotherClientCostsNoRequestToGoogle(): void
    {
        $response = $this->send(self::token(SecurityEvents::SESSIONS_REVOKED, claims: ['aud' => 'someone-elses-client']));

        self::assertSame(400, $response->getStatusCode());
        self::assertSame([], $this->http->requests);
    }

    public function testGooglesKeysAreFetchedOnceAndUnknownKeyIdsCantForceRefetches(): void
    {
        $this->account();
        foreach ([1, 2] as $event) {
            self::assertSame(202, $this->send(self::token(SecurityEvents::SESSIONS_REVOKED))->getStatusCode(), "event $event");
        }
        self::assertSame(1, $this->keyFetches());

        self::assertSame(400, $this->send(self::token(SecurityEvents::SESSIONS_REVOKED, key: self::$otherKey, kid: 'made-up'))->getStatusCode());
        self::assertSame(1, $this->keyFetches(), 'not within five minutes of the last fetch');

        // Later, a new key ID is looked up: Google may have rotated its keys.
        $this->clock->advance(301);
        $this->http->documents[self::JWKS] = self::json(['keys' => [self::jwk(self::$googleKey, 'key-1'), self::jwk(self::$otherKey, 'key-2')]]);
        self::assertSame(202, $this->send(self::token(SecurityEvents::SESSIONS_REVOKED, key: self::$otherKey, kid: 'key-2'))->getStatusCode());
        self::assertSame(2, $this->keyFetches());
    }

    public function testWhenGoogleCantBeReachedGoogleIsAskedToTryAgain(): void
    {
        $reader = $this->account();
        $this->http->unreachable = true;

        $response = $this->send(self::token(SecurityEvents::SESSIONS_REVOKED));

        self::assertSame(503, $response->getStatusCode());
        self::assertSame(1, $this->sessions($reader));

        // Within five minutes, Edict doesn't try Google again.
        $this->http->unreachable = false;
        $requests = count($this->http->requests);
        self::assertSame(503, $this->send(self::token(SecurityEvents::SESSIONS_REVOKED))->getStatusCode());
        self::assertCount($requests, $this->http->requests);

        $this->clock->advance(301);
        self::assertSame(202, $this->send(self::token(SecurityEvents::SESSIONS_REVOKED))->getStatusCode());
        self::assertSame(0, $this->sessions($reader));
    }

    public function testADayOldCopyOfTheKeysServesWhileGoogleIsDown(): void
    {
        $reader = $this->account();
        self::assertSame(202, $this->send(self::token('https://schemas.openid.net/secevent/risc/event-type/verification'))->getStatusCode());
        $this->clock->advance(86_400);
        $this->http->unreachable = true;

        self::assertSame(202, $this->send(self::token(SecurityEvents::SESSIONS_REVOKED))->getStatusCode());

        self::assertSame(0, $this->sessions($reader));
    }
}
