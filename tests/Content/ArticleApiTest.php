<?php

declare(strict_types=1);

namespace Edict\Tests\Content;

use Edict\Auth\AdminAccount;
use Edict\Auth\ApiTokens;
use Edict\Auth\LoginThrottle;
use Edict\Auth\SessionStore;
use Edict\Auth\Totp;
use Edict\Content\ArticleInput;
use Edict\Content\Articles;
use Edict\Content\Body;
use Edict\Http\Middleware\RequireApiToken;
use Edict\Tests\DbTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Http\Message\ResponseInterface;
use Slim\Psr7\Factory\StreamFactory;

final class ArticleApiTest extends DbTestCase
{
    private const PASSWORD = 'correct horse battery';
    private const SESSION = 'edict_session';
    private const ARTICLE = ['title' => 'Grüße aus dem Netz', 'lang' => 'de', 'markdown' => "Hallo **Welt**.\n\n## Mehr", 'teaser' => 'Kurz.', 'tags' => ['Netz', 'Über uns']];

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

    private function token(bool $mayPublish = true): string
    {
        return $this->service(ApiTokens::class)->create($this->adminId, 'Test', $mayPublish);
    }

    /**
     * @param array<string, mixed>|null $data
     * @param array<string, string> $cookies
     */
    private function api(string $method, string $path, ?array $data, string $token, array $cookies = []): ResponseInterface
    {
        $body = (new StreamFactory())->createStream($data === null ? '' : json_encode($data, JSON_THROW_ON_ERROR));

        return $this->raw($method, '/api/articles' . $path, $body, $cookies, ['Content-Type' => 'application/json', RequireApiToken::HEADER => $token]);
    }

    /**
     * @return array<string, mixed>
     */
    private static function data(ResponseInterface $response, int $status = 200): array
    {
        self::assertSame($status, $response->getStatusCode(), (string) $response->getBody());
        self::assertSame('application/json', $response->getHeaderLine('Content-Type'));
        $data = json_decode((string) $response->getBody(), true);
        self::assertIsArray($data);

        /** @var array<string, mixed> $data */
        return $data;
    }

    /**
     * @param array<string, mixed> $data
     */
    private static function id(array $data): int
    {
        self::assertIsInt($data['id']);

        return $data['id'];
    }

    /**
     * @param array<string, mixed> $data
     */
    private static function text(array $data, string $field): string
    {
        self::assertIsString($data[$field] ?? null);

        return $data[$field];
    }

    private function asAdminInTheEditor(int $id, string $bodyJson): void
    {
        $articles = $this->service(Articles::class);
        $article = $articles->find($id);
        self::assertNotNull($article);
        $input = $article->input();
        $changed = new ArticleInput($input->title, $input->slug, $input->lang, $input->teaser, $bodyJson, $input->tags);
        self::assertNotNull($articles->saveDraft($id, $article->draftVersion, 'browser-tab', $changed->toJson()));
    }

    public function testADraftIsWrittenPreviewedAndPublished(): void
    {
        $token = $this->token();
        $created = self::data($this->api('POST', '', self::ARTICLE, $token), 201);

        $id = self::id($created);
        self::assertSame('draft', $created['status']);
        self::assertSame('gruesse-aus-dem-netz', $created['slug']);
        self::assertSame(['Netz', 'Über uns'], $created['tags']);
        self::assertNull($created['url']);
        self::assertSame(404, $this->get('/gruesse-aus-dem-netz')->getStatusCode(), 'a draft is for nobody yet');
        self::assertStringNotContainsString('Grüße', (string) $this->get('/feed.atom')->getBody());

        $preview = $this->get(substr(self::text($created, 'preview_url'), strlen(self::ORIGIN)));
        self::assertSame(200, $preview->getStatusCode());
        self::assertStringContainsString('<p>Hallo <strong>Welt</strong>.</p>', (string) $preview->getBody());

        $published = self::data($this->api('POST', "/$id/publish", ['version' => $created['version']], $token));
        self::assertSame('published', $published['status']);
        self::assertSame(self::ORIGIN . '/gruesse-aus-dem-netz', $published['url']);
        self::assertStringContainsString('<h2>Mehr</h2>', (string) $this->get('/gruesse-aus-dem-netz')->getBody());
        self::assertStringContainsString('Grüße', (string) $this->get('/feed.atom')->getBody());

        // The answer got lost, and the request came again.
        $again = self::data($this->api('POST', "/$id/publish", ['version' => $created['version']], $token));
        self::assertSame($published, $again);

        $unpublished = self::data($this->api('POST', "/$id/unpublish", null, $token));
        self::assertSame('unpublished', $unpublished['status']);
        self::assertSame(404, $this->get('/gruesse-aus-dem-netz')->getStatusCode());
    }

