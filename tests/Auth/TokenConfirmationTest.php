<?php

declare(strict_types=1);

namespace Edict\Tests\Auth;

use Edict\Auth\Accounts;
use Edict\Auth\AdminAccount;
use Edict\Auth\SessionStore;
use Edict\Auth\Totp;
use Edict\Tests\DbTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Http\Message\ResponseInterface;

/**
 * Creating an API token, confirmed with a new sign-in at the central login.
 */
final class TokenConfirmationTest extends DbTestCase
{
    private const PASSWORD = 'correct horse battery';
    private const SESSION = 'edict_session';
    private const FLOW = 'edict_oauth';
    private const SUBJECT = '6f1c0d52-0b7e-4a39-9d1e-3a2f5c1b7e44';

    private string $secret;

    protected function extraEnv(): array
    {
        return ['NETWORKXXIII_OIDC_CLIENT_ID' => 'edict-staging', 'NETWORKXXIII_OIDC_CLIENT_SECRET' => 'network-secret'];
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->secret = $this->service(AdminAccount::class)->create('sovereign', self::PASSWORD);
    }

    private function number(string $sql): int
    {
        $stmt = $this->pdo->query($sql);
        $value = $stmt === false ? null : $stmt->fetchColumn();
        self::assertIsNumeric($value);

        return (int) $value;
    }

    /**
     * @return array<string, string>
     */
    private function adminSession(): array
    {
        return [self::SESSION => $this->service(SessionStore::class)->create($this->number('SELECT id FROM app_user WHERE is_admin'), SessionStore::ADMIN_TTL)];
    }

    private function link(): void
    {
        $this->service(Accounts::class)->allowForAdmin('networkxxiii', self::SUBJECT);
    }

    /**
     * @param array<string, string> $cookies
     * @param array<string, string> $fields
     */
    private function ask(array $cookies, array $fields = []): ResponseInterface
    {
        $session = $this->service(SessionStore::class)->load($cookies[self::SESSION]);
        self::assertNotNull($session);

        return $this->post('/admin/tokens', $fields + ['_csrf' => $session->csrfToken, 'name' => 'She-Ra', 'may_publish' => 'yes', 'confirm' => 'networkxxiii', 'password' => '', 'code' => ''], $cookies);
    }

    /**
     * @param array<string, string> $cookies
     * @param array<string, mixed> $claims
     */
    private function comeBack(ResponseInterface $start, array $cookies, array $claims = []): ResponseInterface
    {
        self::assertSame(303, $start->getStatusCode());
        parse_str((string) parse_url($start->getHeaderLine('Location'), PHP_URL_QUERY), $params);
        self::assertIsString($params['nonce'] ?? null);
        self::assertIsString($params['state'] ?? null);
        self::assertSame(1, preg_match('/' . self::FLOW . '=([^;]+)/', $start->getHeaderLine('Set-Cookie'), $flow));
        $this->http->claims = $claims + [
            'iss' => 'https://login.networkxxiii.de/',
            'aud' => ['edict-staging'],
            'exp' => $this->clock->now() + 3600,
            'nonce' => $params['nonce'],
            'sub' => self::SUBJECT,
            'name' => 'Ada',
            'auth_time' => $this->clock->now(),
            'acr' => 'mfa',
        ];
        $query = http_build_query(['code' => 'the-code', 'state' => $params['state']]);

        return $this->get("/auth/networkxxiii/callback?$query", $cookies + [self::FLOW => $flow[1] ?? '']);
    }

