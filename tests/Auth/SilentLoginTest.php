<?php

declare(strict_types=1);

namespace Edict\Tests\Auth;

use Edict\Auth\Accounts;
use Edict\Auth\AdminAccount;
use Edict\Auth\SessionStore;
use Edict\Tests\DbTestCase;
use Psr\Http\Message\ResponseInterface;

/**
 * The silent sign-in check with the NETWORK XXIII central login: a reader, or the
 * admin, already signed in there is signed in here without a prompt. It is tried at
 * most every ten minutes, and not after signing out here.
 */
final class SilentLoginTest extends DbTestCase
{
    private const FLOW = 'edict_oauth';
    private const SESSION = 'edict_session';
    private const TRIED = 'edict_sso_tried';
    private const HINT = ['nx_sso_hint' => '1'];
    private const SUBJECT = '6f1c0d52-0b7e-4a39-9d1e-3a2f5c1b7e44';

    protected function extraEnv(): array
    {
        return ['NETWORKXXIII_OIDC_CLIENT_ID' => 'edict-staging', 'NETWORKXXIII_OIDC_CLIENT_SECRET' => 'network-secret'];
    }

    private static function cookieFrom(ResponseInterface $response, string $name): ?string
    {
        foreach ($response->getHeader('Set-Cookie') as $header) {
            if (preg_match('/^' . $name . '=([^;]*)/', $header, $match) === 1) {
                return $match[1];
            }
        }

        return null;
    }

    /**
     * @return array{cookie: string, params: array<string, string>}
     */
    private function check(string $path = '/archive?page=2'): array
    {
        return self::flowFrom($this->get($path, self::HINT, ['Sec-Fetch-Mode' => 'navigate', 'Sec-Fetch-Dest' => 'document']));
    }

    /**
     * @return array{cookie: string, params: array<string, string>}
     */
    private static function flowFrom(ResponseInterface $response): array
    {
        self::assertSame(303, $response->getStatusCode());
        self::assertStringStartsWith('https://login.networkxxiii.de/oauth2/auth?', $response->getHeaderLine('Location'));
        parse_str((string) parse_url($response->getHeaderLine('Location'), PHP_URL_QUERY), $params);

        /** @var array<string, string> $params */
        return ['cookie' => (string) self::cookieFrom($response, self::FLOW), 'params' => $params];
    }

    /**
     * @param array{cookie: string, params: array<string, string>} $flow
     * @param array<string, string> $answer what the central login sends back besides the state
     */
    private function answer(array $flow, array $answer = ['code' => 'the-code'], string $subject = self::SUBJECT): ResponseInterface
    {
        $this->http->claims = [
            'iss' => 'https://login.networkxxiii.de/',
            'aud' => ['edict-staging'],
            'exp' => $this->clock->now() + 3600,
            'nonce' => $flow['params']['nonce'],
            'sub' => $subject,
            'name' => 'Ada',
        ];
        $query = http_build_query($answer + ['state' => $flow['params']['state']]);

        return $this->get("/auth/networkxxiii/callback?$query", [self::FLOW => $flow['cookie']] + self::HINT + [self::TRIED => 'tried']);
    }

    private function allowTheCentralLoginForTheAdmin(): void
    {
        $this->service(AdminAccount::class)->create('sovereign', 'correct horse battery');
        $this->service(Accounts::class)->allowForAdmin('networkxxiii', self::SUBJECT);
    }

    /**
     * @return string the session token
     */
    private function assertAdminSession(ResponseInterface $response): string
    {
        $token = self::cookieFrom($response, self::SESSION);
        self::assertNotNull($token);
        self::assertStringContainsString('Max-Age=' . SessionStore::ADMIN_TTL, implode("\n", $response->getHeader('Set-Cookie')));
        $session = $this->service(SessionStore::class)->load($token);
        self::assertNotNull($session);
        self::assertTrue($session->isAdmin);

        return $token;
    }

    private function countRows(string $sql): int
    {
        $stmt = $this->pdo->query($sql);
        self::assertNotFalse($stmt);

        return (int) $stmt->fetchColumn();
    }