    public function testCreatingTwiceMakesOneArticle(): void
    {
        $token = $this->token();
        $id = self::id(self::data($this->api('POST', '', self::ARTICLE, $token), 201));

        $again = self::data($this->api('POST', '', self::ARTICLE, $token), 409);

        self::assertSame($id, $again['id'], 'says which one it is');
        self::assertSame(1, $this->number('SELECT count(*) FROM article'));
    }

    public function testAnUpdateChangesOnlyWhatIsSent(): void
    {
        $token = $this->token();
        $created = self::data($this->api('POST', '', self::ARTICLE, $token), 201);
        $id = self::id($created);

        $updated = self::data($this->api('PATCH', "/$id", ['teaser' => 'Neu.'], $token));
        self::assertSame('Neu.', $updated['teaser']);
        self::assertSame($created['title'], $updated['title']);
        self::assertEquals($created['body'], $updated['body']);
        self::assertEquals($updated['body'], self::data($this->api('GET', "/$id", null, $token))['body']);

        // The preview link from the start shows the new text.
        self::data($this->api('PATCH', "/$id", ['markdown' => 'Ganz neu.'], $token));
        self::assertStringContainsString('Ganz neu.', (string) $this->get(substr(self::text($created, 'preview_url'), strlen(self::ORIGIN)))->getBody());
    }

    public function testAPublishedArticleChangesOnlyWhenPublishedAgain(): void
    {
        $token = $this->token();
        $created = self::data($this->api('POST', '', self::ARTICLE, $token), 201);
        $id = self::id($created);
        $published = self::data($this->api('POST', "/$id/publish", ['version' => $created['version']], $token));

        $updated = self::data($this->api('PATCH', "/$id", ['markdown' => 'Zweite Fassung.', 'version' => $published['version']], $token));
        self::assertTrue($updated['unpublished_changes']);
        self::assertStringNotContainsString('Zweite Fassung.', (string) $this->get('/gruesse-aus-dem-netz')->getBody());

        self::data($this->api('POST', "/$id/publish", ['version' => $published['version']], $token), 409);
        self::data($this->api('POST', "/$id/publish", ['version' => $updated['version']], $token));
        self::assertStringContainsString('Zweite Fassung.', (string) $this->get('/gruesse-aus-dem-netz')->getBody());
    }

    public function testTheAdminsChangesAreNeverOverwrittenUnseen(): void
    {
        $token = $this->token();
        $created = self::data($this->api('POST', '', self::ARTICLE, $token), 201);
        $id = self::id($created);
        $this->asAdminInTheEditor($id, '{"type":"doc","content":[{"type":"paragraph","content":[{"type":"text","text":"Vom Admin."}]}]}');

        self::data($this->api('PATCH', "/$id", ['markdown' => 'Überschrieben'], $token), 409);
        self::data($this->api('PATCH', "/$id", ['markdown' => 'Überschrieben', 'version' => $created['version']], $token), 409);
        self::data($this->api('POST', "/$id/publish", ['version' => $created['version']], $token), 409);

        $seen = self::data($this->api('GET', "/$id", null, $token));
        self::assertStringContainsString('Vom Admin.', json_encode($seen['body'], JSON_THROW_ON_ERROR));
        self::data($this->api('PATCH', "/$id", ['teaser' => 'Gelesen.', 'version' => $seen['version']], $token));
    }

