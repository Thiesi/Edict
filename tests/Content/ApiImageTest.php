<?php

declare(strict_types=1);

namespace Edict\Tests\Content;

use Edict\Auth\AdminAccount;
use Edict\Auth\ApiTokens;
use Edict\Auth\LoginThrottle;
use Edict\Content\ArticleInput;
use Edict\Content\Articles;
use Edict\Content\Body;
use Edict\Content\BodyRenderer;
use Edict\Http\Middleware\RequireApiToken;
use Edict\Media\ApiImages;
use Edict\Media\MediaInventory;
use Edict\Media\MediaLibrary;
use Edict\Media\MediaStore;
use Edict\Tests\DbTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Http\Message\ResponseInterface;
use Slim\Psr7\Factory\StreamFactory;

/**
 * Images for articles written through the API.
 */
final class ApiImageTest extends DbTestCase
{
    private const PNG = "\x89PNG\r\n\x1A\n";

    private string $dataDir;
    private int $adminId;
    private string $token;

    protected function setUp(): void
    {
        $this->dataDir = sys_get_temp_dir() . '/edict-api-image-test-' . bin2hex(random_bytes(6));
        mkdir($this->dataDir);
        parent::setUp();
        $this->service(AdminAccount::class)->create('sovereign', 'correct horse battery');
        $this->adminId = $this->number('SELECT id FROM app_user WHERE is_admin');
        $this->token = $this->token();
    }

    protected function tearDown(): void
    {
        MediaStore::remove($this->dataDir);
        parent::tearDown();
    }

    protected function extraEnv(): array
    {
        return ['DATA_DIR' => $this->dataDir, 'MEDIA_MIN_FREE_BYTES' => '0'];
    }

    private function number(string $sql): int
    {
        $stmt = $this->pdo->query($sql);
        $value = $stmt === false ? null : $stmt->fetchColumn();
        self::assertIsNumeric($value);

        return (int) $value;
    }

    private function token(?string $author = null): string
    {
        $authorId = null;
        if ($author !== null) {
            $stmt = $this->pdo->prepare('INSERT INTO author (slug, name, is_ai, created_at) VALUES (?, ?, true, now()) RETURNING id');
            $stmt->execute([$author, $author]);
            $authorId = $stmt->fetchColumn();
            self::assertIsInt($authorId);
        }

        return $this->service(ApiTokens::class)->create($this->adminId, 'Test', false, $authorId);
    }

    /**
     * @param array<string, string> $headers
     */
    private function upload(string $bytes, ?string $token = null, string $query = '?name=shot.png', array $headers = []): ResponseInterface
    {
        return $this->raw('PUT', '/api/images' . $query, (new StreamFactory())->createStream($bytes), [], $headers + [RequireApiToken::HEADER => $token ?? $this->token]);
    }