    /**
     * A reader who signed in here once with the central login, then signed out.
     */
    private function existingReader(): void
    {
        $response = $this->get('/auth/networkxxiii');
        parse_str((string) parse_url($response->getHeaderLine('Location'), PHP_URL_QUERY), $params);
        /** @var array<string, string> $params */
        $signedIn = $this->answer(['cookie' => (string) self::cookieFrom($response, self::FLOW), 'params' => $params]);
        self::assertNotNull(self::cookieFrom($signedIn, self::SESSION));
        $this->pdo->exec('DELETE FROM session');
        $this->http->requests = [];
    }

    public function testVisitorsWithoutTheHintSeeNoRedirectAndGetNoCookie(): void
    {
        $response = $this->get('/archive');

        self::assertSame(200, $response->getStatusCode());
        self::assertSame([], $response->getHeader('Set-Cookie'));
    }

    public function testTheHintStartsOneSilentCheckThatRemembersThePage(): void
    {
        $response = $this->get('/archive?page=2', self::HINT);

        self::assertSame(303, $response->getStatusCode());
        self::assertSame('no-store', $response->getHeaderLine('Cache-Control'));
        self::assertContains('edict_sso_tried=tried; Path=/; Max-Age=600; HttpOnly; SameSite=Lax', $response->getHeader('Set-Cookie'));

        $params = $this->check()['params'];
        self::assertSame('none', $params['prompt']);
        self::assertSame('openid profile', $params['scope']);
        self::assertSame('edict-staging', $params['client_id']);
        self::assertSame('S256', $params['code_challenge_method']);
        self::assertNotSame('', $params['state']);
        self::assertNotSame('', $params['nonce']);
        self::assertSame(0, $this->countRows('SELECT count(*) FROM session'), 'starting writes nothing');
    }

    public function testEveryPublicPageCanStartIt(): void
    {
        foreach (['/', '/search?q=edict', '/tag/news', '/some-article'] as $path) {
            self::assertSame(303, $this->get($path, self::HINT)->getStatusCode(), $path);
        }
    }

    public function testItWaitsAfterACheckAndAfterSigningOut(): void
    {
        foreach (['tried', 'out'] as $marker) {
            self::assertSame(200, $this->get('/archive', self::HINT + [self::TRIED => $marker])->getStatusCode(), $marker);
        }
    }

    public function testTheOldMarkerWithoutAnEndNoLongerCounts(): void
    {
        $response = $this->get('/archive', self::HINT + [self::TRIED => '1']);

        self::assertSame(303, $response->getStatusCode());
        self::assertSame('tried', self::cookieFrom($response, self::TRIED));
    }

    public function testItLeavesASignInUnderWayAlone(): void
    {
        $started = $this->get('/auth/google');
        $flow = (string) self::cookieFrom($started, self::FLOW);

        self::assertSame(200, $this->get('/archive', self::HINT + [self::FLOW => $flow])->getStatusCode());
    }

    public function testNoCheckForASignedInReader(): void
    {
        $this->existingReader();
        $flow = $this->check();
        $signedIn = $this->answer($flow);
        $cookies = [self::SESSION => (string) self::cookieFrom($signedIn, self::SESSION)] + self::HINT;

        self::assertSame(200, $this->get('/archive', $cookies)->getStatusCode());
    }

    public function testNoCheckForPrefetchesFramesScriptsOrOtherPages(): void
    {
        $headers = [
            ['Sec-Fetch-Mode' => 'cors'],
            ['Sec-Fetch-Mode' => 'no-cors'],
            ['Sec-Fetch-Dest' => 'iframe'],
            ['Sec-Purpose' => 'prefetch'],
            ['Purpose' => 'prefetch'],
        ];
        foreach ($headers as $header) {
            self::assertSame(200, $this->get('/archive', self::HINT, $header)->getStatusCode(), (string) json_encode($header));
        }
        foreach (['/login', '/feed.atom', '/robots.txt', '/healthz'] as $path) {
            self::assertNotSame(303, $this->get($path, self::HINT)->getStatusCode(), $path);
        }
        self::assertSame('/login', $this->get('/account', self::HINT)->getHeaderLine('Location'));
        self::assertSame(200, $this->get('/archive', ['nx_sso_hint' => '0'])->getStatusCode());
    }