    public function testMarkdownDoesNotReplaceATextWithImages(): void
    {
        $token = $this->token();
        $id = self::id(self::data($this->api('POST', '', self::ARTICLE, $token), 201));
        $this->asAdminInTheEditor($id, '{"type":"doc","content":[{"type":"image","attrs":{"mediaId":5,"alt":"","caption":""}}]}');
        $version = self::data($this->api('GET', "/$id", null, $token))['version'];

        self::data($this->api('PATCH', "/$id", ['markdown' => 'Ohne Bild', 'version' => $version], $token), 409);
        $updated = self::data($this->api('PATCH', "/$id", ['title' => 'Mit Bild', 'version' => $version], $token));
        self::assertSame([5], Body::mediaIds(Body::clean($updated['body'])));
    }

    public function testOnlyArticlesMadeThroughTheApiAreThere(): void
    {
        $token = $this->token();
        $articles = $this->service(Articles::class);
        $own = $articles->createEmpty('article');
        $page = $articles->createEmpty('page');
        $made = self::id(self::data($this->api('POST', '', self::ARTICLE, $token), 201));

        $list = self::data($this->api('GET', '', null, $token))['articles'];
        self::assertIsArray($list);
        self::assertSame([$made], array_column($list, 'id'));
        foreach ([$own, $page, 999_999] as $id) {
            self::data($this->api('GET', "/$id", null, $token), 404);
            self::data($this->api('PATCH', "/$id", ['title' => 'X'], $token), 404);
            self::data($this->api('POST', "/$id/preview", null, $token), 404);
            self::data($this->api('POST', "/$id/publish", ['version' => 0], $token), 404);
            self::data($this->api('POST', "/$id/unpublish", null, $token), 404);
        }
    }

    public function testItLeavesTheEditorsDefaultLanguageAlone(): void
    {
        $articles = $this->service(Articles::class);
        self::data($this->api('POST', '', ['lang' => 'en'] + self::ARTICLE, $this->token()), 201);

        self::assertSame('de', $articles->find($articles->createEmpty('article'))?->input()->lang);
    }

    public function testADraftTokenCannotPublish(): void
    {
        $token = $this->token(mayPublish: false);
        $created = self::data($this->api('POST', '', self::ARTICLE, $token), 201);
        $id = self::id($created);

        self::data($this->api('POST', "/$id/publish", ['version' => $created['version']], $token), 403);
        self::data($this->api('POST', "/$id/unpublish", null, $token), 403);
        self::assertSame(404, $this->get('/gruesse-aus-dem-netz')->getStatusCode());
        self::data($this->api('POST', "/$id/preview", null, $token));
    }

    public function testAScheduleAndTheTrashAreTheAdmins(): void
    {
        $token = $this->token();
        $id = self::id(self::data($this->api('POST', '', self::ARTICLE, $token), 201));
        $articles = $this->service(Articles::class);
        $article = $articles->find($id);
        self::assertNotNull($article);
        $articles->publish($article, $article->input(), $this->clock->now() + 3600);

        $scheduled = self::data($this->api('GET', "/$id", null, $token));
        self::assertSame('scheduled', $scheduled['status']);
        self::assertNull($scheduled['url']);
        self::data($this->api('POST', "/$id/publish", ['version' => $scheduled['version']], $token), 409);

        $articles->trash($id);
        self::data($this->api('PATCH', "/$id", ['title' => 'X'], $token), 409);
        self::data($this->api('POST', "/$id/preview", null, $token), 409);
        self::assertSame([], self::data($this->api('GET', '', null, $token))['articles']);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}> changes to a good article, and the field at fault
     */
    public static function badFields(): iterable
    {
        yield 'unknown field' => [['category' => 'News'], 'category'];
        yield 'no title' => [['title' => ' '], 'title'];
        yield 'title of symbols, no slug' => [['title' => '!!!'], 'slug'];
        yield 'title as a number' => [['title' => 5], 'title'];
        yield 'language' => [['lang' => 'fr'], 'lang'];
        yield 'slug' => [['slug' => 'Not OK'], 'slug'];
        yield 'reserved slug' => [['slug' => 'api'], 'slug'];
        yield 'empty text' => [['markdown' => "\n"], 'markdown'];
        yield 'image' => [['markdown' => '![a](/b.png)'], 'markdown'];
        yield 'tags as text' => [['tags' => 'a, b'], 'tags'];
        yield 'tag with a comma' => [['tags' => ['a, b']], 'tags'];
        yield 'version when creating' => [['version' => 1], 'version'];
    }

