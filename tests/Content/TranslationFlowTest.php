<?php

declare(strict_types=1);

namespace Edict\Tests\Content;

use Edict\Auth\AdminAccount;
use Edict\Auth\ApiTokens;
use Edict\Auth\SessionStore;
use Edict\Backup\Export;
use Edict\Backup\Restore;
use Edict\Backup\RestoreRefused;
use Edict\Content\Articles;
use Edict\Content\Authors;
use Edict\Content\Translations;
use Edict\Http\Middleware\RequireApiToken;
use Edict\Tests\DbTestCase;
use Psr\Http\Message\ResponseInterface;
use Slim\Psr7\Factory\StreamFactory;

/**
 * The same article in both languages, each leading to the other.
 */
final class TranslationFlowTest extends DbTestCase
{
    private const SESSION = 'edict_session';

    private int $adminId;
    private string $token;

    protected function setUp(): void
    {
        parent::setUp();
        $this->service(AdminAccount::class)->create('sovereign', 'correct horse battery');
        $stmt = $this->pdo->query('SELECT id FROM app_user WHERE is_admin');
        $id = $stmt === false ? null : $stmt->fetchColumn();
        self::assertIsNumeric($id);
        $this->adminId = (int) $id;
        $this->token = $this->service(ApiTokens::class)->create($this->adminId, 'Test', true, null);
    }

