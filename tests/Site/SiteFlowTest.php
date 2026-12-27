<?php

declare(strict_types=1);

namespace Edict\Tests\Site;

use Edict\Auth\AdminAccount;
use Edict\Auth\SessionStore;
use Edict\Content\Body;
use Edict\Site\Themes;
use Edict\Tests\DbTestCase;
use Psr\Http\Message\ResponseInterface;

final class SiteFlowTest extends DbTestCase
{
    private const SESSION = 'edict_session';

    /** @var array<string, string> */
    private array $admin;
    private string $csrf;

    protected function setUp(): void
    {
        parent::setUp();
        $this->service(AdminAccount::class)->create('sovereign', 'correct horse battery');
        $id = $this->pdo->query('SELECT id FROM app_user WHERE is_admin');
        self::assertNotFalse($id);
        $sessions = $this->service(SessionStore::class);
        $token = $sessions->create((int) $id->fetchColumn(), 365 * 86400);
        $session = $sessions->load($token);
        self::assertNotNull($session);
        $this->admin = [self::SESSION => $token];
        $this->csrf = $session->csrfToken;
    }

    /**
     * @param array<string, string> $fields
     */
    private function saveSite(array $fields): ResponseInterface
    {
        return $this->post('/admin/site', $fields + ['title' => 'My Realm', '_csrf' => $this->csrf], $this->admin);
    }

    private function page(string $slug, string $title, string $lang = 'de', string $kind = 'page'): void
    {
        $this->pdo->prepare(
            "INSERT INTO article (kind, slug, lang, title, body_json, status, published_at, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, 'published', to_timestamp(1), now(), now())",
        )->execute([$kind, $slug, $lang, $title, Body::EMPTY]);
    }

    public function testEveryPublicPageHasTheFrameWithTheDefaultTheme(): void
    {
        $home = (string) $this->get('/')->getBody();

        self::assertStringContainsString('<body class="theme-' . Themes::DEFAULT . '">', $home);
        self::assertStringContainsString('/assets/build/themes/' . Themes::DEFAULT . '.css?v=', $home);
        self::assertStringContainsString('<a class="skip-link" href="#content">', $home);
        self::assertStringContainsString('<p class="site-title"><a href="/">Edict</a></p>', $home);
        self::assertStringContainsString('<nav class="site-nav" aria-label="Main">', $home);
        self::assertStringContainsString('<footer class="site-footer">', $home);
    }

    public function testTheNameMenuAndFooterAreTheSovereigns(): void
    {
        $this->page('impressum', 'Impressum');
        $this->page('datenschutz', 'Datenschutzerklärung');

        $response = $this->saveSite([
            'title' => 'My <Realm>',
            'description' => 'Decrees & musings',
            'menu' => "About | /about\r\nCode | https://github.com/example",
            'footer' => 'Contact | mailto:me@example.org',
            'imprint' => 'impressum',
            'privacy' => 'datenschutz',
        ]);
        self::assertSame(303, $response->getStatusCode(), (string) $response->getBody());

        foreach (['/', '/archive'] as $path) {
            $html = self::tight((string) $this->get($path)->getBody());
            self::assertStringContainsString('<a href="/">My &lt;Realm&gt;</a>', $html, $path);
            self::assertStringContainsString('<p class="site-description">Decrees &amp; musings</p>', $html);
            self::assertStringContainsString('<li><a href="/about">About</a></li><li><a href="https://github.com/example">Code</a></li><li><a href="/archive">Archive</a></li>', $html);
            self::assertStringContainsString('<li><a href="mailto:me@example.org">Contact</a></li><li><a href="/impressum">Impressum</a></li><li><a href="/datenschutz">Datenschutz</a></li>', $html);
        }

        $form = (string) $this->get('/admin/site', $this->admin)->getBody();
        self::assertStringContainsString("About | /about\nCode | https://github.com/example</textarea>", $form);
        self::assertStringContainsString('<option value="impressum" selected>', $form);
    }