    public function testNotSignedInCentrallyMeansBackToThePageQuietly(): void
    {
        foreach (['login_required', 'interaction_required', 'access_denied', 'server_error'] as $error) {
            $response = $this->answer($this->check(), ['error' => $error]);

            self::assertSame(303, $response->getStatusCode(), $error);
            self::assertSame('/archive?page=2', $response->getHeaderLine('Location'), $error);
            self::assertNull(self::cookieFrom($response, self::SESSION), $error);
            self::assertSame('', self::cookieFrom($response, self::FLOW), 'the flow cookie is cleared');
        }
        self::assertSame([], $this->http->requests, 'no token request');
    }

    public function testConsentRequiredAsksOnceMoreWithoutPromptNone(): void
    {
        $this->existingReader();
        $first = $this->check();

        $again = $this->answer($first, ['error' => 'consent_required']);
        $retry = self::flowFrom($again);

        self::assertSame('no-store', $again->getHeaderLine('Cache-Control'));
        self::assertArrayNotHasKey('prompt', $retry['params']);
        self::assertSame('openid profile', $retry['params']['scope']);
        self::assertNotSame($first['params']['state'], $retry['params']['state']);
        self::assertNotSame($first['params']['nonce'], $retry['params']['nonce']);
        self::assertNotSame($first['params']['code_challenge'], $retry['params']['code_challenge']);
        self::assertCount(1, array_filter($again->getHeader('Set-Cookie'), static fn(string $h): bool => str_starts_with($h, self::FLOW . '=')), 'one flow cookie, the new one');
        self::assertNull(self::cookieFrom($again, self::SESSION));

        $signedIn = $this->answer($retry);
        self::assertSame('/archive?page=2', $signedIn->getHeaderLine('Location'));
        self::assertNotNull(self::cookieFrom($signedIn, self::SESSION));
    }

    public function testTheRetryGetsNoRetryAndIsQuietToo(): void
    {
        $retry = self::flowFrom($this->answer($this->check(), ['error' => 'consent_required']));

        foreach (['consent_required', 'login_required', 'access_denied'] as $error) {
            $response = $this->answer($retry, ['error' => $error]);

            self::assertSame('/archive?page=2', $response->getHeaderLine('Location'), $error);
            self::assertNull(self::cookieFrom($response, self::SESSION), $error);
        }
    }

    public function testTheRetryNeverSignsUp(): void
    {
        $retry = self::flowFrom($this->answer($this->check(), ['error' => 'consent_required']));
        $response = $this->answer($retry);

        self::assertSame('/archive?page=2', $response->getHeaderLine('Location'));
        self::assertNull(self::cookieFrom($response, self::SESSION));
        self::assertSame(0, $this->countRows('SELECT count(*) FROM app_user'));
    }

    public function testTheRetrySignsInTheAdminToo(): void
    {
        $this->allowTheCentralLoginForTheAdmin();
        $retry = self::flowFrom($this->answer($this->check(), ['error' => 'consent_required']));

        $response = $this->answer($retry);

        self::assertSame('/archive?page=2', $response->getHeaderLine('Location'));
        $this->assertAdminSession($response);
    }

    public function testAnExistingReaderIsSignedInAndBackOnThePage(): void
    {
        $this->existingReader();

        $response = $this->answer($this->check());

        self::assertSame('/archive?page=2', $response->getHeaderLine('Location'));
        $token = self::cookieFrom($response, self::SESSION);
        self::assertNotNull($token);
        $session = $this->service(SessionStore::class)->load($token);
        self::assertNotNull($session);
        self::assertFalse($session->isAdmin);
        self::assertSame(['https://login.networkxxiii.de/oauth2/token'], array_column($this->http->requests, 'url'));
    }

    public function testANewCentralAccountIsNotSignedUpSilently(): void
    {
        $response = $this->answer($this->check());

        self::assertSame('/archive?page=2', $response->getHeaderLine('Location'));
        self::assertNull(self::cookieFrom($response, self::SESSION));
        self::assertSame(0, $this->countRows('SELECT count(*) FROM app_user'));
        self::assertSame(0, $this->countRows('SELECT count(*) FROM user_identity'));
    }

