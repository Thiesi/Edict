<?php

declare(strict_types=1);

namespace Edict\Http;

use Edict\Auth\ApiToken;
use Edict\Config;
use Edict\Content\Article;
use Edict\Content\ArticleDate;
use Edict\Content\ArticleInput;
use Edict\Content\Articles;
use Edict\Content\Body;
use Edict\Content\Markdown;
use Edict\Content\MarkdownProblem;
use Edict\Content\MarkdownWriter;
use Edict\Content\PreviewLinks;
use Edict\Content\Slugs;
use Edict\Content\SlugTaken;
use Edict\Content\StaleDraft;
use Edict\Content\Translations;
use Edict\Http\Middleware\RequireApiToken;
use Edict\Media\ApiImages;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Writing articles from outside (docs/API.md). All routes sit behind RequireApiToken.
 *
 * A token reaches only the articles the API created for the token's author, and it writes drafts; what readers see
 * changes only by publishing, which a token may or may not do. Text the admin changed in
 * the editor is never overwritten unseen: such a write must name the version it read.
 */
final readonly class ArticleApiController
{
    private const FIELDS = ['title', 'markdown', 'teaser', 'lang', 'slug', 'tags', 'cover', 'translation'];
    private const LIST_LIMIT = 100;

    public function __construct(
        private Articles $articles,
        private PreviewLinks $previewLinks,
        private Config $config,
        private Translations $translations,
        private ApiImages $images,
    ) {}

    public function index(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        return self::json($response, ['articles' => array_map($this->summary(...), $this->articles->listViaApi(self::LIST_LIMIT, self::token($request)->authorId))]);
    }

    /**
     * @param array<string, string> $args
     */
    public function show(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $article = $this->find($request, $args);

        return $article === null ? self::notFound($response) : $this->article($response, $article);
    }

    public function create(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $data = self::data($request);
        if ($data === null) {
            return self::malformed($response);
        }
        $errors = self::problems($data, self::FIELDS);
        foreach (['title', 'markdown', 'lang'] as $required) {
            if (!array_key_exists($required, $data)) {
                $errors[$required] = 'This is needed for a new article.';
            }
        }
        if ($errors !== []) {
            return self::invalid($response, $errors);
        }
        if (!is_string($data['slug'] ?? null) || trim($data['slug']) === '') {
            // Taken from the title now, not at publishing, so that a repeated request is noticed.
            $title = is_string($data['title']) ? trim($data['title']) : '';
            $data['slug'] = Slugs::fromText($title);
            // Without a title, that is what's wrong.
            if ($data['slug'] === '' && $title !== '') {
                return self::invalid($response, ['slug' => 'No address can be made from this title. Please send a slug.']);
            }
        }
        $token = self::token($request);
        [$input, $errors] = self::input([], $data);
        $translation = is_int($data['translation'] ?? null) ? $data['translation'] : null;
        if ($translation !== null && ($problem = $this->translationProblem($token, null, $input->lang, $translation)) !== null) {
            $errors['translation'] = $problem;
        }
        $errors += $this->mediaProblems($token, $data, $input, null);
        if ($errors !== []) {
            return self::invalid($response, $errors);
        }

        $existing = $this->articles->idViaApiBySlug($input->slug, $token->authorId);
        if ($existing !== null) {
            return self::json($response->withStatus(409), [
                'error' => 'There is already an article with the address “' . $input->slug . '”. Update that one, or send another slug.',
                'id' => $existing,
            ]);
        }
        try {
            $id = $this->articles->createViaApi($input, $token->writer(), $token->authorId);
        } catch (SlugTaken) {
            return self::json($response->withStatus(409), ['error' => 'The address “' . $input->slug . '” is already in use. Please send another slug.']);
        }
        if ($translation !== null) {
            // Taken by another request a moment ago: the answer then says that it has none.
            $this->translations->link($id, $translation);
        }
        $article = $this->articles->findViaApi($id, $token->authorId) ?? throw new \LogicException('The new article is gone');

        return $this->article($response->withStatus(201), $article, $this->previewLink($id));
    }

    /**
     * Changes the fields that are sent and keeps the others.
     *
     * @param array<string, string> $args
     */
    public function update(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $article = $this->find($request, $args);
        if ($article === null) {
            return self::notFound($response);
        }
        $data = self::data($request);
        if ($data === null) {
            return self::malformed($response);
        }
        $errors = self::problems($data, [...self::FIELDS, 'version']);
        if ($errors !== []) {
            return self::invalid($response, $errors);
        }
        if ($article->deletedAt !== null) {
            return self::inTrash($response);
        }
        if (array_key_exists('version', $data) && $data['version'] !== $article->draftVersion) {
            return self::conflict($response);
        }

        $current = $article->input();
        $fields = json_decode($current->toJson(), true);
        [$input, $errors] = self::input(is_array($fields) ? $fields : [], $data);
        if ($input->slug !== '' && !$this->articles->canUseSlug($input->slug, $article->id)) {
            $errors['slug'] ??= 'That address is already in use.';
        }
        $token = self::token($request);
        if ($errors === []) {
            $lost = $this->images->lost(self::withCover($input), self::withCover($current), $token->authorId);
            if ($lost !== []) {
                return self::json($response->withStatus(409), [
                    'error' => 'The article has media from the editor that your change leaves out (' . implode(', ', $lost) . '), and only the admin can remove it. Get the article, and keep what its “markdown” and “cover” have.',
                ]);
            }
        }
        $errors += $this->mediaProblems($token, $data, $input, $current);
        $translation = is_int($data['translation'] ?? null) ? $data['translation'] : null;
        $relinks = array_key_exists('translation', $data) && $translation !== $article->translationId;
        if ($relinks && $translation !== null && ($problem = $this->translationProblem($token, $article, $input->lang, $translation)) !== null) {
            $errors['translation'] = $problem;
        }
        if ($errors !== []) {
            return self::invalid($response, $errors);
        }
        if ($relinks && !$token->mayPublish && $this->readersWouldSee($article, $translation)) {
            return self::json($response->withStatus(403), ['error' => 'Readers would see this change at once, because both articles are published, and this token may only write drafts. The admin can set the translation in the editor.']);
        }

        // The translation is no part of the draft: alone, it needs no new version.
        if (!array_key_exists('translation', $data) || array_diff(array_keys($data), ['translation', 'version']) !== []) {
            // Without a version it works only if this token wrote the draft last.
            $version = is_int($data['version'] ?? null) ? $data['version'] : -1;
            if ($this->articles->saveDraft($article->id, $version, $token->writer(), $article->draftFor($input)) === null) {
                return self::conflict($response);
            }
        }
        if ($relinks && !$this->translations->link($article->id, $translation)) {
            return self::invalid($response, ['translation' => 'That one is already the translation of another.']);
        }

        return $this->article($response, $this->find($request, $args) ?? $article);
    }

    /**
     * A new private link to the draft; the article's earlier one stops working.
     *
     * @param array<string, string> $args
     */
    public function preview(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $article = $this->find($request, $args);

        return match (true) {
            $article === null => self::notFound($response),
            $article->deletedAt !== null => self::inTrash($response),
            default => self::json($response, $this->previewLink($article->id)),
        };
    }

    /**
     * The version is needed, so that what goes out is what was previewed.
     *
     * @param array<string, string> $args
     */
    public function publish(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        if (!self::token($request)->mayPublish) {
            return self::mayNotPublish($response);
        }
        $article = $this->find($request, $args);
        if ($article === null) {
            return self::notFound($response);
        }
        $data = self::data($request);
        if ($data === null) {
            return self::malformed($response);
        }
        $errors = self::problems($data, ['version']);
        if ($errors === [] && !array_key_exists('version', $data)) {
            $errors['version'] = 'This is needed: the version that was previewed.';
        }
        if ($errors !== []) {
            return self::invalid($response, $errors);
        }
        if ($article->deletedAt !== null) {
            return self::inTrash($response);
        }
        if ($article->scheduled) {
            return self::json($response->withStatus(409), ['error' => 'This is scheduled in the editor. Publishing it sooner is up to the admin.']);
        }
        if ($article->isLive() && $article->draftJson === null) {
            // Nothing is waiting, as after a repeated request: it is done already.
            return $this->article($response, $article);
        }
        if ($data['version'] !== $article->draftVersion) {
            return self::conflict($response);
        }

        $input = $article->input();
        $errors = $input->errors();
        if ($errors !== []) {
            return self::invalid($response, $errors);
        }

        try {
            $this->articles->publish($article, $input);
        } catch (SlugTaken) {
            return self::invalid($response, ['slug' => 'That address is already in use.']);
        } catch (StaleDraft) {
            return self::conflict($response);
        }

        return $this->article($response, $this->find($request, $args) ?? $article);
    }

    /**
     * @param array<string, string> $args
     */
    public function unpublish(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        if (!self::token($request)->mayPublish) {
            return self::mayNotPublish($response);
        }
        $article = $this->find($request, $args);
        if ($article === null) {
            return self::notFound($response);
        }
        if ($article->deletedAt !== null) {
            return self::inTrash($response);
        }
        $this->articles->unpublish($article->id);

        return $this->article($response, $this->find($request, $args) ?? $article);
    }

    /**
     * @param array<mixed> $changes the request
     *
     * @return array<string, string> messages by field, only for what the request changes
     */
    private function mediaProblems(ApiToken $token, array $changes, ArticleInput $input, ?ArticleInput $current): array
    {
        $before = $current === null ? [] : self::withCover($current);
        $problems = [
            'markdown' => array_key_exists('markdown', $changes) ? $this->images->problem(Body::decode($input->body), $before, $token->authorId) : null,
            'cover' => array_key_exists('cover', $changes) ? $this->images->problem(['content' => self::cover($input)], $before, $token->authorId) : null,
        ];

        return array_filter($problems, is_string(...));
    }

    /**
     * The text as a document, with the cover as if it were an image in it.
     *
     * @return array<string, mixed>
     */
    private static function withCover(ArticleInput $input): array
    {
        return ['content' => [...self::cover($input), ...Body::decode($input->body)['content']]];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function cover(ArticleInput $input): array
    {
        return $input->cover === null ? [] : [['type' => 'image', 'attrs' => ['mediaId' => $input->cover, 'alt' => $input->coverAlt]]];
    }

    private function translationProblem(ApiToken $token, ?Article $article, string $lang, int $otherId): ?string
    {
        $other = $this->articles->findViaApi($otherId, $token->authorId);

        return $other === null ? 'There is no such article among those this token can reach.' : Translations::problem($article, 'article', $lang, $other);
    }

    /**
     * Whether a link between two published articles would come or go.
     */
    private function readersWouldSee(Article $article, ?int $translation): bool
    {
        if (!$article->isPublished()) {
            return false;
        }
        foreach ([$article->translationId, $translation] as $id) {
            if ($id !== null && $this->articles->find($id)?->isPublished() === true) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string, string> $args
     */
    private function find(ServerRequestInterface $request, array $args): ?Article
    {
        return $this->articles->findViaApi((int) ($args['id'] ?? 0), self::token($request)->authorId);
    }

    /**
     * @return array<mixed>|null null unless the request is a JSON object
     */
    private static function data(ServerRequestInterface $request): ?array
    {
        // A form can't be sent here: only JSON has the types the fields need.
        $isJson = str_starts_with(strtolower(trim($request->getHeaderLine('Content-Type'))), 'application/json');
        $data = $isJson ? $request->getParsedBody() : null;

        return is_array($data) && ($data === [] || !array_is_list($data)) ? $data : null;
    }

    /**
     * Unknown fields are refused: a misspelt one would otherwise be lost without a word.
     *
     * @param array<mixed> $data
     * @param list<string> $known
     *
     * @return array<string, string>
     */
    private static function problems(array $data, array $known): array
    {
        $errors = [];
        foreach ($data as $name => $value) {
            $name = (string) $name;
            $error = match (true) {
                !in_array($name, $known, true) => 'There is no such field here. Known: ' . implode(', ', $known) . '.',
                $name === 'version' => is_int($value) ? null : 'This is a whole number.',
                $name === 'tags' => self::tagProblem($value),
                $name === 'cover' => self::coverProblem($value),
                $name === 'translation' => $value === null || is_int($value) ? null : 'This is the id of the article in the other language, or null for none.',
                $name === 'markdown' => is_string($value) && trim($value) !== '' ? null : 'This is the text, as Markdown.',
                default => is_string($value) ? null : 'This is text.',
            };
            if ($error !== null) {
                $errors[$name] = $error;
            }
        }

        return $errors;
    }

    private static function coverProblem(mixed $cover): ?string
    {
        $keys = is_array($cover) ? array_keys($cover) : [];
        sort($keys);

        return match (true) {
            $cover === null => null,
            !is_array($cover), $keys !== ['alt', 'id'], !is_int($cover['id']), $cover['id'] < 1, !is_string($cover['alt']) => 'This is {"id": 12, "alt": "What it shows"}, with the id of an uploaded image, or null for none.',
            trim($cover['alt']) === '' => 'The cover has no description. Say in “alt” what it shows, for readers who can’t see it.',
            default => null,
        };
    }

    private static function tagProblem(mixed $tags): ?string
    {
        foreach (is_array($tags) && array_is_list($tags) ? $tags : [null] as $tag) {
            // Edict keeps them comma-separated.
            if (!is_string($tag) || Slugs::fromText($tag) === '' || str_contains($tag, ',')) {
                return 'This is a list of tag names, each with a letter or digit and without commas.';
            }
        }

        return null;
    }

    /**
     * @param array<mixed> $fields the draft as it is
     * @param array<mixed> $changes the request, after problems() found none
     *
     * @return array{ArticleInput, array<string, string>} the new draft, and what is wrong with it
     */
    private static function input(array $fields, array $changes): array
    {
        $errors = [];
        foreach (['title', 'teaser', 'lang', 'slug'] as $name) {
            if (array_key_exists($name, $changes)) {
                $fields[$name] = $changes[$name];
            }
        }
        if (is_array($changes['tags'] ?? null)) {
            $fields['tags'] = implode(', ', array_filter($changes['tags'], is_string(...)));
        }
        if (array_key_exists('cover', $changes)) {
            $fields['cover'] = is_array($changes['cover']) ? ($changes['cover']['id'] ?? null) : null;
            $fields['coverAlt'] = is_array($changes['cover']) ? ($changes['cover']['alt'] ?? '') : '';
        }
        if (is_string($changes['markdown'] ?? null)) {
            try {
                $fields['body'] = Markdown::toBody($changes['markdown']);
            } catch (MarkdownProblem $e) {
                $errors['markdown'] = $e->getMessage();
            }
        }
        $input = ArticleInput::fromArray($fields);
        foreach ($input->errors() as $field => $message) {
            $errors[['body' => 'markdown', 'coverAlt' => 'cover'][$field] ?? $field] ??= $message;
        }

        return [$input, $errors];
    }

    /**
     * @return array{preview_url: string, preview_expires_at: string}
     */
    private function previewLink(int $id): array
    {
        ['token' => $token, 'expiresAt' => $expiresAt] = $this->previewLinks->create($id);

        return ['preview_url' => $this->config->appUrl . '/preview/' . $token, 'preview_expires_at' => ArticleDate::iso($expiresAt)];
    }

    /**
     * @param array<string, string> $extra
     */
    private function article(ResponseInterface $response, Article $article, array $extra = []): ResponseInterface
    {
        $body = Body::decode($article->input()->body);

        return self::json($response, $this->summary($article) + $extra + ['markdown' => MarkdownWriter::write($body), 'body' => $body]);
    }

    /**
     * The draft's fields, or the published ones if nothing is waiting.
     *
     * @return array<string, mixed>
     */
    private function summary(Article $article): array
    {
        $input = $article->input();

        return [
            'id' => $article->id,
            'version' => $article->draftVersion,
            'status' => match (true) {
                $article->deletedAt !== null => 'trash',
                $article->scheduled => 'scheduled',
                default => $article->status,
            },
            'unpublished_changes' => $article->hasPendingChanges(),
            'title' => $input->title,
            'slug' => $input->slug === '' ? $article->slug : $input->slug,
            'lang' => $input->lang,
            'teaser' => $input->teaser,
            'tags' => array_column($input->tagList(), 'name'),
            'author' => $article->author === null ? null : ['name' => $article->author->name, 'slug' => $article->author->slug, 'ai' => $article->author->isAi],
            'cover' => $input->cover === null ? null : ['id' => $input->cover, 'alt' => $input->coverAlt],
            'translation' => $article->translationId,
            'url' => $article->isLive() && $article->deletedAt === null ? $this->config->appUrl . '/' . $article->slug : null,
            'edit_url' => $this->config->appUrl . '/admin/articles/' . $article->id,
            'published_at' => $article->publishedAt === null ? null : ArticleDate::iso($article->publishedAt),
            'updated_at' => ArticleDate::iso($article->updatedAt),
        ];
    }

    private static function token(ServerRequestInterface $request): ApiToken
    {
        $token = $request->getAttribute(RequireApiToken::ATTRIBUTE);

        return $token instanceof ApiToken ? $token : throw new \LogicException('The API must sit behind RequireApiToken');
    }

    private static function notFound(ResponseInterface $response): ResponseInterface
    {
        return self::json($response->withStatus(404), ['error' => 'There is no such article among those this token can reach.']);
    }

    private static function malformed(ResponseInterface $response): ResponseInterface
    {
        return self::json($response->withStatus(400), ['error' => 'Please send a JSON object, with Content-Type: application/json.']);
    }

    private static function inTrash(ResponseInterface $response): ResponseInterface
    {
        return self::json($response->withStatus(409), ['error' => 'This is in the trash.']);
    }

    private static function conflict(ResponseInterface $response): ResponseInterface
    {
        return self::json($response->withStatus(409), ['error' => 'This changed since. Get the article, look at what is there now, and send its version.']);
    }

    private static function mayNotPublish(ResponseInterface $response): ResponseInterface
    {
        return self::json($response->withStatus(403), ['error' => 'This token may write drafts, but not publish or unpublish. The admin does that in the editor.']);
    }

    /**
     * @param array<string, string> $errors
     */
    private static function invalid(ResponseInterface $response, array $errors): ResponseInterface
    {
        return self::json($response->withStatus(422), ['error' => 'Some fields need a change.', 'errors' => $errors]);
    }

    private static function json(ResponseInterface $response, mixed $data): ResponseInterface
    {
        $response->getBody()->write(json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

        return $response->withHeader('Content-Type', 'application/json');
    }
}