    public function testAThemeWithItsOwnMarkNamesTheSiteBesideItInTheHeaderOnly(): void
    {
        self::assertSame(303, $this->saveSite(['title' => 'My Realm'])->getStatusCode());

        $station = (string) $this->get('/?theme=station', $this->admin)->getBody();
        self::assertStringContainsString('<a class="theme-mark" href="https://networkxxiii.de/">', $station);
        self::assertStringContainsString('<p class="site-title"><a href="/">Edict</a></p>', $station);
        self::assertStringContainsString('<meta property="og:site_name" content="My Realm">', $station);
        self::assertStringContainsString('</a> · My Realm · published with', $station);

        $quiet = (string) $this->get('/?theme=quiet', $this->admin)->getBody();
        self::assertStringNotContainsString('theme-mark', $quiet);
        self::assertStringContainsString('<p class="site-title"><a href="/">My Realm</a></p>', $quiet);
    }

    public function testTheLegalPagesMayLiveOnTheMainSite(): void
    {
        $this->page('impressum', 'Impressum');

        $response = $this->saveSite([
            'imprint' => 'impressum',
            'imprint_url' => ' https://network.example/impressum/ ',
            'privacy_url' => 'https://network.example/datenschutz/#dienst-edict',
        ]);
        self::assertSame(303, $response->getStatusCode(), (string) $response->getBody());

        $html = self::tight((string) $this->get('/')->getBody());
        self::assertStringContainsString('<li><a href="https://network.example/impressum/">Impressum</a></li><li><a href="https://network.example/datenschutz/#dienst-edict">Datenschutz</a></li>', $html, 'the address wins over the page');
        self::assertStringContainsString('More in the <a href="https://network.example/datenschutz/#dienst-edict">Datenschutz</a>.', (string) $this->get('/login')->getBody());

        $form = (string) $this->get('/admin/site', $this->admin)->getBody();
        self::assertStringContainsString('value="https://network.example/impressum/"', $form);
        self::assertStringNotContainsString('<option value="impressum" selected>', $form);

        foreach (['http://network.example/impressum/', 'javascript:alert(1)', '//network.example/x', 'https://', 'https://a b'] as $address) {
            self::assertSame(422, $this->saveSite(['imprint_url' => $address])->getStatusCode(), $address);
        }
        self::assertStringContainsString('href="https://network.example/impressum/"', (string) $this->get('/')->getBody(), 'nothing was saved');
    }

    public function testAPageHereNeedsNoAddress(): void
    {
        self::assertStringNotContainsString('More in the', (string) $this->get('/login')->getBody());

        $this->page('datenschutz', 'Datenschutz');
        self::assertSame(303, $this->saveSite(['privacy' => 'datenschutz', 'privacy_url' => ''])->getStatusCode());
        self::assertStringContainsString('More in the <a href="/datenschutz">Datenschutz</a>.', (string) $this->get('/login')->getBody());
    }

    public function testEnglishArticlesLinkTheEnglishVersions(): void
    {
        $this->page('imprint', 'Legal notice', 'en');
        $this->page('ein-beitrag', 'Ein Beitrag', 'de', 'article');
        $this->page('a-post', 'A post', 'en', 'article');

        $response = $this->saveSite([
            'imprint_url' => 'https://network.example/impressum/',
            'imprint_en' => '/imprint',
            'privacy_url' => 'https://network.example/datenschutz/#dienst-edict',
            'privacy_en' => 'https://network.example/privacy/#dienst-edict',
        ]);
        self::assertSame(303, $response->getStatusCode(), (string) $response->getBody());

        $german = '<li><a href="https://network.example/impressum/">Impressum</a></li><li><a href="https://network.example/datenschutz/#dienst-edict">Datenschutz</a></li>';
        $english = '<li><a href="/imprint">Legal notice</a></li><li><a href="https://network.example/privacy/#dienst-edict">Privacy</a></li>';
        foreach (['/a-post' => $english, '/?lang=en' => $english, '/ein-beitrag' => $german, '/' => $german, '/?lang=de' => $german, '/archive' => $german] as $path => $links) {
            self::assertStringContainsString($links, self::tight((string) $this->get($path)->getBody()), $path);
        }
        self::assertStringContainsString('More in the <a href="https://network.example/privacy/#dienst-edict">privacy notice</a>.', (string) $this->get('/login')->getBody());

        $form = (string) $this->get('/admin/site', $this->admin)->getBody();
        self::assertStringContainsString('name="imprint_en" value="/imprint"', $form);
        self::assertStringContainsString('name="privacy_en" value="https://network.example/privacy/#dienst-edict"', $form);

        foreach (['http://network.example/privacy/', '/../etc', 'imprint', 'javascript:alert(1)'] as $value) {
            self::assertSame(422, $this->saveSite(['privacy_en' => $value])->getStatusCode(), $value);
        }
    }