    /**
     * @param array<string, mixed>|null $data
     */
    private function api(string $method, string $path, ?array $data, ?string $token = null): ResponseInterface
    {
        $body = (new StreamFactory())->createStream($data === null ? '' : json_encode($data, JSON_THROW_ON_ERROR));

        return $this->raw($method, '/api/articles' . $path, $body, [], ['Content-Type' => 'application/json', RequireApiToken::HEADER => $token ?? $this->token]);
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

    /**
     * @param array<string, mixed> $more
     */
    private function draft(string $title, string $lang, array $more = []): int
    {
        $created = self::data($this->api('POST', '', ['title' => $title, 'lang' => $lang, 'markdown' => 'Text.', 'tags' => ['Log']] + $more), 201);
        self::assertIsInt($created['id']);

        return $created['id'];
    }

    private function publish(int $id): void
    {
        $version = self::data($this->api('GET', "/$id", null))['version'];
        self::data($this->api('POST', "/$id/publish", ['version' => $version]));
    }

    private function translationOf(int $id): ?int
    {
        return $this->service(Articles::class)->find($id)?->translationId;
    }

    private function page(string $path): string
    {
        $response = $this->get($path);
        self::assertSame(200, $response->getStatusCode(), $path);

        return (string) $response->getBody();
    }

    public function testReadersFindTheOtherLanguageOnceBothArePublic(): void
    {
        $en = $this->draft('How it began', 'en');
        $de = $this->draft('Wie es begann', 'de', ['translation' => $en]);
        $other = $this->draft('Something else', 'en');
        foreach ([$en, $other] as $id) {
            $this->publish($id);
        }

        self::assertSame($de, $this->translationOf($en), 'the other one follows');
        self::assertStringNotContainsString('hreflang', $this->page('/how-it-began'), 'the German one is still a draft');

        $this->publish($de);
        $english = $this->page('/how-it-began');
        self::assertStringContainsString('<a href="/wie-es-begann" hreflang="de" lang="de" rel="alternate">Auf Deutsch lesen</a>', $english);
        $german = $this->page('/wie-es-begann');
        self::assertStringContainsString('<a href="/how-it-began" hreflang="en" lang="en" rel="alternate">Read in English</a>', $german);
        foreach ([$english, $german] as $html) {
            self::assertSame(1, preg_match('~<link rel="alternate" hreflang="en" href="https?://[^"]+/how-it-began">~', $html));
            self::assertSame(1, preg_match('~<link rel="alternate" hreflang="de" href="https?://[^"]+/wie-es-begann">~', $html));
        }

        // It is no other article: not related, not the next one.
        $articles = $this->service(Articles::class);
        $article = $articles->find($en) ?? self::fail();
        self::assertSame([$other], array_map(static fn($a): int => $a->id, $articles->related($article, 3)));
        self::assertSame($other, $articles->neighbours($article)['next']?->id);

        // In the trash it is gone for readers, and comes back with the article.
        $articles->trash($de);
        self::assertStringNotContainsString('hreflang', $this->page('/how-it-began'));
        $articles->restore($de);
        self::assertStringContainsString('hreflang', $this->page('/how-it-began'));
        $articles->trash($de);
        $articles->delete($de);
        self::assertNull($this->translationOf($en));
    }

    public function testTheApiRefusesWhatIsNoTranslation(): void
    {
        $en = $this->draft('One', 'en');
        $de = $this->draft('Eins', 'de', ['translation' => $en]);
        $this->service(Authors::class)->create('Someone', '', true);
        $theirs = $this->service(Authors::class)->findBySlug('someone') ?? self::fail();
        $foreign = self::data($this->api(
            'POST',
            '',
            ['title' => 'Fremd', 'lang' => 'de', 'markdown' => 'x'],
            $this->service(ApiTokens::class)->create($this->adminId, 'Theirs', true, $theirs->id),
        ), 201)['id'];

        $two = $this->draft('Two', 'en');
        foreach ([
            [$en, 'same language'], [$two, 'its own'], [$de, 'already the translation'], [$foreign, 'no such article'], [99999, 'no such article'], ['x', 'the id of'],
        ] as [$value, $message]) {
            $errors = self::data($this->api('PATCH', "/$two", ['translation' => $value]), 422)['errors'];
            self::assertIsArray($errors);
            self::assertIsString($errors['translation']);
            self::assertStringContainsString($message, $errors['translation']);
        }
        self::data($this->api('POST', '', ['title' => 'Three', 'lang' => 'en', 'markdown' => 'x', 'translation' => $en]), 422);
        self::assertSame($de, $this->translationOf($en), 'nothing changed');
        // The language sent along counts.
        self::data($this->api('PATCH', "/$two", ['lang' => 'de', 'translation' => null]));
        self::assertStringContainsString('same language', (string) $this->api('PATCH', "/$two", ['translation' => $de])->getBody());
    }

    public function testChangingOnlyTheTranslationLeavesTheDraftAlone(): void
    {
        $en = $this->draft('One', 'en');
        $this->publish($en);
        $first = $this->draft('Eins', 'de');
        $second = $this->draft('Zwei', 'de');
        $before = self::data($this->api('GET', "/$en", null));

        $after = self::data($this->api('PATCH', "/$en", ['translation' => $first]));
        self::assertSame($first, $after['translation']);
        self::assertSame([$before['version'], false], [$after['version'], $after['unpublished_changes']]);

        self::data($this->api('PATCH', "/$en", ['translation' => $second]));
        self::assertNull($this->translationOf($first), 'the earlier one is let go');
        self::assertSame($en, $this->translationOf($second));

        self::assertNull(self::data($this->api('PATCH', "/$second", ['translation' => null]))['translation']);
        self::assertNull($this->translationOf($en));
    }

    public function testADraftsOnlyTokenCannotChangeWhatReadersSee(): void
    {
        $en = $this->draft('One', 'en');
        $de = $this->draft('Eins', 'de');
        $this->publish($en);
        $drafts = $this->service(ApiTokens::class)->create($this->adminId, 'Drafts', false, null);

        self::data($this->api('PATCH', "/$de", ['translation' => $en], $drafts));
        $this->publish($de);
        self::data($this->api('PATCH', "/$de", ['translation' => null], $drafts), 403);
        self::assertSame($en, $this->translationOf($de));
        self::data($this->api('PATCH', "/$de", ['translation' => $en], $drafts), 200);

        self::data($this->api('PATCH', "/$de", ['translation' => null]));
        self::data($this->api('PATCH', "/$de", ['translation' => $en], $drafts), 403);
        self::assertNull($this->translationOf($de));
    }

    public function testTheEditorOffersAndSetsTranslations(): void
    {
        $en = $this->draft('One', 'en');
        $de = $this->draft('Eins', 'de');
        $zwei = $this->draft('Zwei', 'de');
        $page = $this->service(Articles::class)->createEmpty('page');
        $cookies = [self::SESSION => $this->service(SessionStore::class)->create($this->adminId, SessionStore::ADMIN_TTL)];
        $html = (string) $this->get("/admin/articles/$en", $cookies)->getBody();
        self::assertStringContainsString("<option value=\"$de\" data-lang=\"de\">Eins (not published)</option>", $html);
        self::assertStringNotContainsString("<option value=\"$page\"", $html);
        $session = $this->service(SessionStore::class)->load($cookies[self::SESSION]) ?? self::fail();
        $set = fn(int $id, mixed $value): ResponseInterface => $this->raw('POST', "/admin/articles/$id/translation", (new StreamFactory())->createStream(json_encode(['translation' => $value], JSON_THROW_ON_ERROR)), $cookies, ['Content-Type' => 'application/json', 'X-CSRF-Token' => $session->csrfToken]);

        self::assertSame(200, $set($en, $de)->getStatusCode());
        self::assertSame($en, $this->translationOf($de));
        self::assertSame(409, $set($zwei, $de)->getStatusCode(), 'the same language');
        self::assertSame(409, $set($zwei, $en)->getStatusCode(), 'taken');
        self::assertSame(409, $set($en, $page)->getStatusCode());
        self::assertSame(409, $set($en, 99999)->getStatusCode());
        self::assertSame(400, $set($en, 'x')->getStatusCode());
        self::assertStringContainsString("<option value=\"$de\" data-lang=\"de\" selected>", (string) $this->get("/admin/articles/$en", $cookies)->getBody());
        self::assertStringNotContainsString("<option value=\"$en\"", (string) $this->get("/admin/articles/$zwei", $cookies)->getBody(), 'it has one already');

        self::assertSame(200, $set($de, null)->getStatusCode());
        self::assertNull($this->translationOf($en));
        self::assertFalse($this->service(Translations::class)->link($en, 99999));
    }

    public function testABackupKeepsThePair(): void
    {
        $en = $this->draft('One', 'en');
        $de = $this->draft('Eins', 'de', ['translation' => $en]);
        $json = $this->service(Export::class)->json();
        $this->pdo->exec('TRUNCATE article, tag, media CASCADE');

        $broken = json_decode($json, true);
        self::assertIsArray($broken);
        self::assertIsArray($broken['articles']);
        self::assertIsArray($broken['articles'][0]);
        $broken['articles'][0]['translation'] = null;
        try {
            $this->service(Restore::class)->fromJson(json_encode($broken, JSON_THROW_ON_ERROR));
            self::fail('A one-sided pair must be refused');
        } catch (RestoreRefused $e) {
            self::assertStringContainsString('point back', $e->getMessage());
        }

        $this->service(Restore::class)->fromJson($json);
        self::assertSame([$de, $en], [$this->translationOf($en), $this->translationOf($de)]);
    }
}