    public function testANewSignInAtTheCentralLoginCreatesTheToken(): void
    {
        $this->link();
        $cookies = $this->adminSession();
        $page = (string) $this->get('/admin/tokens', $cookies)->getBody();
        self::assertStringContainsString('name="confirm" value="networkxxiii"', $page);
        self::assertStringContainsString('<summary>Use the admin password instead</summary>', $page);

        $start = $this->ask($cookies);
        self::assertStringStartsWith('https://login.networkxxiii.de/oauth2/auth?', $start->getHeaderLine('Location'));
        self::assertStringContainsString('&prompt=login', $start->getHeaderLine('Location'), 'an existing sign-in there is not enough');
        self::assertSame(0, $this->number('SELECT count(*) FROM api_token'));

        $this->clock->advance(60);
        $done = $this->comeBack($start, $cookies);
        self::assertSame(200, $done->getStatusCode());
        self::assertSame('no-store', $done->getHeaderLine('Cache-Control'));
        self::assertStringNotContainsString(self::SESSION . '=', $done->getHeaderLine('Set-Cookie'), 'the session stays as it is');
        $html = (string) $done->getBody();
        self::assertMatchesRegularExpression('/<input id="new-token" value="edict_[A-Za-z0-9_-]{43}" readonly/', $html);
        self::assertStringContainsString('data-copy="new-token"', $html);
        self::assertStringContainsString('She-Ra: may write and publish', $html);
        self::assertSame(1, $this->number("SELECT count(*) FROM api_token WHERE name = 'She-Ra' AND may_publish"));
        self::assertSame(1, $this->number("SELECT count(*) FROM job WHERE type = 'security-notice' AND payload::text LIKE '%She-Ra%'"));
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function notEnough(): iterable
    {
        yield 'password alone' => [['acr' => 'single'], 'token-weak-sign-in'];
        yield 'strength unknown' => [['acr' => null], 'token-weak-sign-in'];
        yield 'an older sign-in' => [['auth_time' => 1_800_000_000 - 1], 'token-weak-sign-in'];
        yield 'time unknown' => [['auth_time' => null], 'token-weak-sign-in'];
        yield 'another account' => [['sub' => 'someone-else'], 'token-wrong-account'];
        yield 'a bad ID token' => [['nonce' => 'other'], 'provider-error'];
    }

    /**
     * @param array<string, mixed> $claims
     */
    #[DataProvider('notEnough')]
    public function testAnythingLessCreatesNothing(array $claims, string $notice): void
    {
        $this->link();
        $cookies = $this->adminSession();

        $done = $this->comeBack($this->ask($cookies), $cookies, $claims);

        self::assertSame("/admin/tokens?notice=$notice", $done->getHeaderLine('Location'));
        self::assertSame(0, $this->number('SELECT count(*) FROM api_token'));
        self::assertSame(0, $this->number('SELECT count(*) FROM app_user WHERE NOT is_admin'), 'and no reader account');
    }

    public function testAReadersAccountCannotConfirm(): void
    {
        $this->link();
        $cookies = $this->adminSession();
        $this->service(Accounts::class)->findOrCreate(new \Edict\Auth\OAuth\ProviderIdentity('networkxxiii', 'reader', 'Reader'));

        $done = $this->comeBack($this->ask($cookies), $cookies, ['sub' => 'reader']);

        self::assertSame('/admin/tokens?notice=token-wrong-account', $done->getHeaderLine('Location'));
    }

    public function testItNeedsTheSessionThatAsked(): void
    {
        $this->link();
        $cookies = $this->adminSession();
        $start = $this->ask($cookies);

        self::assertSame('/admin/tokens?notice=expired', $this->comeBack($start, [])->getHeaderLine('Location'));
        self::assertSame(0, $this->number('SELECT count(*) FROM api_token'));
    }

    public function testCancellingLeadsBackToTheTokens(): void
    {
        $this->link();
        $cookies = $this->adminSession();
        $start = $this->ask($cookies);
        parse_str((string) parse_url($start->getHeaderLine('Location'), PHP_URL_QUERY), $params);
        preg_match('/' . self::FLOW . '=([^;]+)/', $start->getHeaderLine('Set-Cookie'), $flow);

        $query = http_build_query(['error' => 'access_denied', 'state' => $params['state'] ?? '']);
        $done = $this->get("/auth/networkxxiii/callback?$query", $cookies + [self::FLOW => $flow[1] ?? '']);

        self::assertSame('/admin/tokens?notice=cancelled', $done->getHeaderLine('Location'));
    }

    public function testWithoutALinkedStationAccountThePasswordIsTheOnlyWay(): void
    {
        $cookies = $this->adminSession();
        self::assertStringNotContainsString('name="confirm"', (string) $this->get('/admin/tokens', $cookies)->getBody());

        self::assertSame(422, $this->ask($cookies)->getStatusCode());
        self::assertSame(0, $this->number('SELECT count(*) FROM api_token'));
    }

    public function testATypedCodeMeansThePassword(): void
    {
        $this->link();
        $cookies = $this->adminSession();

        $wrong = $this->ask($cookies, ['password' => 'wrong', 'code' => '000000']);
        self::assertSame(422, $wrong->getStatusCode());
        self::assertStringContainsString('<details class="confirm-password" open>', (string) $wrong->getBody());

        $code = Totp::code($this->secret, intdiv($this->clock->now(), 30));
        self::assertSame(200, $this->ask($cookies, ['password' => self::PASSWORD, 'code' => $code])->getStatusCode());
        self::assertSame(1, $this->number('SELECT count(*) FROM api_token'));
    }
}