    public function testWithoutAnEnglishVersionEnglishArticlesLinkTheGermanOne(): void
    {
        $this->page('a-post', 'A post', 'en', 'article');
        self::assertSame(303, $this->saveSite(['privacy_url' => 'https://network.example/datenschutz/'])->getStatusCode());

        self::assertStringContainsString('<a href="https://network.example/datenschutz/">Datenschutz</a>', (string) $this->get('/a-post')->getBody());
        self::assertStringContainsString('More in the <a href="https://network.example/datenschutz/">Datenschutz</a>.', (string) $this->get('/login')->getBody());
    }

    public function testTheTermsAreLinkedNextToTheOtherLegalPages(): void
    {
        self::assertStringNotContainsString('By signing in, you accept', (string) $this->get('/login')->getBody());
        $this->page('a-post', 'A post', 'en', 'article');

        $response = $this->saveSite([
            'privacy_url' => 'https://network.example/datenschutz/',
            'terms_url' => 'https://network.example/nutzungsbedingungen/#dienst-edict',
            'terms_en' => 'https://network.example/terms/#dienst-edict',
        ]);
        self::assertSame(303, $response->getStatusCode(), (string) $response->getBody());

        self::assertStringContainsString(
            '<li><a href="https://network.example/datenschutz/">Datenschutz</a></li><li><a href="https://network.example/nutzungsbedingungen/#dienst-edict">Nutzungsbedingungen</a></li>',
            self::tight((string) $this->get('/')->getBody()),
        );
        self::assertStringContainsString('<a href="https://network.example/terms/#dienst-edict">Terms</a>', (string) $this->get('/a-post')->getBody());
        self::assertStringContainsString('By signing in, you accept the <a href="https://network.example/terms/#dienst-edict">terms of use</a>.', (string) $this->get('/login')->getBody());

        $form = (string) $this->get('/admin/site', $this->admin)->getBody();
        self::assertStringContainsString('name="terms_url" type="url" value="https://network.example/nutzungsbedingungen/#dienst-edict"', $form);
        self::assertStringContainsString('name="terms_en" value="https://network.example/terms/#dienst-edict"', $form);

        self::assertSame(422, $this->saveSite(['terms_url' => 'http://network.example/terms/'])->getStatusCode());
        self::assertSame(422, $this->saveSite(['terms_en' => 'javascript:alert(1)'])->getStatusCode());
    }

    /**
     * The markup without the whitespace between tags, which templates are free to change.
     */
    private static function tight(string $html): string
    {
        return (string) preg_replace('~>\s+<~', '><', $html);
    }

    public function testDangerousLinksAreRefusedAndNothingIsSaved(): void
    {
        foreach (['Evil | javascript:alert(1)', 'Evil | //elsewhere.example', 'Missing an address', 'Evil | data:text/html,x'] as $line) {
            $response = $this->saveSite(['menu' => $line]);
            self::assertSame(422, $response->getStatusCode(), $line);
            self::assertStringContainsString('Nothing was saved', (string) $response->getBody());
        }
        self::assertSame(422, $this->saveSite(['title' => ''])->getStatusCode());
        self::assertSame(422, $this->saveSite(['imprint' => '../etc'])->getStatusCode());
        self::assertSame(422, $this->saveSite(['menu' => str_repeat("A | /a\n", 13)])->getStatusCode());

        self::assertStringNotContainsString('javascript:', (string) $this->get('/')->getBody());
        self::assertStringContainsString('>Edict</a>', (string) $this->get('/')->getBody());
    }