    /**
     * @param array<string, mixed> $changes
     */
    #[DataProvider('badFields')]
    public function testABadFieldIsNamedAndNothingIsStored(array $changes, string $field): void
    {
        $errors = self::data($this->api('POST', '', $changes + self::ARTICLE, $this->token()), 422)['errors'];

        self::assertIsArray($errors);
        self::assertSame([$field], array_keys($errors));
        self::assertSame(0, $this->number('SELECT count(*) FROM article'));
    }

    public function testMissingFieldsAndOtherFormats(): void
    {
        $token = $this->token();
        $errors = self::data($this->api('POST', '', ['teaser' => 'x'], $token), 422)['errors'];
        self::assertIsArray($errors);
        self::assertSame(['title', 'markdown', 'lang'], array_keys($errors));

        $headers = [RequireApiToken::HEADER => $token];
        self::data($this->post('/api/articles', self::ARTICLE, [], $headers), 400);
        self::data($this->raw('POST', '/api/articles', (new StreamFactory())->createStream('{broken'), [], $headers + ['Content-Type' => 'application/json']), 400);
        self::data($this->raw('POST', '/api/articles', (new StreamFactory())->createStream('[1]'), [], $headers + ['Content-Type' => 'application/json']), 400);
    }

    public function testAnAddressInUseIsRefused(): void
    {
        $token = $this->token();
        self::data($this->api('POST', '', ['slug' => 'eins'] + self::ARTICLE, $token), 201);
        $two = self::id(self::data($this->api('POST', '', ['slug' => 'zwei'] + self::ARTICLE, $token), 201));
        // A page takes its address when it is published.
        $articles = $this->service(Articles::class);
        $page = $articles->find($articles->createPageFrom('Impressum', 'impressum', Body::clean(null)));
        self::assertNotNull($page);
        $articles->publish($page, $page->input());

        $errors = self::data($this->api('PATCH', "/$two", ['slug' => 'eins'], $token), 422)['errors'];
        self::assertIsArray($errors);
        self::assertArrayHasKey('slug', $errors);
        $taken = self::data($this->api('POST', '', ['slug' => 'impressum'] + self::ARTICLE, $token), 409);
        self::assertArrayNotHasKey('id', $taken, 'a page isn’t the API’s to know about');

        // An address a draft was moved to counts too, before it is published.
        self::data($this->api('PATCH', "/$two", ['slug' => 'drei'], $token));
        self::assertSame($two, self::data($this->api('POST', '', ['slug' => 'drei'] + self::ARTICLE, $token), 409)['id']);
    }

    public function testOnlyAWorkingTokenOpensTheApi(): void
    {
        self::data($this->api('GET', '', null, ''), 401);
        self::data($this->api('GET', '', null, 'edict_wrong'), 401);

        $token = $this->token();
        self::data($this->api('GET', '', null, $token));
        self::assertSame(0, $this->number("SELECT count(*) FROM api_token WHERE token_hash = '$token'"), 'never stored as it is');
        self::assertSame(1, $this->number('SELECT count(*) FROM api_token WHERE last_used_at IS NOT NULL'));

        $this->clock->advance(ApiTokens::DAYS * 86400);
        self::data($this->api('GET', '', null, $token), 401);
    }

