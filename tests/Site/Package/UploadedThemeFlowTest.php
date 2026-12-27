<?php

declare(strict_types=1);

namespace Edict\Tests\Site\Package;

use Edict\Auth\AdminAccount;
use Edict\Auth\SessionStore;
use Edict\Site\Themes;
use Edict\Tests\DbTestCase;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use Psr\Http\Message\ResponseInterface;
use Slim\Psr7\UploadedFile;

#[RequiresPhpExtension('zip')]
final class UploadedThemeFlowTest extends DbTestCase
{
    /** @var array<string, string> */
    private array $admin;
    private string $csrf;
    /** @var list<string> */
    private array $temporary = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->service(AdminAccount::class)->create('sovereign', 'correct horse battery');
        $id = $this->pdo->query('SELECT id FROM app_user WHERE is_admin');
        self::assertNotFalse($id);
        $sessions = $this->service(SessionStore::class);
        $token = $sessions->create((int) $id->fetchColumn(), 3600);
        $session = $sessions->load($token);
        self::assertNotNull($session);
        $this->admin = ['edict_session' => $token];
        $this->csrf = $session->csrfToken;
        $this->pdo->exec("INSERT INTO setting (key, value) VALUES ('title', '\"My Realm\"')");
    }

    protected function tearDown(): void
    {
        array_map(unlink(...), $this->temporary);
        parent::tearDown();
    }

    /**
     * @param array<string, string> $changes
     */
    private function upload(array $changes = [], ?string $csrf = null): ResponseInterface
    {
        $file = $this->temporary[] = (string) tempnam(sys_get_temp_dir(), 'edict-theme-');
        ThemePackageTest::zip($file, $changes + ThemePackageTest::harbour());

        return $this->postFiles('/admin/themes/upload', ['_csrf' => $csrf ?? $this->csrf], ['package' => new UploadedFile($file, 'harbour.zip', 'application/zip', (int) filesize($file))], $this->admin);
    }

    private function page(string $path, bool $admin = false): string
    {
        return (string) $this->get($path, $admin ? $this->admin : [])->getBody();
    }

    private function stylesheet(string $html): string
    {
        if (preg_match('~href="(/themes/harbour/[0-9a-f]{16}/theme\.css)"~', $html, $match) !== 1) {
            self::fail('The page has no uploaded stylesheet.');
        }

        return $match[1];
    }

    public function testAnUploadedThemeIsPreviewedUsedAndRemoved(): void
    {
        $response = $this->upload();
        self::assertSame(303, $response->getStatusCode(), (string) $response->getBody());
        $picker = $this->page('/admin/themes', true);
        self::assertStringContainsString('<iframe src="/?theme=harbour"', $picker);
        self::assertStringContainsString('Uploaded, version 2026.12.1', $picker);
        self::assertStringContainsString('Remove Harbour', $picker);

        self::assertStringContainsString('class="theme-' . Themes::DEFAULT . '"', $this->page('/?theme=harbour'), 'readers see nothing of it yet');
        self::assertStringContainsString('class="theme-harbour"', $this->page('/login?theme=harbour', true));
        self::assertStringContainsString('class="theme-harbour"', $this->page('/no-such-page?theme=harbour', true));

        self::assertSame(303, $this->post('/admin/themes', ['theme' => 'harbour', '_csrf' => $this->csrf], $this->admin)->getStatusCode());
        $home = $this->page('/');
        self::assertStringContainsString('class="theme-harbour"', $home);
        self::assertStringNotContainsString('/assets/build/themes/', $home);
        self::assertStringContainsString('Readers now see Harbour', $this->page('/admin/themes?applied=1', true));

        // The mark links where it belongs, the word beside it leads home, and the title stays everywhere else.
        self::assertStringContainsString('<a class="theme-mark" href="https://harbour.example/"><img src="/themes/harbour/', $home);
        self::assertStringContainsString('<p class="site-title"><a href="/">The Log</a></p>', $home);
        self::assertStringContainsString('<meta property="og:site_name" content="My Realm">', $home);
        self::assertStringContainsString('</a> · My Realm · published with', $home);
        self::assertStringNotContainsString('theme-mark', $this->page('/?theme=quiet', true));

        $refused = $this->post('/admin/themes/remove', ['theme' => 'harbour', '_csrf' => $this->csrf], $this->admin);
        self::assertSame(422, $refused->getStatusCode(), 'not while readers see it');
        self::assertStringContainsString('in use', (string) $refused->getBody());

        $css = $this->stylesheet($home);
        $this->post('/admin/themes', ['theme' => 'quiet', '_csrf' => $this->csrf], $this->admin);
        self::assertSame(303, $this->post('/admin/themes/remove', ['theme' => 'harbour', '_csrf' => $this->csrf], $this->admin)->getStatusCode());
        self::assertStringNotContainsString('Harbour', $this->page('/admin/themes', true));
        self::assertSame(404, $this->get($css)->getStatusCode());
    }

    public function testItsFilesAreServedForGoodAndHarmless(): void
    {
        $this->upload();
        $css = $this->stylesheet($this->page('/?theme=harbour', true));

        $response = $this->get($css);
        self::assertSame(ThemePackageTest::harbour()['theme.css'], (string) $response->getBody());
        self::assertSame('text/css; charset=utf-8', $response->getHeaderLine('Content-Type'));
        self::assertSame('public, max-age=31536000, immutable', $response->getHeaderLine('Cache-Control'));

        $mark = $this->get(str_replace('theme.css', 'mark.svg', $css));
        self::assertSame(ThemePackageTest::harbour()['mark.svg'], (string) $mark->getBody());
        self::assertSame('image/svg+xml', $mark->getHeaderLine('Content-Type'));
        self::assertSame("default-src 'none'; style-src 'unsafe-inline'; sandbox", $mark->getHeaderLine('Content-Security-Policy'));
        self::assertSame('nosniff', $mark->getHeaderLine('X-Content-Type-Options'));

        foreach (['theme.json', 'none.css', '../theme.css', 'fonts/'] as $path) {
            self::assertSame(404, $this->get(str_replace('theme.css', $path, $css))->getStatusCode(), $path);
        }
        self::assertSame(404, $this->get('/themes/harbour/0000000000000000/theme.css')->getStatusCode());
        self::assertSame(404, $this->get('/themes/quiet/0000000000000000/theme.css')->getStatusCode());
    }

    public function testANewVersionTakesTheOldOnesPlace(): void
    {
        $this->upload();
        $this->post('/admin/themes', ['theme' => 'harbour', '_csrf' => $this->csrf], $this->admin);
        $this->pdo->exec("INSERT INTO setting (key, value) VALUES ('accent', '\"#336699\"')");
        $before = $this->page('/');

        self::assertSame(303, $this->upload(['theme.css' => ':root { --bg: #ffffff; }'])->getStatusCode());
        $after = $this->page('/');
        self::assertNotSame($this->stylesheet($before), $this->stylesheet($after));
        self::assertSame(404, $this->get($this->stylesheet($before))->getStatusCode());
        self::assertSame(1, substr_count($this->page('/admin/themes', true), '<iframe src="/?theme=harbour"'));

        // The admin's accent is fitted to the new background, under a new address.
        $accent = static fn(string $html): string => preg_match('~/accent\.css\?theme=harbour&amp;v=[0-9a-f]{12}~', $html, $match) === 1 ? $match[0] : '';
        self::assertNotSame('', $accent($before));
        self::assertNotSame($accent($before), $accent($after));
        self::assertStringContainsString('--accent: #336699', (string) $this->get('/accent.css?theme=harbour')->getBody());
    }

    public function testABadPackageChangesNothingAndSaysWhy(): void
    {
        $this->upload();
        $response = $this->upload(['theme.css' => '@import "https://example.org/<b>x</b>.css"; a { background: url(<b>x</b>) }']);

        self::assertSame(422, $response->getStatusCode());
        $page = (string) $response->getBody();
        self::assertStringContainsString('Nothing was changed', $page);
        self::assertStringContainsString('@import', $page);
        self::assertStringContainsString('&lt;b&gt;x&lt;/b&gt;', $page);
        self::assertStringNotContainsString('<b>x</b>', $page);
        self::assertStringContainsString('#102030', (string) $this->get($this->stylesheet($this->page('/?theme=harbour', true)))->getBody());

        self::assertSame(422, $this->postFiles('/admin/themes/upload', ['_csrf' => $this->csrf], [], $this->admin)->getStatusCode(), 'no file');
        self::assertSame(422, $this->upload(['theme.json' => str_replace('"harbour"', '"decree"', ThemePackageTest::harbour()['theme.json'])])->getStatusCode(), 'one of Edict’s own');
    }

    public function testOnlyTheSovereignUploads(): void
    {
        self::assertSame(403, $this->upload(csrf: 'wrong')->getStatusCode());
        $this->admin = [];
        self::assertContains($this->upload()->getStatusCode(), [303, 403]);
        $stored = $this->pdo->query('SELECT id FROM theme_package');
        self::assertNotFalse($stored);
        self::assertSame([], $stored->fetchAll());
    }

    public function testThereIsRoomForFive(): void
    {
        foreach (['a1', 'a2', 'a3', 'a4', 'a5'] as $id) {
            self::assertSame(303, $this->upload(['theme.json' => str_replace('"harbour"', "\"$id\"", ThemePackageTest::harbour()['theme.json'])])->getStatusCode());
        }
        self::assertSame(422, $this->upload()->getStatusCode());
        self::assertSame(303, $this->upload(['theme.json' => str_replace('"harbour"', '"a5"', ThemePackageTest::harbour()['theme.json'])])->getStatusCode(), 'replacing one is always possible');
    }
}