    public function testTheThemeIsAppliedForEveryone(): void
    {
        self::assertSame(303, $this->post('/admin/themes', ['theme' => Themes::DEFAULT, '_csrf' => $this->csrf], $this->admin)->getStatusCode());
        self::assertSame(422, $this->post('/admin/themes', ['theme' => 'nonesuch', '_csrf' => $this->csrf], $this->admin)->getStatusCode());

        $picker = (string) $this->get('/admin/themes', $this->admin)->getBody();
        foreach (Themes::ALL as $id => $theme) {
            self::assertStringContainsString('<iframe src="/?theme=' . $id . '"', $picker);
            self::assertStringContainsString($theme['name'], $picker);
        }
    }

    public function testOnlyTheSovereignCanPreviewATheme(): void
    {
        $other = array_key_last(Themes::ALL);
        $this->pdo->exec("INSERT INTO setting (key, value) VALUES ('theme', '\"nonesuch\"')");

        self::assertStringContainsString('theme-' . Themes::DEFAULT . '"', (string) $this->get('/?theme=' . $other)->getBody(), 'an unknown stored theme falls back');
        self::assertStringContainsString('theme-' . $other . '"', (string) $this->get('/?theme=' . $other, $this->admin)->getBody());
        self::assertStringContainsString('theme-' . Themes::DEFAULT . '"', (string) $this->get('/?theme=../../etc', $this->admin)->getBody());

        // The sign-in page too. Signed in, the admin is sent on to the account page, except in a preview.
        $login = $this->get('/login?theme=' . $other, $this->admin);
        self::assertSame(200, $login->getStatusCode());
        self::assertStringContainsString('theme-' . $other . '"', (string) $login->getBody());
        self::assertStringContainsString('<h1>Sign in</h1>', (string) $login->getBody());
        self::assertSame('/account', $this->get('/login', $this->admin)->getHeaderLine('Location'));
        self::assertSame('/account', $this->get('/login?theme=../../etc', $this->admin)->getHeaderLine('Location'), 'an unknown theme is no preview');

        // A page that isn't there is drawn in the preview too, and the preview ends with it.
        $missing = $this->get('/no-such-article?theme=' . $other, $this->admin);
        self::assertSame(404, $missing->getStatusCode());
        self::assertStringContainsString('theme-' . $other . '"', (string) $missing->getBody());
        self::assertStringContainsString('theme-' . Themes::DEFAULT . '"', (string) $this->get('/', $this->admin)->getBody(), 'the next page is back in the applied theme');
    }

    public function testReadersCannotChangeTheSite(): void
    {
        $insert = $this->pdo->query("INSERT INTO app_user (display_name) VALUES ('reader') RETURNING id");
        self::assertNotFalse($insert);
        $sessions = $this->service(SessionStore::class);
        $token = $sessions->create((int) $insert->fetchColumn(), 3600);
        $session = $sessions->load($token);
        self::assertNotNull($session);

        self::assertSame(403, $this->post('/admin/site', ['title' => 'Mine', '_csrf' => $session->csrfToken], [self::SESSION => $token])->getStatusCode());
        self::assertSame(403, $this->post('/admin/themes', ['theme' => Themes::DEFAULT, '_csrf' => $session->csrfToken], [self::SESSION => $token])->getStatusCode());
        self::assertSame(303, $this->get('/admin/themes')->getStatusCode());
        self::assertSame('/account', $this->get('/login?theme=' . array_key_last(Themes::ALL), [self::SESSION => $token])->getHeaderLine('Location'), 'no preview for readers');
    }
}