    public function testGuessingIsThrottled(): void
    {
        $token = $this->token();
        for ($i = 0; $i < 20; ++$i) {
            self::data($this->api('GET', '', null, "edict_$i"), 401);
        }
        $blocked = $this->api('GET', '', null, $token);
        self::data($blocked, 429);
        self::assertSame((string) LoginThrottle::WINDOW, $blocked->getHeaderLine('Retry-After'));
        self::assertFalse($this->service(LoginThrottle::class)->isBlocked('203.0.113.7', 'sovereign'), 'signing in still works');
    }

    public function testASessionIsNoTokenAndATokenIsNoSession(): void
    {
        $cookies = $this->adminSession();
        self::data($this->api('GET', '', null, '', $cookies), 401);

        self::assertSame(303, $this->get('/admin', [], [RequireApiToken::HEADER => $this->token()])->getStatusCode());
    }

    public function testTheAdminCreatesAndRevokesAToken(): void
    {
        $cookies = $this->adminSession();
        $csrf = $this->csrf($cookies);
        self::assertSame(303, $this->get('/admin/tokens')->getStatusCode());
        self::assertSame(403, $this->post('/admin/tokens', ['name' => 'She-Ra'], $cookies)->getStatusCode());

        $form = ['_csrf' => $csrf, 'name' => 'She-Ra', 'password' => self::PASSWORD];
        self::assertSame(422, $this->post('/admin/tokens', ['name' => ''] + $form + ['code' => $this->code()], $cookies)->getStatusCode());
        self::assertSame(422, $this->post('/admin/tokens', $form + ['code' => ''], $cookies)->getStatusCode());
        self::assertSame(422, $this->post('/admin/tokens', ['password' => 'wrong'] + $form + ['code' => $this->code()], $cookies)->getStatusCode());
        self::assertSame(0, $this->number('SELECT count(*) FROM api_token'));

        $created = $this->post('/admin/tokens', $form + ['code' => $this->code()], $cookies);
        self::assertSame(200, $created->getStatusCode());
        self::assertSame('no-store', $created->getHeaderLine('Cache-Control'));
        self::assertSame(1, preg_match('/value="(edict_[A-Za-z0-9_-]{43})"/', (string) $created->getBody(), $match));
        $token = $match[1] ?? '';

        $article = self::data($this->api('POST', '', self::ARTICLE, $token), 201);
        self::data($this->api('POST', '/' . self::id($article) . '/publish', ['version' => $article['version']], $token), 403);
        $page = (string) $this->get('/admin/tokens', $cookies)->getBody();
        self::assertStringContainsString('She-Ra: may write drafts only', $page);
        self::assertStringNotContainsString($token, $page, 'shown only once');
        self::assertSame(1, $this->number("SELECT count(*) FROM job WHERE type = 'security-notice' AND payload::text LIKE '%She-Ra%'"));

        $id = $this->number('SELECT id FROM api_token');
        self::assertSame('/admin/tokens?notice=token-revoked', $this->post("/admin/tokens/$id/revoke", ['_csrf' => $csrf], $cookies)->getHeaderLine('Location'));
        self::data($this->api('GET', '', null, $token), 401);
    }

    public function testAnAdminResetRemovesTheTokens(): void
    {
        $token = $this->token();
        $this->service(AdminAccount::class)->reset('another horse battery');

        self::data($this->api('GET', '', null, $token), 401);
    }

    private function code(): string
    {
        return Totp::code($this->secret, intdiv($this->clock->now(), 30));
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
     */
    private function csrf(array $cookies): string
    {
        $session = $this->service(SessionStore::class)->load($cookies[self::SESSION]);
        self::assertNotNull($session);

        return $session->csrfToken;
    }
}
