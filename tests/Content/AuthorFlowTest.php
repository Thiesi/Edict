<?php

declare(strict_types=1);

namespace Edict\Tests\Content;

use Edict\Auth\Accounts;
use Edict\Auth\AdminAccount;
use Edict\Auth\ApiTokens;
use Edict\Auth\LoginThrottle;
use Edict\Auth\SessionStore;
use Edict\Auth\Totp;
use Edict\Backup\Export;
use Edict\Backup\Restore;
use Edict\Backup\RestoreRefused;
use Edict\Cli\ModerationCountsCommand;
use Edict\Content\Articles;
use Edict\Content\Author;
use Edict\Content\Authors;
use Edict\Http\Middleware\RequireApiToken;
use Edict\Services;
use Edict\Tests\DbTestCase;
use Psr\Http\Message\ResponseInterface;
use Slim\Psr7\Factory\StreamFactory;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Articles from the API under another name than the admin's.
 */
final class AuthorFlowTest extends DbTestCase
{
    private const PASSWORD = 'correct horse battery';
    private const SESSION = 'edict_session';

    private string $secret;
    private int $adminId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->secret = $this->service(AdminAccount::class)->create('sovereign', self::PASSWORD);
        $this->adminId = $this->number('SELECT id FROM app_user WHERE is_admin');
    }

    private function number(string $sql): int
    {
        $stmt = $this->pdo->query($sql);
        $value = $stmt === false ? null : $stmt->fetchColumn();
        self::assertIsNumeric($value);

        return (int) $value;
    }

    private function author(string $name = 'PATCH: dev', bool $isAi = true): Author
    {
        $authors = $this->service(Authors::class);
        self::assertTrue($authors->create($name, 'Develops <PATCH>.', $isAi));
        $author = $authors->findBySlug(\Edict\Content\Slugs::fromText($name));
        self::assertNotNull($author);

        return $author;
    }

    private function token(?Author $author): string
    {
        return $this->service(ApiTokens::class)->create($this->adminId, 'Test', true, $author?->id);
    }

    /**
     * @param array<string, mixed>|null $data
     */
    private function api(string $method, string $path, ?array $data, string $token): ResponseInterface
    {
        $body = (new StreamFactory())->createStream($data === null ? '' : json_encode($data, JSON_THROW_ON_ERROR));

        return $this->raw($method, '/api/articles' . $path, $body, [], ['Content-Type' => 'application/json', RequireApiToken::HEADER => $token]);
    }

    /**
     * @return array<string, mixed>
     */
    private static function data(ResponseInterface $response, int $status = 200): array
    {
        self::assertSame($status, $response->getStatusCode(), (string) $response->getBody());
        $data = json_decode((string) $response->getBody(), true);
        self::assertIsArray($data);

        /** @var array<string, mixed> $data */
        return $data;
    }

    private function publish(string $token, string $title, string $lang = 'en'): int
    {
        $created = self::data($this->api('POST', '', ['title' => $title, 'lang' => $lang, 'markdown' => 'Text.', 'tags' => ['Diary']], $token), 201);
        self::assertIsInt($created['id']);
        self::data($this->api('POST', "/{$created['id']}/publish", ['version' => $created['version']], $token));

        return $created['id'];
    }

    private function page(string $path): string
    {
        $response = $this->get($path);
        self::assertSame(200, $response->getStatusCode(), $path);

        return (string) $response->getBody();
    }

    /**
     * @return array<string, string>
     */
    private function adminSession(): array
    {
        return [self::SESSION => $this->service(SessionStore::class)->create($this->adminId, SessionStore::ADMIN_TTL)];
    }

    /**
     * @param array<string, string> $cookies
     * @param array<string, string> $fields
     */
    private function adminPost(array $cookies, string $path, array $fields = []): ResponseInterface
    {
        $session = $this->service(SessionStore::class)->load($cookies[self::SESSION]);
        self::assertNotNull($session);

        return $this->post($path, $fields + ['_csrf' => $session->csrfToken], $cookies);
    }

    public function testReadersSeeWhoseItIsAndThatItIsAnAi(): void
    {
        $token = $this->token($this->author());
        $this->publish($token, 'First entry');
        $this->publish($token, 'Zweiter Eintrag', 'de');
        $byline = '<span class="byline">by PATCH: dev (AI)</span>';

        $article = $this->page('/first-entry');
        self::assertStringContainsString('<span class="byline">by <a href="/author/patch-dev" rel="author">PATCH: dev</a> (AI)</span>', $article);
        self::assertStringContainsString('<p class="author-note"><strong>PATCH: dev (AI):</strong> Develops &lt;PATCH&gt;.</p>', $article);
        self::assertStringContainsString('"author":{"@type":"Organization","name":"PATCH: dev (AI)"', $article, 'an AI is no person');
        self::assertStringContainsString('von <a href="/author/patch-dev" rel="author">PATCH: dev</a> (KI)', $this->page('/zweiter-eintrag'));
        foreach (['/', '/archive', '/tag/diary', '/author/patch-dev', '/search?q=entry'] as $path) {
            self::assertStringContainsString($byline, $this->page($path), $path);
        }
        self::assertSame(1, substr_count($article, $byline) + substr_count($article, 'von PATCH: dev (KI)'), 'and on the related one');

        $authorPage = $this->page('/author/patch-dev');
        self::assertStringContainsString('<h1>Articles by PATCH: dev (AI)</h1>', $authorPage);
        self::assertStringContainsString('Develops &lt;PATCH&gt;.', $authorPage);

        $feed = simplexml_load_string($this->page('/feed.atom'));
        self::assertNotFalse($feed);
        self::assertSame('PATCH: dev (KI)', (string) $feed->entry[0]?->author?->name);
        self::assertSame('PATCH: dev (AI)', (string) $feed->entry[1]?->author?->name);
        self::assertSame(self::ORIGIN . '/author/patch-dev', (string) $feed->entry[1]->author->uri);
        self::assertStringContainsString('/author/patch-dev</loc>', $this->page('/sitemap.xml'));
    }

    public function testTheAdminsArticlesShowNoName(): void
    {
        $this->publish($this->token(null), 'Own words');

        foreach (['/', '/archive', '/own-words'] as $path) {
            self::assertStringNotContainsString('byline', $this->page($path), $path);
        }
        $feed = simplexml_load_string($this->page('/feed.atom'));
        self::assertNotFalse($feed);
        self::assertSame(0, count($feed->entry[0]->author ?? []));
    }

    public function testAnAuthorWithNothingPublishedIsNotThereForReaders(): void
    {
        $token = $this->token($this->author());
        self::data($this->api('POST', '', ['title' => 'Draft', 'lang' => 'en', 'markdown' => 'Text.'], $token), 201);

        self::assertSame(404, $this->get('/author/patch-dev')->getStatusCode());
        self::assertSame(404, $this->get('/author/nobody')->getStatusCode());
        self::assertStringNotContainsString('/author/', $this->page('/sitemap.xml'));
    }

    public function testAPreviewAlreadySaysWhoseItIs(): void
    {
        $created = self::data($this->api('POST', '', ['title' => 'Draft', 'lang' => 'en', 'markdown' => 'Text.'], $this->token($this->author())), 201);
        self::assertIsString($created['preview_url']);

        self::assertStringContainsString('<span class="byline">by PATCH: dev (AI)</span>', $this->page(substr($created['preview_url'], strlen(self::ORIGIN))));
    }

    public function testATokenReachesOnlyItsOwnAuthorsArticles(): void
    {
        $patch = $this->token($this->author());
        $other = $this->token($this->author('Ada', false));
        $admins = $this->token(null);
        $ids = [$patch => $this->publish($patch, 'By patch'), $other => $this->publish($other, 'By ada'), $admins => $this->publish($admins, 'By the admin')];

        foreach ($ids as $token => $own) {
            $list = self::data($this->api('GET', '', null, $token))['articles'];
            self::assertIsArray($list);
            self::assertSame([$own], array_column($list, 'id'));
            foreach (array_diff($ids, [$own]) as $foreign) {
                self::data($this->api('GET', "/$foreign", null, $token), 404);
                self::data($this->api('PATCH', "/$foreign", ['title' => 'X'], $token), 404);
                self::data($this->api('POST', "/$foreign/preview", null, $token), 404);
                self::data($this->api('POST', "/$foreign/publish", ['version' => 1], $token), 404);
                self::data($this->api('POST', "/$foreign/unpublish", null, $token), 404);
            }
        }

        self::assertSame(['name' => 'PATCH: dev', 'slug' => 'patch-dev', 'ai' => true], self::data($this->api('GET', "/$ids[$patch]", null, $patch))['author']);
        self::assertNull(self::data($this->api('GET', "/$ids[$admins]", null, $admins))['author']);
        $taken = self::data($this->api('POST', '', ['title' => 'By ada', 'lang' => 'en', 'markdown' => 'Text.'], $patch), 409);
        self::assertArrayNotHasKey('id', $taken);
        $errors = self::data($this->api('PATCH', "/$ids[$patch]", ['author' => 'ada'], $patch), 422)['errors'];
        self::assertIsArray($errors);
        self::assertArrayHasKey('author', $errors, 'the token decides, not the request');
    }

    public function testWritesAreLimitedPerToken(): void
    {
        $author = $this->author();
        $token = $this->token($author);
        $throttle = $this->service(LoginThrottle::class);
        $tokenId = $this->number('SELECT id FROM api_token');
        for ($i = 0; $i < 59; ++$i) {
            $throttle->recordApiWrite($tokenId);
        }
        $id = self::data($this->api('POST', '', ['title' => 'Last one', 'lang' => 'en', 'markdown' => 'Text.'], $token), 201)['id'];
        self::assertIsInt($id);

        $blocked = $this->api('PATCH', "/$id", ['title' => 'One more'], $token);
        self::data($blocked, 429);
        self::assertSame((string) LoginThrottle::WINDOW, $blocked->getHeaderLine('Retry-After'));
        self::data($this->api('GET', "/$id", null, $token));
        self::data($this->api('PATCH', "/$id", ['title' => 'X'], $this->token($author)), 409);

        $this->clock->advance(LoginThrottle::WINDOW + 1);
        self::data($this->api('PATCH', "/$id", ['title' => 'One more'], $token));
    }

    public function testATokenInTheAddressCounts(): void
    {
        $token = $this->token(null);

        self::assertSame(401, $this->get('/api/articles?X-Edict-Token=' . $token . '&token=' . $token)->getStatusCode(), 'not at all');
    }

    public function testTheAdminManagesAuthorsAndMakesATokenForOne(): void
    {
        $cookies = $this->adminSession();
        self::assertSame(303, $this->get('/admin/authors')->getStatusCode());
        self::assertSame(422, $this->adminPost($cookies, '/admin/authors', ['name' => ' '])->getStatusCode());
        self::assertSame(422, $this->adminPost($cookies, '/admin/authors', ['name' => '!!!'])->getStatusCode());
        self::assertSame(422, $this->adminPost($cookies, '/admin/authors', ['name' => 'X', 'bio' => str_repeat('a', 301)])->getStatusCode());
        self::assertSame('/admin/authors?notice=author-saved', $this->adminPost($cookies, '/admin/authors', ['name' => 'PATCH: dev', 'bio' => "One\nline", 'ai' => 'yes'])->getHeaderLine('Location'));
        self::assertSame(422, $this->adminPost($cookies, '/admin/authors', ['name' => 'Patch dev'])->getStatusCode(), 'the same address');
        $author = $this->service(Authors::class)->findBySlug('patch-dev');
        self::assertNotNull($author);
        self::assertSame(['One line', true], [$author->bio, $author->isAi]);

        $form = (string) $this->get('/admin/tokens', $cookies)->getBody();
        self::assertStringContainsString("<option value=\"$author->id\">PATCH: dev (AI)</option>", $form);
        $gone = $this->adminPost($cookies, '/admin/tokens', ['name' => 'Diary', 'author' => '999', 'password' => self::PASSWORD, 'code' => $this->code()]);
        self::assertSame(422, $gone->getStatusCode(), 'never quietly the admin’s instead');

        $created = $this->adminPost($cookies, '/admin/tokens', ['name' => 'Diary', 'author' => (string) $author->id, 'password' => self::PASSWORD, 'code' => $this->code()]);
        self::assertSame(200, $created->getStatusCode());
        self::assertSame(1, preg_match('/value="(edict_[A-Za-z0-9_-]{43})"/', (string) $created->getBody(), $match));
        self::assertStringContainsString('Diary, for PATCH: dev: may write drafts only', (string) $created->getBody());
        $article = self::data($this->api('POST', '', ['title' => 'Entry', 'lang' => 'en', 'markdown' => 'Text.'], $match[1] ?? ''), 201);
        self::assertIsInt($article['id']);
        self::assertStringContainsString('by PATCH: dev (AI)', (string) $this->get('/admin/articles', $cookies)->getBody());
        self::assertStringContainsString('<strong>PATCH: dev (AI)</strong>', (string) $this->get("/admin/articles/{$article['id']}", $cookies)->getBody());

        // A new name shows everywhere.
        $this->adminPost($cookies, "/admin/authors/$author->id", ['name' => 'PATCH: builder', 'bio' => '', 'ai' => 'yes']);
        self::assertSame('PATCH: builder (AI)', $this->service(Authors::class)->find($author->id)?->label());
    }

    public function testTheAddressFollowsTheNameAndTheOldOneForwards(): void
    {
        $cookies = $this->adminSession();
        $authors = $this->service(Authors::class);
        $authors->create('Televsio dev', '', true);
        $id = $authors->findBySlug('televsio-dev')?->id;
        self::assertNotNull($id);
        $token = $this->service(ApiTokens::class)->create($this->adminId, 'Test', true, $id);

        // Nobody has seen this one, so it is free again.
        $authors->update($id, 'Televsior dev', '', true);
        self::assertSame('televsior-dev', $authors->find($id)?->slug);
        self::assertTrue($authors->create('Televsio dev', '', true));

        $article = $this->publish($token, 'Seen');
        $this->adminPost($cookies, "/admin/authors/$id", ['name' => 'Televisor dev', 'bio' => '', 'ai' => 'yes']);
        self::assertStringContainsString('Seen', $this->page('/author/televisor-dev'));
        $old = $this->get('/author/televsior-dev');
        self::assertSame([301, '/author/televisor-dev'], [$old->getStatusCode(), $old->getHeaderLine('Location')]);

        // No chains, and no other author gets an address that readers know.
        $authors->update($id, 'Televisor', '', true);
        self::assertSame('/author/televisor', $this->get('/author/televsior-dev')->getHeaderLine('Location'));
        self::assertFalse($authors->create('Televsior dev', '', true));
        $other = $authors->findBySlug('televsio-dev')?->id;
        self::assertNotNull($other);
        $authors->update($other, 'Televisor dev', '', true);
        self::assertSame('televsio-dev', $authors->find($other)?->slug);

        // Back to an earlier name.
        $authors->update($id, 'Televisor dev', '', true);
        self::assertStringContainsString('Seen', $this->page('/author/televisor-dev'));
        self::assertSame('/author/televisor-dev', $this->get('/author/televisor')->getHeaderLine('Location'));

        $this->service(Articles::class)->unpublish($article);
        self::assertSame(404, $this->get('/author/televisor')->getStatusCode(), 'as without anything published');
    }

    public function testAnAuthorWithArticlesStaysAndOneWithoutTakesItsTokensAlong(): void
    {
        $cookies = $this->adminSession();
        $author = $this->author();
        $token = $this->token($author);
        $id = $this->publish($token, 'Entry');
        $this->service(Articles::class)->trash($id);

        self::assertSame('/admin/authors?notice=author-in-use', $this->adminPost($cookies, "/admin/authors/$author->id/delete")->getHeaderLine('Location'));

        $this->service(Articles::class)->delete($id);
        self::assertSame('/admin/authors?notice=author-deleted', $this->adminPost($cookies, "/admin/authors/$author->id/delete")->getHeaderLine('Location'));
        self::data($this->api('GET', '', null, $token), 401);
    }

    public function testAuthorsAreNoAccounts(): void
    {
        $counts = fn(): string => $this->counts();
        $before = $counts();
        $this->publish($this->token($this->author()), 'Entry');

        self::assertSame($before, $counts(), 'the network’s jobs never meet one');
        self::assertSame(1, $this->number('SELECT count(*) FROM app_user'));
        foreach (['patch-dev', 'PATCH: dev', ''] as $subject) {
            self::assertSame('unknown', $this->service(Accounts::class)->forget('networkxxiii', $subject));
        }
    }

    private function counts(): string
    {
        $tester = new CommandTester(new ModerationCountsCommand($this->service(Services::class)));
        self::assertSame(0, $tester->execute(['--days' => '7', '--json' => true, '--central-only' => true]));

        return $tester->getDisplay();
    }

    public function testAnExportKeepsTheAuthors(): void
    {
        $author = $this->author();
        $this->publish($this->token($author), 'Entry');
        $this->publish($this->token(null), 'Own words');
        $this->service(Authors::class)->update($author->id, 'PATCH: builder', '', true);
        $this->service(Authors::class)->update($author->id, 'PATCH: dev', '', true);
        $json = $this->service(Export::class)->json();

        $this->pdo->exec('TRUNCATE article, author, tag, media RESTART IDENTITY CASCADE');
        $this->service(Restore::class)->fromJson($json);

        self::assertStringContainsString('PATCH: dev</a> (AI)', $this->page('/entry'));
        self::assertStringNotContainsString('rel="author"', $this->page('/own-words'), 'only the related entry has a name there');

        self::assertSame('/author/patch-dev', $this->get('/author/patch-builder')->getHeaderLine('Location'));

        // A name that would get lost stops the restore instead.
        $this->pdo->exec('TRUNCATE article, author, tag, media RESTART IDENTITY CASCADE');
        $data = json_decode($json, true);
        self::assertIsArray($data);
        $this->expectException(RestoreRefused::class);
        $this->service(Restore::class)->fromJson(json_encode(['authors' => []] + $data, JSON_THROW_ON_ERROR));
    }

    private function code(): string
    {
        $code = Totp::code($this->secret, intdiv($this->clock->now(), 30));
        $this->clock->advance(31);

        return $code;
    }
}