    /**
     * @param array<string, mixed>|null $data
     */
    private function api(string $method, string $path, ?array $data = null, ?string $token = null): ResponseInterface
    {
        $body = (new StreamFactory())->createStream($data === null ? '' : json_encode($data, JSON_THROW_ON_ERROR));

        return $this->raw($method, '/api' . $path, $body, [], ['Content-Type' => 'application/json', RequireApiToken::HEADER => $token ?? $this->token]);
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
    private static function error(array $data): string
    {
        $errors = $data['errors'] ?? null;
        $error = is_array($errors) ? ($errors['markdown'] ?? null) : ($data['error'] ?? null);
        self::assertIsString($error);

        return $error;
    }

    /**
     * @return array<string, mixed>
     */
    private function draft(string $markdown, int $status = 201, ?string $token = null): array
    {
        return self::data($this->api('POST', '/articles', ['title' => 'Logbuch', 'lang' => 'de', 'markdown' => $markdown], $token), $status);
    }

    private function fromTheEditor(string $bytes, string $name = 'private.png'): int
    {
        $stream = fopen('php://temp', 'w+b');
        self::assertNotFalse($stream);
        fwrite($stream, $bytes);
        rewind($stream);

        return self::id($this->service(MediaLibrary::class)->importStream($name, strlen($bytes), $stream));
    }

    public function testAnImageIsUploadedAndShown(): void
    {
        $image = self::data($this->upload(self::PNG . 'one'), 201);
        $id = self::id($image);
        self::assertSame(['id' => $id, 'status' => 'processing', 'error' => null, 'width' => null, 'height' => null], $image);
        self::assertSame('shot.png', $this->service(MediaLibrary::class)->find($id)['name'] ?? null);
        self::assertSame($image, self::data($this->api('GET', "/images/$id")));

        $markdown = "Vorher.\n\n![Der Startbildschirm](image:$id \"Version 1\")\n\nNachher.";
        $article = $this->draft($markdown);

        self::assertSame($markdown, $article['markdown']);
        self::assertSame([['type' => 'image', 'id' => $id, 'alt' => 'Der Startbildschirm']], Body::media(Body::clean($article['body'])));

        // The same file again is the same image, so a repeated request does no harm.
        self::assertSame($id, self::id(self::data($this->upload(self::PNG . 'one'), 201)));
        self::assertSame(1, $this->number('SELECT count(*) FROM media'));
    }

    public function testTheContentTypeDoesNotMatter(): void
    {
        // What curl and Python send by default, and what else is read before the upload gets it.
        foreach (['application/x-www-form-urlencoded', 'application/json', 'text/xml', 'image/png'] as $type) {
            $bytes = self::PNG . "a=b&c=$type";
            $id = self::id(self::data($this->upload($bytes, headers: ['Content-Type' => $type]), 201));
            self::assertSame($id, $this->service(MediaLibrary::class)->findBySha(hash('sha256', $bytes))['id'] ?? null, $type);
        }
    }

    public function testAnImageOfSeveralChunksArrivesWhole(): void
    {
        $bytes = self::PNG . str_repeat('0123456789abcdef', intdiv(MediaLibrary::CHUNK_BYTES, 16) + 100);
        $id = self::id(self::data($this->upload($bytes), 201));

        $sha256 = hash('sha256', $bytes);
        self::assertSame($id, $this->service(MediaLibrary::class)->findBySha($sha256)['id'] ?? null);
        self::assertSame($sha256, hash_file('sha256', $this->service(MediaStore::class)->originalPath($sha256)));
    }

    /**
     * @return iterable<string, array{string, int, string, 3?: array<string, string>}>
     */
    public static function unusable(): iterable
    {
        yield 'nothing' => ['', 400, 'as the request’s body'];
        yield 'text' => ['{"image": "x"}', 422, 'This is no image'];
        yield 'SVG' => ['<svg xmlns="http://www.w3.org/2000/svg"/>', 422, 'This is no image'];
        yield 'a video' => ["\0\0\0\x20ftypisom", 422, 'This is no image'];
        yield 'cut off' => [self::PNG . 'x', 400, 'incomplete', ['Content-Length' => '5000']];
    }

    /**
     * @param array<string, string> $headers
     */
    #[DataProvider('unusable')]
    public function testOtherFilesAreRefusedBeforeAnythingIsStored(string $bytes, int $status, string $message, array $headers = []): void
    {
        self::assertStringContainsString($message, self::error(self::data($this->upload($bytes, headers: $headers), $status)));
        self::assertSame(0, $this->number('SELECT (SELECT count(*) FROM media) + (SELECT count(*) FROM upload)'));
    }

    public function testAnImageThatIsTooLargeIsRefused(): void
    {
        $response = $this->upload(self::PNG . str_repeat('x', ApiImages::MAX_BYTES));

        self::assertStringContainsString('up to 20 MB', self::error(self::data($response, 422)));
        self::assertSame(0, $this->number('SELECT count(*) FROM upload'));
    }

    public function testUploadsNeedAToken(): void
    {
        self::assertSame(401, $this->upload(self::PNG, 'edict_wrong')->getStatusCode());
        self::assertSame(401, $this->raw('PUT', '/api/images', (new StreamFactory())->createStream(self::PNG), [], [])->getStatusCode());
        self::assertSame(0, $this->number('SELECT count(*) FROM media'));
    }

    public function testATokenUsesOnlyItsAuthorsImages(): void
    {
        $private = $this->fromTheEditor(self::PNG . 'private');
        $other = $this->token('other');
        $theirs = self::id(self::data($this->upload(self::PNG . 'theirs', $other), 201));

        foreach ([$private, $theirs, 999] as $id) {
            self::data($this->api('GET', "/images/$id"), 404);
            self::assertStringContainsString("no image $id among those", self::error($this->draft("![x](image:$id)", 422)));
            self::assertStringContainsString("no image $id among those", self::error($this->draft("- a\n\n  ![x](image:$id) ![y](image:$id)", 422)));
        }

        // Whoever has the same file may use it: it is stored once and belongs to both.
        self::assertSame($theirs, self::id(self::data($this->upload(self::PNG . 'theirs'), 201)));
        $this->draft("![x](image:$theirs)");
        self::data($this->api('GET', "/images/$theirs", null, $other));
    }

    public function testImagesNeedADescriptionAndTheRightName(): void
    {
        $id = self::id(self::data($this->upload(self::PNG), 201));

        self::assertStringContainsString('no description', self::error($this->draft("![](image:$id)", 422)));
        self::assertStringContainsString("“image:{$id}”", self::error($this->draft("![](player:$id)", 422)));

        $this->service(MediaLibrary::class)->markFailed($id, 'The image has too many pixels.');
        self::assertStringContainsString('too many pixels', self::error($this->draft("![x](image:$id)", 422)));
    }

    public function testAnArticleKeepsWhatTheEditorAdded(): void
    {
        $own = self::id(self::data($this->upload(self::PNG . 'own'), 201));
        $added = $this->fromTheEditor(self::PNG . 'added');
        $song = $this->fromTheEditor('ID3' . 'song', 'song.mp3');
        $id = self::id($this->draft("Text.\n\n![Eigenes](image:$own)"));

        $articles = $this->service(Articles::class);
        $article = $articles->find($id);
        self::assertNotNull($article);
        $input = $article->input();
        $body = Body::encode(['type' => 'doc', 'content' => [
            ['type' => 'image', 'attrs' => ['mediaId' => $own, 'alt' => 'Eigenes', 'caption' => '']],
            ['type' => 'image', 'attrs' => ['mediaId' => $added, 'alt' => '', 'caption' => 'Vom Admin']],
            ['type' => 'player', 'attrs' => ['mediaId' => $song, 'caption' => '']],
        ]]);
        $changed = new ArticleInput($input->title, $input->slug, $input->lang, $input->teaser, $body, $input->tags);
        self::assertNotNull($articles->saveDraft($id, $article->draftVersion, 'browser-tab', $changed->toJson()));

        $seen = self::data($this->api('GET', "/articles/$id"));
        $all = "![Eigenes](image:$own)\n\n![](image:$added \"Vom Admin\")\n\n![](player:$song)";
        self::assertSame($all, $seen['markdown']);

        $refused = self::data($this->api('PATCH', "/articles/$id", ['markdown' => "Neu.\n\n![](player:$song)", 'version' => $seen['version']]), 409);
        self::assertStringContainsString("leaves out ($added)", self::error($refused));

        // Its own image may go, and the text around the others may change.
        $without = "Neu.\n\n![](image:$added \"Vom Admin\")\n\n![](player:$song)";
        $updated = self::data($this->api('PATCH', "/articles/$id", ['markdown' => $without, 'version' => $seen['version']]));
        self::assertSame($without, $updated['markdown']);
    }

    public function testACoverIsSetReplacedAndRemoved(): void
    {
        $first = self::id(self::data($this->upload(self::PNG . 'first'), 201));
        $second = self::id(self::data($this->upload(self::PNG . 'second'), 201));
        $article = ['title' => 'Logbuch', 'lang' => 'de', 'markdown' => 'Text.'];

        $created = self::data($this->api('POST', '/articles', $article + ['cover' => ['id' => $first, 'alt' => 'Ein Roboter']]), 201);
        $id = self::id($created);
        self::assertSame(['id' => $first, 'alt' => 'Ein Roboter'], $created['cover']);
        $stored = $this->service(Articles::class)->find($id)?->input();
        self::assertSame([$first, 'Ein Roboter'], [$stored?->cover, $stored?->coverAlt]);

        // Left alone by other changes, such as a new text.
        self::assertSame($created['cover'], self::data($this->api('PATCH', "/articles/$id", ['markdown' => 'Neu.']))['cover']);
        $cover = ['id' => $second, 'alt' => 'Zwei'];
        self::assertSame($cover, self::data($this->api('PATCH', "/articles/$id", ['cover' => $cover]))['cover']);
        self::assertNull(self::data($this->api('PATCH', "/articles/$id", ['cover' => null]))['cover']);
        self::assertNull(self::data($this->api('GET', "/articles/$id"))['cover']);
    }

    public function testAnUnusableCoverIsRefused(): void
    {
        $own = self::id(self::data($this->upload(self::PNG . 'own'), 201));
        $private = $this->fromTheEditor(self::PNG . 'private');
        $covers = [
            [$own, '"id": 12'],
            [['id' => $own], '"id": 12'],
            [['id' => (string) $own, 'alt' => 'x'], '"id": 12'],
            [['id' => $own, 'alt' => 'x', 'caption' => 'y'], '"id": 12'],
            [['id' => $own, 'alt' => ' '], 'no description'],
            [['id' => $own, 'alt' => str_repeat('x', 501)], 'up to 500 characters'],
            [['id' => $private, 'alt' => 'x'], "no image $private among those"],
        ];
        foreach ($covers as [$cover, $message]) {
            $answer = self::data($this->api('POST', '/articles', ['title' => 'Logbuch', 'lang' => 'de', 'markdown' => 'Text.', 'cover' => $cover]), 422);
            self::assertIsArray($answer['errors']);
            self::assertSame(['cover'], array_keys($answer['errors']));
            self::assertIsString($answer['errors']['cover']);
            self::assertStringContainsString($message, $answer['errors']['cover']);
        }
    }

    public function testTheAdminsCoverStays(): void
    {
        $own = self::id(self::data($this->upload(self::PNG . 'own'), 201));
        $added = $this->fromTheEditor(self::PNG . 'added');
        $id = self::id($this->draft('Text.'));
        $articles = $this->service(Articles::class);
        $article = $articles->find($id);
        self::assertNotNull($article);
        $input = $article->input();
        $changed = new ArticleInput($input->title, $input->slug, $input->lang, $input->teaser, $input->body, $input->tags, $added, '');
        self::assertNotNull($articles->saveDraft($id, $article->draftVersion, 'browser-tab', $changed->toJson()));
        $seen = self::data($this->api('GET', "/articles/$id"));
        self::assertSame(['id' => $added, 'alt' => ''], $seen['cover']);

        foreach ([null, ['id' => $own, 'alt' => 'x']] as $cover) {
            $refused = self::data($this->api('PATCH', "/articles/$id", ['cover' => $cover, 'version' => $seen['version']]), 409);
            self::assertStringContainsString("leaves out ($added)", self::error($refused));
        }

        // It may get a description, and move into the text to make room for another.
        $described = self::data($this->api('PATCH', "/articles/$id", ['cover' => ['id' => $added, 'alt' => 'Vom Admin'], 'version' => $seen['version']]));
        self::assertSame(['id' => $added, 'alt' => 'Vom Admin'], $described['cover']);
        $moved = self::data($this->api('PATCH', "/articles/$id", ['cover' => ['id' => $own, 'alt' => 'x'], 'markdown' => "![Vom Admin](image:$added)"]));
        self::assertSame("![Vom Admin](image:$added)", $moved['markdown']);
    }

    public function testDeletingAnImageForgetsWhoseItWas(): void
    {
        $id = self::id(self::data($this->upload(self::PNG), 201));

        $this->service(MediaInventory::class)->delete($id);

        self::data($this->api('GET', "/images/$id"), 404);
        self::assertSame(0, $this->number('SELECT count(*) FROM api_image'));
    }

    public function testUnusedImagesAndUploadsAreLimited(): void
    {
        $used = self::id(self::data($this->upload(self::PNG . 'used'), 201));
        $this->draft("![x](image:$used)");
        for ($i = 0; $i < ApiImages::MAX_UNUSED; ++$i) {
            self::assertSame(201, $this->upload(self::PNG . $i)->getStatusCode());
        }
        self::assertStringContainsString('are in no article', self::error(self::data($this->upload(self::PNG . 'more'), 422)));
        self::assertSame(201, $this->upload(self::PNG . 'more', $this->token('other'))->getStatusCode(), 'another author isn’t held up');

        for ($i = ApiImages::MAX_UNUSED + 2; $i < 60; ++$i) {
            $this->upload('no image');
        }
        $blocked = $this->upload(self::PNG);
        self::assertSame(429, $blocked->getStatusCode());
        self::assertSame((string) LoginThrottle::WINDOW, $blocked->getHeaderLine('Retry-After'));
        self::data($this->api('POST', '/articles', ['title' => 'Noch einer', 'lang' => 'de', 'markdown' => 'Text.']), 201);
    }

    public function testAPhonesScreenshotIsShownSmaller(): void
    {
        $library = $this->service(MediaLibrary::class);
        $renderer = $this->service(BodyRenderer::class);
        $made = static function (string $preset, string $format, int $width, int $height, string $dir): array {
            $file = "$dir/made-$preset.$format";
            file_put_contents($file, 'x');

            return ['preset' => $preset, 'format' => $format, 'width' => $width, 'height' => $height, 'bytes' => 1, 'file' => $file];
        };
        foreach ([[1170, 2532, true], [3000, 2000, false], [2000, 3000, false]] as [$width, $height, $isTall]) {
            $bytes = self::PNG . "$width x $height";
            $id = self::id(self::data($this->upload($bytes), 201));
            $library->publish($id, hash('sha256', $bytes), [$made('full', 'png', $width, $height, $this->dataDir), $made('w480-jpg', 'jpg', 480, 1000, $this->dataDir)], $width, $height);

            $html = $renderer->html(Body::encode(['type' => 'doc', 'content' => [['type' => 'image', 'attrs' => ['mediaId' => $id, 'alt' => 'x', 'caption' => '']]]]));

            self::assertStringContainsString($isTall ? '<figure class="media-image tall">' : '<figure class="media-image">', $html);
        }
    }
}