    public function testTheAdminGetsAnAdminSessionSilently(): void
    {
        $this->allowTheCentralLoginForTheAdmin();

        $response = $this->answer($this->check());

        self::assertSame('/archive?page=2', $response->getHeaderLine('Location'));
        $this->assertAdminSession($response);
        self::assertSame(1, $this->countRows('SELECT count(*) FROM session'));
    }

    public function testTheAdminSignInPageChecksTooAndLeadsToTheDashboard(): void
    {
        $this->allowTheCentralLoginForTheAdmin();
        self::assertSame('/admin/login', $this->get('/admin', self::HINT)->getHeaderLine('Location'));

        $response = $this->answer($this->check('/admin/login'));

        self::assertSame('/admin/login', $response->getHeaderLine('Location'));
        $token = $this->assertAdminSession($response);
        self::assertSame('/admin', $this->get('/admin/login', [self::SESSION => $token] + self::HINT + [self::TRIED => 'tried'])->getHeaderLine('Location'));
    }

    public function testNoCheckOnTheAdminSignInPageOnceTried(): void
    {
        self::assertSame(200, $this->get('/admin/login', self::HINT + [self::TRIED => 'tried'])->getStatusCode());
    }

    public function testAnAdminWhoseCentralLoginIsNotAllowedStaysSignedOut(): void
    {
        $this->service(AdminAccount::class)->create('sovereign', 'correct horse battery');

        $response = $this->answer($this->check('/admin/login'));

        self::assertSame('/admin/login', $response->getHeaderLine('Location'));
        self::assertNull(self::cookieFrom($response, self::SESSION));
        self::assertSame(0, $this->countRows('SELECT count(*) FROM session'));
    }

    public function testAFailedTokenExchangeIsQuietToo(): void
    {
        $this->existingReader();
        $this->http->rawResponse = ['status' => 500, 'body' => ''];

        $response = $this->answer($this->check());

        self::assertSame('/archive?page=2', $response->getHeaderLine('Location'));
        self::assertNull(self::cookieFrom($response, self::SESSION));
    }

    public function testALostFlowCookieStillEndsQuietly(): void
    {
        $response = $this->get('/auth/networkxxiii/callback?error=login_required&state=whatever');

        self::assertSame('/', $response->getHeaderLine('Location'));
    }

    public function testSigningOutHereStopsTheCheckUntilTheyAskToSignInAgain(): void
    {
        $this->existingReader();
        $signedIn = $this->answer($this->check());
        $cookies = [self::SESSION => (string) self::cookieFrom($signedIn, self::SESSION)];
        $session = $this->service(SessionStore::class)->load($cookies[self::SESSION]);
        self::assertNotNull($session);

        $response = $this->post('/account/logout', ['_csrf' => $session->csrfToken], $cookies);

        self::assertSame(303, $response->getStatusCode());
        self::assertContains('edict_sso_tried=out; Path=/; HttpOnly; SameSite=Lax', $response->getHeader('Set-Cookie'), 'no Max-Age: not over after ten minutes');

        $started = $this->get('/auth/networkxxiii', [self::TRIED => 'out']);
        parse_str((string) parse_url($started->getHeaderLine('Location'), PHP_URL_QUERY), $params);
        /** @var array<string, string> $params */
        $again = $this->answer(['cookie' => (string) self::cookieFrom($started, self::FLOW), 'params' => $params]);
        self::assertNotNull(self::cookieFrom($again, self::SESSION));
        self::assertSame('', self::cookieFrom($again, self::TRIED), 'signing in themselves ends it');
    }

    public function testTheAdminSigningOutStopsItToo(): void
    {
        $this->allowTheCentralLoginForTheAdmin();
        $token = $this->assertAdminSession($this->answer($this->check()));
        $session = $this->service(SessionStore::class)->load($token);
        self::assertNotNull($session);

        $response = $this->post('/admin/logout', ['_csrf' => $session->csrfToken], [self::SESSION => $token]);

        self::assertSame('/admin/login', $response->getHeaderLine('Location'));
        self::assertSame('out', self::cookieFrom($response, self::TRIED));
    }

    public function testANormalSignInWithTheCentralLoginIsUnchanged(): void
    {
        $response = $this->get('/auth/networkxxiii');
        parse_str((string) parse_url($response->getHeaderLine('Location'), PHP_URL_QUERY), $params);

        self::assertArrayNotHasKey('prompt', $params);
    }
}
