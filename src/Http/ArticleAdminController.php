<?php

declare(strict_types=1);

namespace Edict\Http;

use Edict\Auth\Session;
use Edict\Backup\Export;
use Edict\Clock;
use Edict\Config;
use Edict\Content\Article;
use Edict\Content\ArticleDate;
use Edict\Content\ArticleInput;
use Edict\Content\Articles;
use Edict\Content\Body;
use Edict\Content\Changes;
use Edict\Content\PreviewLinks;
use Edict\Content\SlugTaken;
use Edict\Content\StaleDraft;
use Edict\Content\Translations;
use Edict\Content\Views;
use Edict\Content\Votes;
use Edict\Http\Middleware\CsrfMiddleware;
use Edict\Http\Middleware\SessionMiddleware;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Exception\HttpNotFoundException;
use Twig\Environment;

/**
 * The article and page lists and the editor. All routes sit behind RequireAdmin.
 */
final readonly class ArticleAdminController
{
    public function __construct(
        private Environment $twig,
        private Articles $articles,
        private Config $config,
        private Votes $votes,
        private Export $export,
        private Clock $clock,
        private Views $views,
        private PreviewLinks $previewLinks,
        private Translations $translations,
    ) {}

    public function index(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $query = $request->getQueryParams();
        $trash = ($query['trash'] ?? null) === '1';
        $kind = ($query['kind'] ?? null) === 'page' ? 'page' : 'article';
        if ($trash) {
            $this->articles->purgeTrash();
        }

        $articles = $this->articles->adminList($kind, $trash);
        $ids = array_map(static fn(Article $article): int => $article->id, $articles);

        return $this->html($request, $response, 'admin/articles.html.twig', [
            'articles' => $articles,
            // What a quick action from this list (or the editor's trash button) just did.
            'done' => match ($query['done'] ?? null) {
                'unpublished' => 'unpublished',
                'unscheduled' => 'unscheduled',
                'trashed' => 'trashed',
                default => null,
            },
            'likes' => $kind === 'article' ? $this->votes->counts($ids) : [],
            'views' => $this->views->counts($ids),
            'recent_days' => Views::RECENT_DAYS,
            'kind' => $kind,
            'trash' => $trash,
            'trash_days' => Articles::TRASH_DAYS,
        ]);
    }

    /**
     * Creates the row straight away, so autosave has somewhere to write from the
     * first keystroke.
     */
    public function create(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $body = $request->getParsedBody();
        $kind = is_array($body) && ($body['kind'] ?? null) === 'page' ? 'page' : 'article';

        try {
            $id = $this->articles->createEmpty($kind);
        } catch (SlugTaken) {
            // A double click: both requests picked the same placeholder address.
            $id = $this->articles->createEmpty($kind);
        }

        return $response->withStatus(303)->withHeader('Location', '/admin/articles/' . $id);
    }

    /**
     * @param array<string, string> $args
     */
    public function edit(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $article = $this->article($request, $args);
        $input = $article->input();
        $session = $request->getAttribute(SessionMiddleware::ATTRIBUTE);

        return $this->html($request, $response, 'admin/editor.html.twig', [
            'article' => $article,
            'input' => $input,
            'revisions' => $this->articles->revisions($article->id),
            'views' => $this->views->counts([$article->id])[$article->id] ?? ['total' => 0, 'recent' => 0],
            'recent_days' => Views::RECENT_DAYS,
            'translations' => $this->translations->candidates($article),
            'known_tags' => array_column($this->articles->tags(), 'name'),
            'restored' => ($request->getQueryParams()['restored'] ?? null) === '1',
            'discarded' => ($request->getQueryParams()['discarded'] ?? null) === '1',
            'asset_version' => $this->config->release(),
            // The schedule field starts at the scheduled time, and offers nothing earlier than now.
            'publish_at' => $article->scheduled && $article->publishedAt !== null ? ArticleDate::fieldValue($article->publishedAt) : '',
            'publish_at_min' => ArticleDate::fieldValue($this->clock->now()),
            // The link itself isn't stored, so it can't be shown again: only that one works, and until when.
            'preview_link_expires' => $this->previewLinks->expiresAt($article->id),
            'preview_link_days' => PreviewLinks::DAYS,
            'state' => [
                'id' => $article->id,
                'version' => $article->draftVersion,
                'body' => Body::decode($input->body),
                'csrf' => $session instanceof Session ? $session->csrfToken : '',
                'tags' => array_column($this->articles->tags(), 'name'),
            ],
        ]);
    }

    /**
     * @param array<string, string> $args
     */
    public function restoreRevision(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $article = $this->article($request, $args);
        if (!$this->articles->restoreRevision($article->id, (int) ($args['revision'] ?? 0))) {
            throw new HttpNotFoundException($request);
        }

        return $response->withStatus(303)->withHeader('Location', '/admin/articles/' . $article->id . '?restored=1');
    }

    public function tags(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        return $this->html($request, $response, 'admin/tags.html.twig', [
            'tags' => $this->articles->tags(),
            'error' => null,
            'renamed' => ($request->getQueryParams()['renamed'] ?? null) === '1',
            'deleted' => null,
        ]);
    }

    /**
     * @param array<string, string> $args
     */
    public function renameTag(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $body = $request->getParsedBody();
        $name = is_array($body) && is_string($body['name'] ?? null) ? $body['name'] : '';
        $error = $this->articles->renameTag($args['slug'] ?? '', $name);
        if ($error === null) {
            return $response->withStatus(303)->withHeader('Location', '/admin/tags?renamed=1');
        }

        return $this->tagsPage($request, $response->withStatus(422), $error);
    }

    /**
     * Takes the tag off everything and deletes it. The page comes back directly rather
     * than through a redirect, so the notice can name the tag without the address
     * carrying text onto the page.
     *
     * @param array<string, string> $args
     */
    public function deleteTag(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $body = $request->getParsedBody();
        if (!is_array($body) || ($body['confirm'] ?? null) !== 'yes') {
            return $this->tagsPage($request, $response->withStatus(422), 'Please tick “Delete permanently” to delete a tag.');
        }
        $deleted = $this->articles->deleteTag($args['slug'] ?? '');
        if ($deleted === null) {
            return $this->tagsPage($request, $response->withStatus(422), 'That tag no longer exists.');
        }

        return $this->tagsPage($request, $response, null, $deleted);
    }

    /**
     * @param array{name: string, count: int}|null $deleted
     */
    private function tagsPage(ServerRequestInterface $request, ResponseInterface $response, ?string $error, ?array $deleted = null): ResponseInterface
    {
        return $this->html($request, $response, 'admin/tags.html.twig', [
            'tags' => $this->articles->tags(),
            'error' => $error,
            'renamed' => false,
            'deleted' => $deleted,
        ]);
    }

    /**
     * The backup as one JSON file: articles, pages, drafts, tags, settings and the
     * media rows. The media files are on disk, in the host's backup. Restore reads it.
     */
    public function export(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $response->getBody()->write($this->export->json());

        return $response
            ->withHeader('Content-Type', 'application/json; charset=utf-8')
            ->withHeader('Content-Disposition', 'attachment; filename="edict-export-' . gmdate('Y-m-d', time()) . '.json"')
            ->withHeader('Cache-Control', 'no-store');
    }

    /**
     * @param array<string, string> $args
     */
    public function autosave(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $article = $this->article($request, $args);
        $payload = $request->getParsedBody();
        $draft = is_array($payload) ? ($payload['draft'] ?? null) : null;
        $version = is_array($payload) ? ($payload['version'] ?? null) : null;
        $writer = is_array($payload) ? ($payload['writer'] ?? null) : null;

        // A malformed request must never replace a real draft with an empty one.
        if (!is_array($draft) || !is_int($version) || !is_string($writer) || preg_match('/^[a-zA-Z0-9-]{1,64}$/D', $writer) !== 1) {
            return self::json($response->withStatus(400), ['error' => 'The save was malformed.']);
        }
        if ($article->deletedAt !== null) {
            return self::json($response->withStatus(409), ['error' => 'This is in the trash.']);
        }

        // Refused rather than cut down: saving must never drop text without saying so.
        $problem = Body::problem($draft['body'] ?? null);
        if ($problem !== null) {
            return self::json($response->withStatus(422), ['error' => $problem]);
        }
        $input = ArticleInput::fromArray($draft);
        if (strlen($input->toJson()) > ArticleInput::MAX_DRAFT_BYTES) {
            return self::json($response->withStatus(413), ['error' => 'The text is too long.']);
        }

        $json = $article->draftFor($input);
        $saved = $this->articles->saveDraft($article->id, $version, $writer, $json);
        if ($saved === null) {
            return self::json($response->withStatus(409), ['error' => 'This changed in another tab.']);
        }

        return self::json($response, ['version' => $saved, 'pending' => $article->isPublished() && $json !== null]);
    }

    /**
     * Makes the stored draft live, now or at a time ahead ("at", as a datetime-local
     * field gives it, in the site's time). The editor saves first, and sends the
     * version it saved so that newer text from elsewhere can't go live unseen.
     * Scheduling checks the text exactly as publishing does.
     *
     * @param array<string, string> $args
     */
    public function publish(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $article = $this->article($request, $args);
        $payload = $request->getParsedBody();
        if (!is_array($payload) || ($payload['version'] ?? null) !== $article->draftVersion || $article->deletedAt !== null) {
            return self::json($response->withStatus(409), ['error' => 'This changed in another tab.']);
        }

        $input = $article->input();
        $errors = $input->errors();
        $at = null;
        $rawAt = $payload['at'] ?? null;
        if ($rawAt !== null && $rawAt !== '') {
            $at = is_string($rawAt) ? ArticleDate::fromFieldValue($rawAt) : null;
            $error = $this->scheduleError($article, $at);
            if ($error !== null) {
                $errors['at'] = $error;
            }
        }
        if ($errors === []) {
            try {
                $this->articles->publish($article, $input, $at);

                return self::json($response, ['redirect' => '/admin/articles/' . $article->id]);
            } catch (SlugTaken) {
                $errors['slug'] = 'That address is already in use.';
            } catch (StaleDraft) {
                return self::json($response->withStatus(409), ['error' => 'This changed in another tab.']);
            }
        }

        return self::json($response->withStatus(422), ['errors' => $errors]);
    }

    /**
     * Pairs it with the same piece in the other language, at once and without publishing.
     * The editor saves first, so the language compared is the one on the screen.
     *
     * @param array<string, string> $args
     */
    public function translation(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $article = $this->article($request, $args);
        $payload = $request->getParsedBody();
        $otherId = is_array($payload) ? ($payload['translation'] ?? null) : false;
        if ($otherId !== null && !is_int($otherId)) {
            return self::json($response->withStatus(400), ['error' => 'The request was malformed.']);
        }
        $other = $otherId === null ? null : $this->articles->find($otherId);
        $error = match (true) {
            $article->deletedAt !== null => 'This is in the trash.',
            $otherId === null => null,
            $other === null => 'That one no longer exists.',
            default => Translations::problem($article, $article->kind, $article->input()->lang, $other),
        };
        if ($error === null && !$this->translations->link($article->id, $otherId)) {
            $error = 'That one is already the translation of another.';
        }

        return $error === null ? self::json($response, ['translation' => $otherId]) : self::json($response->withStatus(409), ['error' => $error]);
    }

    private function scheduleError(Article $article, ?int $at): ?string
    {
        $now = $this->clock->now();

        return match (true) {
            !$article->canBeScheduled() => 'This has been public already, so it can only be published now. Scheduling is for pieces readers have never seen.',
            $at === null => 'Please enter a valid date and time for publishing.',
            $at <= $now => 'That time (' . ArticleDate::adminDateTime($at) . ') has passed. Choose a time in the future, or publish now.',
            $at > $now + Articles::MAX_SCHEDULE_DAYS * 86400 => 'Please choose a time within the next ten years.',
            default => null,
        };
    }

    /**
     * @param array<string, string> $args
     */
    public function unpublish(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $article = $this->article($request, $args);
        // A scheduled piece goes back to being a draft: the schedule is cancelled.
        $status = $this->articles->unpublish($article->id);

        // From the list's quick actions, back to the list; from the editor, back to the editor.
        $body = $request->getParsedBody();
        if (is_array($body) && ($body['back'] ?? null) === 'list') {
            return $response->withStatus(303)->withHeader('Location', '/admin/articles?' . ($article->kind === 'page' ? 'kind=page&' : '') . 'done=' . ($status === 'draft' ? 'unscheduled' : 'unpublished'));
        }

        return self::toEdit($response, $article->id);
    }

    /**
     * @param array<string, string> $args
     */
    public function trash(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $article = $this->article($request, $args);
        $this->articles->trash($article->id);

        return $response->withStatus(303)->withHeader('Location', '/admin/articles?kind=' . $article->kind . '&done=trashed');
    }

    /**
     * @param array<string, string> $args
     */
    public function restore(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $article = $this->article($request, $args);
        $this->articles->restore($article->id);

        return self::toEdit($response, $article->id);
    }

    /**
     * @param array<string, string> $args
     */
    public function delete(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $article = $this->article($request, $args);
        $body = $request->getParsedBody();
        if (is_array($body) && ($body['confirm'] ?? null) === 'yes') {
            $this->articles->delete($article->id);
        }

        return $response->withStatus(303)->withHeader('Location', '/admin/articles?trash=1&kind=' . $article->kind);
    }

    /**
     * The draft in the public template, so it looks exactly as readers will see it.
     *
     * @param array<string, string> $args
     */
    public function preview(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $article = $this->article($request, $args);

        $draft = $article->asDraft($this->articles->readingMinutes($article->input()->body));

        return $this->html($request, $response, 'public/article.html.twig', [
            'article' => $draft,
            'translation' => $this->articles->publicTranslation($draft),
            'preview' => true,
            'signed_in' => true,
            'viewer_name' => self::viewerName($request),
        ])->withHeader('X-Robots-Tag', 'noindex');
    }

    /**
     * What readers don't see yet, beside what they see.
     *
     * @param array<string, string> $args
     */
    public function changes(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        return $this->changesPage($request, $response, $this->article($request, $args), null);
    }

    /**
     * Drops those changes for good, so it is confirmed, and only the ones that were on the page.
     *
     * @param array<string, string> $args
     */
    public function discardChanges(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $article = $this->article($request, $args);
        $body = $request->getParsedBody();
        if (!is_array($body) || ($body['confirm'] ?? null) !== 'yes') {
            return $this->changesPage($request, $response->withStatus(422), $article, 'Please tick “Discard for good” to discard the changes.');
        }
        if (!$this->articles->discardDraft($article->id, is_numeric($body['version'] ?? null) ? (int) $body['version'] : -1)) {
            return $this->changesPage($request, $response->withStatus(409), $this->article($request, $args), 'This changed in the meantime, so nothing was discarded. Here is how it is now.');
        }

        return $response->withStatus(303)->withHeader('Location', '/admin/articles/' . $article->id . '?discarded=1');
    }

    private function changesPage(ServerRequestInterface $request, ResponseInterface $response, Article $article, ?string $error): ResponseInterface
    {
        $pending = $article->hasPendingChanges();

        return $this->html($request, $response, 'admin/changes.html.twig', [
            'article' => $article,
            'fields' => $pending ? Changes::fields($article->liveInput(), $article->input()) : [],
            'blocks' => $pending ? Changes::text($article->bodyJson, $article->input()->body) : [],
            'error' => $error,
        ])->withHeader('Cache-Control', 'no-store');
    }

    /**
     * After signing in again in another tab, an open editor needs the new session's
     * token before it can save the text it is holding.
     */
    public function csrf(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $session = $request->getAttribute(SessionMiddleware::ATTRIBUTE);

        return self::json($response, ['csrf' => $session instanceof Session ? $session->csrfToken : '']);
    }

    private static function viewerName(ServerRequestInterface $request): ?string
    {
        $session = $request->getAttribute(SessionMiddleware::ATTRIBUTE);

        return $session instanceof Session ? $session->displayName : null;
    }

    /**
     * @param array<string, mixed> $data
     */
    private function html(ServerRequestInterface $request, ResponseInterface $response, string $template, array $data): ResponseInterface
    {
        $session = $request->getAttribute(SessionMiddleware::ATTRIBUTE);
        $response->getBody()->write($this->twig->render($template, $data + [
            'csrf_field' => CsrfMiddleware::FIELD,
            'csrf_token' => $session instanceof Session ? $session->csrfToken : '',
        ]));

        return $response->withHeader('Content-Type', 'text/html; charset=utf-8');
    }

    /**
     * @param array<string, string> $args
     */
    private function article(ServerRequestInterface $request, array $args): Article
    {
        return $this->articles->find((int) ($args['id'] ?? 0)) ?? throw new HttpNotFoundException($request);
    }

    private static function json(ResponseInterface $response, mixed $data): ResponseInterface
    {
        $response->getBody()->write(json_encode($data, JSON_THROW_ON_ERROR));

        return $response->withHeader('Content-Type', 'application/json');
    }

    private static function toEdit(ResponseInterface $response, int $id): ResponseInterface
    {
        return $response->withStatus(303)->withHeader('Location', '/admin/articles/' . $id);
    }
}
