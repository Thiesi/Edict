<?php

declare(strict_types=1);

namespace Edict\Tests\Auth;

use Edict\Tests\DbTestCase;
use Psr\Http\Message\ResponseInterface;

/**
 * The NETWORK XXIII central login: one more provider next to Google and Twitch.
 * The flow itself is the same for all of them (OAuthLoginTest); this checks what
 * is particular to this one.
 */
final class NetworkLoginTest extends DbTestCase
{
    private const FLOW = 'edict_oauth';
    private const SESSION = 'edict_session';
    private const MARK = '<img class="provider-mark" src="/assets/providers/networkxxiii.svg" alt="" width="18" height="15">';

    protected function extraEnv(): array
    {
        return ['NETWORKXXIII_OIDC_CLIENT_ID' => 'edict-staging', 'NETWORKXXIII_OIDC_CLIENT_SECRET' => 'network-secret'];
    }

    /**
     * @return array{cookie: string, params: array<string, string>}
     */
    private function start(): array
    {
        $response = $this->get('/auth/networkxxiii');
        self::assertSame(303, $response->getStatusCode());
        self::assertStringStartsWith('https://login.networkxxiii.de/oauth2/auth?', $response->getHeaderLine('Location'));
        parse_str((string) parse_url($response->getHeaderLine('Location'), PHP_URL_QUERY), $params);
        preg_match('/' . self::FLOW . '=([^;]+)/', $response->getHeaderLine('Set-Cookie'), $cookie);

        /** @var array<string, string> $params */
        return ['cookie' => $cookie[1] ?? '', 'params' => $params];
    }

    /**
     * @param array{cookie: string, params: array<string, string>} $flow
     * @param array<string, mixed> $claims
     */
    private function finish(array $flow, array $claims = []): ResponseInterface
    {
        $this->http->claims = $claims + [
            'iss' => 'https://login.networkxxiii.de/',
            'aud' => ['edict-staging'],
            'exp' => $this->clock->now() + 3600,
            'nonce' => $flow['params']['nonce'],
            'sub' => '6f1c0d52-0b7e-4a39-9d1e-3a2f5c1b7e44',
            'name' => 'Ada',
            'amr' => ['pwd', 'otp'],
        ];
        $query = http_build_query(['code' => 'the-code', 'state' => $flow['params']['state']]);

        return $this->get("/auth/networkxxiii/callback?$query", [self::FLOW => $flow['cookie']]);
    }

    public function testTheLoginPageOffersItNextToTheOthers(): void
    {
        $body = (string) $this->get('/login')->getBody();

        foreach (['google', 'twitch', 'networkxxiii'] as $provider) {
            self::assertStringContainsString("/auth/$provider?next=", $body);
        }
        self::assertStringContainsString('Continue with NETWORK XXIII', $body);
    }

    public function testGoogleAndTwitchFollowTheirBrandGuidelinesAndTheStationLoginTheTheme(): void
    {
        $body = (string) $this->get('/login')->getBody();

        foreach (['google' => 'Google', 'twitch' => 'Twitch'] as $provider => $label) {
            self::assertStringContainsString(
                "<a class=\"provider-button provider-$provider\" href=\"/auth/$provider?next=%2F\"><img src=\"/assets/providers/$provider.svg\" alt=\"\" width=\"20\" height=\"20\"><span>Continue with $label</span></a>",
                $body,
            );
            self::assertFileExists(dirname(__DIR__, 2) . "/public/assets/providers/$provider.svg");
        }
        self::assertStringContainsString('<a class="button button-primary" href="/auth/networkxxiii?next=%2F">' . self::MARK . '<span>Continue with NETWORK XXIII</span></a>', $body);
        self::assertFileExists(dirname(__DIR__, 2) . '/public/assets/fonts/roboto-500.woff2');
    }

    public function testTheCentralLoginComesFirstWithItsRedMark(): void
    {
        $body = (string) $this->get('/login')->getBody();

        preg_match_all('~href="/auth/(\w+)\?~', $body, $order);
        self::assertSame(['networkxxiii', 'google', 'twitch'], $order[1]);

        $mark = (string) file_get_contents(dirname(__DIR__, 2) . '/public/assets/providers/networkxxiii.svg');
        self::assertStringContainsString('<path fill="#cd2127" d="M6.05 314.7 ', $mark);
        self::assertStringNotContainsString('currentColor', $mark);
    }

    public function testTheAdminSignInUsesTheSameButtonsInTheSameOrder(): void
    {
        $body = (string) $this->get('/admin/login')->getBody();

        preg_match_all('~href="/auth/(\w+)\?next=%2Fadmin"~', $body, $order);
        self::assertSame(['networkxxiii', 'google', 'twitch'], $order[1]);
        self::assertStringContainsString('<a class="button" href="/auth/networkxxiii?next=%2Fadmin">' . self::MARK . '<span>Continue with NETWORK XXIII</span></a>', $body);
        self::assertStringContainsString('<a class="provider-button provider-google" href="/auth/google?next=%2Fadmin"><img src="/assets/providers/google.svg"', $body);
        self::assertStringContainsString('/assets/providers/providers.css', $body);
    }

    public function testItAsksForTheIdAndTheNameOnly(): void
    {
        $params = $this->start()['params'];

        self::assertSame('edict-staging', $params['client_id']);
        self::assertSame('http://localhost:8080/auth/networkxxiii/callback', $params['redirect_uri']);
        self::assertSame('openid profile', $params['scope']);
        self::assertSame('S256', $params['code_challenge_method']);
    }

    public function testASignInCreatesAReaderKeyedOnTheStableId(): void
    {
        $response = $this->finish($this->start());

        self::assertSame(303, $response->getStatusCode());
        self::assertStringContainsString(self::SESSION . '=', $response->getHeaderLine('Set-Cookie'));
        self::assertSame(['https://login.networkxxiii.de/oauth2/token'], array_column($this->http->requests, 'url'));
        self::assertSame('network-secret', $this->http->requests[0]['fields']['client_secret'] ?? null, 'sent in the body: client_secret_post');

        $row = $this->pdo->query(
            "SELECT i.subject, u.display_name, u.is_admin FROM user_identity i JOIN app_user u ON u.id = i.user_id WHERE i.provider = 'networkxxiii'",
        );
        self::assertNotFalse($row);
        self::assertSame([['subject' => '6f1c0d52-0b7e-4a39-9d1e-3a2f5c1b7e44', 'display_name' => 'Ada', 'is_admin' => false]], $row->fetchAll());
    }

    public function testYourAccountNamesTheLoginByItsLabel(): void
    {
        $response = $this->finish($this->start());
        preg_match('/' . self::SESSION . '=([^;]+)/', $response->getHeaderLine('Set-Cookie'), $cookie);

        $page = (string) $this->get('/account', [self::SESSION => $cookie[1] ?? ''])->getBody();
        self::assertStringContainsString('NETWORK XXIII <span class="login-id">', $page);
        self::assertStringNotContainsString('Networkxxiii', $page);
    }

    public function testTheIssuerMustMatchExactly(): void
    {
        foreach (['https://login.networkxxiii.de', 'https://evil.example/'] as $issuer) {
            self::assertSame('/login?notice=provider-error', $this->finish($this->start(), ['iss' => $issuer])->getHeaderLine('Location'), $issuer);
        }
        $count = $this->pdo->query('SELECT count(*) FROM user_identity');
        self::assertNotFalse($count);
        self::assertSame(0, (int) $count->fetchColumn());
    }
}
