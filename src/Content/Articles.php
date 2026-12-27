<?php

declare(strict_types=1);

namespace Edict\Content;

use Edict\Clock;
use Edict\Database\Row;

/**
 * Article storage. "Public" means published, out of the trash and with a publish
 * date that has passed; every public read goes through PUBLIC_WHERE. Listings add
 * LISTED, so static pages are reachable but never appear in them.
 *
 * Scheduling is publishing with a date ahead: the row is published at once and
 * PUBLIC_WHERE keeps it from readers until then. Going live needs no job and no
 * request; every public read simply starts to include it.
 */
final readonly class Articles
{
    public const TRASH_DAYS = 30;
    public const KEEP_REVISIONS = 20;
    /** How far ahead a piece can be scheduled. */
    public const MAX_SCHEDULE_DAYS = 3660;
    private const PLACEHOLDER_TITLE = 'Untitled';

    private const COLUMNS = "a.id, a.kind, a.slug, a.lang, a.title, a.teaser, a.body_json::text AS body_json, a.status,
        a.draft::text AS draft, a.draft_version, a.cover_media_id, a.cover_alt,
        EXTRACT(EPOCH FROM a.published_at)::bigint AS published_at,
        EXTRACT(EPOCH FROM a.updated_at)::bigint AS updated_at,
        EXTRACT(EPOCH FROM a.deleted_at)::bigint AS deleted_at,
        EXTRACT(EPOCH FROM a.revised_at)::bigint AS revised_at, a.reading_minutes, a.translation_id,
        (SELECT json_build_object('id', w.id, 'slug', w.slug, 'name', w.name, 'bio', w.bio, 'is_ai', w.is_ai)::text
         FROM author w WHERE w.id = a.author_id) AS author,
        (SELECT coalesce(json_agg(json_build_object('slug', t.slug, 'name', t.name) ORDER BY t.name), '[]')::text
         FROM article_tag at JOIN tag t ON t.id = at.tag_id WHERE at.article_id = a.id) AS tags";

    private const PUBLIC_WHERE = "a.status = 'published' AND a.deleted_at IS NULL AND a.published_at <= to_timestamp(?)";

    private const LISTED = "a.kind = 'article' AND ";

    /** The text search configuration for an article's own language. Must match migration 0014. */
    private const CONFIG = "(CASE WHEN a.lang = 'de' THEN 'german'::regconfig ELSE 'english'::regconfig END)";

    public function __construct(private \PDO $pdo, private Clock $clock) {}

    /**
     * A blank row for the editor. Its slug is a placeholder until the first publish,
     * and the blank draft keeps the placeholders out of the form.
     */
    public function createEmpty(string $kind): int
    {
        return $this->transaction(function () use ($kind): int {
            $now = $this->clock->now();
            $lang = $this->lastLanguage();
            $placeholder = new ArticleInput(self::PLACEHOLDER_TITLE, '', $lang, '', Body::EMPTY, '');
            $blank = new ArticleInput('', '', $lang, '', Body::EMPTY, '');

            $stmt = $this->pdo->prepare(
                'INSERT INTO article (kind, slug, lang, title, body_json, draft, created_at, updated_at)
                 VALUES (?, ?, ?, ?, ?, ?, to_timestamp(?), to_timestamp(?)) RETURNING id',
            );
            $stmt->execute([$kind, $this->slugFor($placeholder, null), $lang, self::PLACEHOLDER_TITLE, Body::EMPTY, $blank->toJson(), $now, $now]);

            return Row::int(['id' => $stmt->fetchColumn()], 'id');
        });
    }

    /**
     * A new page whose draft starts from a template, such as the legal pages.
     *
     * @param array<string, mixed> $body
     */
    public function createPageFrom(string $title, string $slug, array $body): int
    {
        $id = $this->createEmpty('page');
        $draft = new ArticleInput($title, $slug, 'de', '', Body::encode(Body::clean($body)), '');
        $this->pdo->prepare('UPDATE article SET draft = ?::jsonb, draft_version = draft_version + 1 WHERE id = ?')->execute([$draft->toJson(), $id]);

        return $id;
    }

    /**
     * Autosave. Never touches the live columns.
     *
     * @param string|null $draftJson null if nothing differs from what is published (see Article::draftFor)
     *
     * @return int|null the new version, or null if another editor saved in between or the article is in the trash
     */
    public function saveDraft(int $id, int $version, string $writer, ?string $draftJson): ?int
    {
        $stmt = $this->pdo->prepare(
            'UPDATE article SET draft = ?, draft_version = draft_version + 1, draft_writer = ?, updated_at = to_timestamp(?)
             WHERE id = ? AND (draft_version = ? OR draft_writer = ?) AND deleted_at IS NULL RETURNING draft_version',
        );
        $stmt->execute([$draftJson, $writer, $this->clock->now(), $id, $version, $writer]);
        $saved = $stmt->fetchColumn();

        return $saved === false ? null : Row::int(['v' => $saved], 'v');
    }

    /**
     * Makes this version live and clears the draft. An empty slug means: derive one
     * if the article was never public, and keep its address if it was. If a published
     * article changes its slug, the old address keeps working through a redirect.
     *
     * With a time ahead, the same happens, but readers see it only from then on. That
     * is only for pieces readers have never seen (see Article::canBeScheduled). A
     * scheduled piece published again without a time goes live now.
     *
     * The draft is only cleared if it is still the version that was read, so text
     * autosaved a moment ago can't vanish.
     *
     * @param int|null $at when readers get to see it, if not now
     *
     * @throws SlugTaken
     * @throws StaleDraft
     */
    public function publish(Article $article, ArticleInput $input, ?int $at = null): void
    {
        $this->transaction(function () use ($article, $input, $at): void {
            $now = $this->clock->now();
            if ($at !== null && ($at <= $now || !$article->canBeScheduled())) {
                throw new \LogicException('Only a piece readers have never seen can be scheduled, and only for later.');
            }
            // Readers have seen it, under its current address. A scheduled piece they haven't.
            $wasPublic = $article->publishedAt !== null && $article->publishedAt <= $now;
            $slug = $input->slug === '' && $wasPublic ? $article->slug : $this->slugFor($input, $article->id);

            if ($slug !== $article->slug) {
                $this->pdo->prepare('DELETE FROM slug_redirect WHERE old_slug = ?')->execute([$slug]);
                if ($wasPublic) {
                    $this->pdo->prepare('INSERT INTO slug_redirect (old_slug, article_id) VALUES (?, ?)')
                        ->execute([$article->slug, $article->id]);
                }
            }

            $goesLive = $at ?? $now;
            // Changed after its first publish: readers see "Updated on". The same text again isn't a change.
            $revised = $wasPublic && !$article->liveInput()->sameContentAs($input);
            $update = $this->pdo->prepare(
                // A cover that isn't an image, or no longer exists, is simply none.
                "UPDATE article SET slug = ?, lang = ?, title = ?, teaser = ?, body_json = ?, status = 'published',
                        cover_media_id = (SELECT id FROM media WHERE id = ? AND kind = 'image'), cover_alt = ?,
                        body_text = edict_body_text(?::jsonb),
                        -- Kept from the first time readers saw it. Not seen yet: now, or the scheduled time.
                        published_at = CASE WHEN published_at IS NULL OR published_at > to_timestamp(?) THEN to_timestamp(?) ELSE published_at END,
                        updated_at = to_timestamp(?),
                        revised_at = CASE WHEN ?::boolean THEN to_timestamp(?) ELSE revised_at END,
                        draft = NULL, draft_version = draft_version + 1, draft_writer = NULL
                 WHERE id = ? AND draft_version = ? AND deleted_at IS NULL",
            );
            $update->execute([
                $slug, $input->lang, $input->title, $input->teaser, $input->body, $input->cover, $input->coverAlt, $input->body,
                $now, $goesLive, $now, $revised ? 'true' : 'false', $now, $article->id, $article->draftVersion,
            ]);
            if ($update->rowCount() !== 1) {
                throw new StaleDraft();
            }

            $this->setTags($article->id, $input);
            // The draft a preview link showed is gone: published, or waiting to be.
            $this->endPreviewLink($article->id);
            if (!$wasPublic) {
                // A version scheduled before and replaced now never reached readers.
                $this->forgetUnseenRevisions($article->id, $now);
            }
            $this->keepRevision($article->id, $input, $goesLive);
        });
    }

    /**
     * The published versions, newest first.
     *
     * @return list<array{id: int, publishedAt: int, title: string}>
     */
    public function revisions(int $articleId): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT id, EXTRACT(EPOCH FROM published_at)::bigint AS published_at, content->>'title' AS title
             FROM article_revision WHERE article_id = ? ORDER BY id DESC",
        );
        $stmt->execute([$articleId]);
        $revisions = [];
        foreach ($stmt->fetchAll() as $row) {
            if (is_array($row)) {
                $revisions[] = ['id' => Row::int($row, 'id'), 'publishedAt' => Row::int($row, 'published_at'), 'title' => is_string($row['title'] ?? null) ? $row['title'] : ''];
            }
        }

        return $revisions;
    }

    /**
     * Puts a published version into the draft, to be checked and published again.
     * The live article stays as it is until then.
     *
     * @return bool false if there is no such version, or the article is in the trash
     */
    public function restoreRevision(int $articleId, int $revisionId): bool
    {
        $stmt = $this->pdo->prepare(
            'UPDATE article a SET draft = r.content, draft_version = a.draft_version + 1, draft_writer = NULL, updated_at = to_timestamp(?)
             FROM article_revision r WHERE r.id = ? AND r.article_id = a.id AND a.id = ? AND a.deleted_at IS NULL',
        );
        $stmt->execute([$this->clock->now(), $revisionId, $articleId]);

        return $stmt->rowCount() === 1;
    }

    /**
     * Everything written, for the JSON export: what readers see, the draft, the tags,
     * and the old addresses that still redirect. Published versions (revisions) stay
     * out: up to 20 copies of each article would make the file many times larger.
     *
     * @return array{articles: list<array<string, mixed>>, tags: list<array{slug: string, name: string}>}
     */
    public function export(): array
    {
        $articles = [];
        $stmt = $this->pdo->query(
            'SELECT ' . self::COLUMNS . ', a.comments_mode, EXTRACT(EPOCH FROM a.created_at)::bigint AS created_at,
                    (SELECT coalesce(json_agg(r.old_slug ORDER BY r.old_slug), \'[]\')::text FROM slug_redirect r WHERE r.article_id = a.id) AS old_slugs
             FROM article a ORDER BY a.id',
        );
        foreach ($stmt === false ? [] : $stmt->fetchAll() as $row) {
            if (!is_array($row)) {
                continue;
            }
            $article = $this->hydrate($row);
            $oldSlugs = json_decode(Row::str($row, 'old_slugs'), true);
            $articles[] = [
                'id' => $article->id,
                'kind' => $article->kind,
                'status' => $article->status,
                'slug' => $article->slug,
                'lang' => $article->lang,
                'title' => $article->title,
                'teaser' => $article->teaser,
                'body' => Body::decode($article->bodyJson),
                'tags' => array_column($article->tags, 'name'),
                'cover_media_id' => $article->coverMediaId,
                'cover_alt' => $article->coverAlt,
                'published_at' => $article->publishedAt === null ? null : gmdate(DATE_ATOM, $article->publishedAt),
                'revised_at' => $article->revisedAt === null ? null : gmdate(DATE_ATOM, $article->revisedAt),
                'updated_at' => gmdate(DATE_ATOM, $article->updatedAt),
                'created_at' => gmdate(DATE_ATOM, Row::int($row, 'created_at')),
                'in_trash' => $article->deletedAt !== null,
                'deleted_at' => $article->deletedAt === null ? null : gmdate(DATE_ATOM, $article->deletedAt),
                'comments_mode' => Row::str($row, 'comments_mode'),
                'author' => $article->author?->slug,
                'translation' => $article->translationId,
                'old_slugs' => is_array($oldSlugs) ? array_values(array_filter($oldSlugs, is_string(...))) : [],
                'draft' => $article->draftJson === null ? null : json_decode($article->draftJson, true),
            ];
        }
        $tags = [];
        $stmt = $this->pdo->query('SELECT slug, name FROM tag ORDER BY name');
        foreach ($stmt === false ? [] : $stmt->fetchAll() as $row) {
            if (is_array($row)) {
                $tags[] = ['slug' => Row::str($row, 'slug'), 'name' => Row::str($row, 'name')];
            }
        }

        return ['articles' => $articles, 'tags' => $tags];
    }

    private function keepRevision(int $articleId, ArticleInput $input, int $now): void
    {
        $this->pdo->prepare('INSERT INTO article_revision (article_id, content, published_at) VALUES (?, ?::jsonb, to_timestamp(?))')
            ->execute([$articleId, $input->toJson(), $now]);
        $this->pdo->prepare(
            'DELETE FROM article_revision WHERE article_id = ? AND id NOT IN (
                 SELECT id FROM article_revision WHERE article_id = ? ORDER BY id DESC LIMIT ?
             )',
        )->execute([$articleId, $articleId, self::KEEP_REVISIONS]);
    }

    /**
     * Drops the changes readers don't see yet. An open editor's next save is refused, so
     * it can't bring them back unnoticed.
     *
     * @return bool false if the draft is no longer the version that was looked at
     */
    public function discardDraft(int $id, int $version): bool
    {
        return $this->transaction(function () use ($id, $version): bool {
            $stmt = $this->pdo->prepare(
                "UPDATE article SET draft = NULL, draft_version = draft_version + 1, draft_writer = NULL, updated_at = to_timestamp(?)
                 WHERE id = ? AND draft_version = ? AND status = 'published' AND deleted_at IS NULL",
            );
            $stmt->execute([$this->clock->now(), $id, $version]);
            if ($stmt->rowCount() !== 1) {
                return false;
            }
            // The draft a preview link showed is gone.
            $this->endPreviewLink($id);

            return true;
        });
    }

    /**
     * Takes it away from readers. A scheduled piece they haven't seen yet goes back
     * to being a draft, as before scheduling: no date, and no published version.
     *
     * @return string|null the new status, or null if it wasn't published
     */
    public function unpublish(int $id): ?string
    {
        return $this->transaction(function () use ($id): ?string {
            $now = $this->clock->now();
            // Both CASEs see the row as it was.
            $stmt = $this->pdo->prepare(
                "UPDATE article SET
                     status = CASE WHEN published_at > to_timestamp(?) THEN 'draft' ELSE 'unpublished' END,
                     published_at = CASE WHEN published_at > to_timestamp(?) THEN NULL ELSE published_at END,
                     updated_at = to_timestamp(?)
                 WHERE id = ? AND status = 'published' RETURNING status",
            );
            $stmt->execute([$now, $now, $now, $id]);
            $status = $stmt->fetchColumn();
            if ($status === 'draft') {
                $this->forgetUnseenRevisions($id, $now);
            }

            return is_string($status) ? $status : null;
        });
    }

    private function forgetUnseenRevisions(int $articleId, int $now): void
    {
        $this->pdo->prepare('DELETE FROM article_revision WHERE article_id = ? AND published_at > to_timestamp(?)')
            ->execute([$articleId, $now]);
    }

    /**
     * Also ends its preview link: restoring it from the trash doesn't bring that back.
     */
    public function trash(int $id): void
    {
        $this->transaction(function () use ($id): void {
            $this->pdo->prepare('UPDATE article SET deleted_at = to_timestamp(?) WHERE id = ? AND deleted_at IS NULL')
                ->execute([$this->clock->now(), $id]);
            $this->endPreviewLink($id);
        });
    }

    private function endPreviewLink(int $id): void
    {
        $this->pdo->prepare('DELETE FROM preview_link WHERE article_id = ?')->execute([$id]);
    }

    public function restore(int $id): void
    {
        $this->pdo->prepare('UPDATE article SET deleted_at = NULL WHERE id = ?')->execute([$id]);
    }

    /**
     * Permanent. Only articles already in the trash can go.
     */
    public function delete(int $id): void
    {
        $this->pdo->prepare('DELETE FROM article WHERE id = ? AND deleted_at IS NOT NULL')->execute([$id]);
        $this->removeOrphanTags();
    }

    public function purgeTrash(): void
    {
        $this->pdo->prepare('DELETE FROM article WHERE deleted_at <= to_timestamp(?)')
            ->execute([$this->clock->now() - self::TRASH_DAYS * 86400]);
        $this->removeOrphanTags();
    }

    public function find(int $id): ?Article
    {
        $stmt = $this->pdo->prepare('SELECT ' . self::COLUMNS . ' FROM article a WHERE a.id = ?');
        $stmt->execute([$id]);

        return $this->one($stmt);
    }

    public function findPublic(string $slug): ?Article
    {
        $stmt = $this->pdo->prepare('SELECT ' . self::COLUMNS . ' FROM article a WHERE a.slug = ? AND ' . self::PUBLIC_WHERE);
        $stmt->execute([$slug, $this->clock->now()]);

        return $this->one($stmt);
    }

    /**
     * @return string|null the current slug, if this is an old slug of a public article
     */
    public function redirectTarget(string $oldSlug): ?string
    {
        $stmt = $this->pdo->prepare(
            'SELECT a.slug FROM slug_redirect r JOIN article a ON a.id = r.article_id WHERE r.old_slug = ? AND ' . self::PUBLIC_WHERE,
        );
        $stmt->execute([$oldSlug, $this->clock->now()]);
        $slug = $stmt->fetchColumn();

        return is_string($slug) ? $slug : null;
    }

    /**
     * The same article or page in the other language, if readers can open it.
     */
    public function publicTranslation(Article $article): ?Article
    {
        if ($article->translationId === null) {
            return null;
        }
        $stmt = $this->pdo->prepare('SELECT ' . self::COLUMNS . ' FROM article a WHERE a.id = ? AND a.lang <> ? AND ' . self::PUBLIC_WHERE);
        $stmt->execute([$article->translationId, $article->lang, $this->clock->now()]);

        return $this->one($stmt);
    }

    /**
     * The public articles just before and after this one by publish date, across all
     * languages, for "previous" and "next" under it. Its own translation isn't another
     * article, so it is passed over. Pages have none.
     *
     * @return array{previous: Article|null, next: Article|null}
     */
    public function neighbours(Article $article): array
    {
        if ($article->kind !== 'article') {
            return ['previous' => null, 'next' => null];
        }
        // The row's own timestamp, not the rounded epoch, so equal seconds still order by id.
        $neighbour = function (string $direction) use ($article): ?Article {
            [$compare, $order] = $direction === 'older' ? ['<', 'DESC'] : ['>', 'ASC'];
            $stmt = $this->pdo->prepare(
                'SELECT ' . self::COLUMNS . ' FROM article a WHERE ' . self::LISTED . self::PUBLIC_WHERE . "
                 AND (a.published_at, a.id) $compare (SELECT b.published_at, b.id FROM article b WHERE b.id = ?) AND a.id IS DISTINCT FROM ?::bigint
                 ORDER BY a.published_at $order, a.id $order LIMIT 1",
            );
            $stmt->execute([$this->clock->now(), $article->id, $article->translationId]);

            return $this->one($stmt);
        };

        return ['previous' => $neighbour('older'), 'next' => $neighbour('newer')];
    }

    /**
     * Public articles sharing the most tags with this one, newest first among equals.
     * None without a shared tag: no guessing from the text. Not its own translation either.
     *
     * @return list<Article>
     */
    public function related(Article $article, int $limit): array
    {
        if ($article->kind !== 'article') {
            return [];
        }
        $stmt = $this->pdo->prepare(
            'SELECT ' . self::COLUMNS . ' FROM article a
             JOIN (
                 SELECT x.article_id, count(*) AS shared FROM article_tag x
                 JOIN article_tag mine ON mine.tag_id = x.tag_id AND mine.article_id = ?
                 WHERE x.article_id <> ? AND x.article_id IS DISTINCT FROM ?::bigint GROUP BY x.article_id
             ) s ON s.article_id = a.id
             WHERE ' . self::LISTED . self::PUBLIC_WHERE . '
             ORDER BY s.shared DESC, a.published_at DESC, a.id DESC LIMIT ?',
        );
        $stmt->execute([$article->id, $article->id, $article->translationId, $this->clock->now(), $limit]);

        return $this->all($stmt);
    }

    /**
     * The reading time a body would get on publishing, for the preview of a draft.
     * The same function as the stored column (migration 0018), so the two agree.
     */
    public function readingMinutes(string $bodyJson): int
    {
        $stmt = $this->pdo->prepare('SELECT edict_reading_minutes(edict_body_text(?::jsonb))');
        $stmt->execute([$bodyJson]);

        return Row::int(['n' => $stmt->fetchColumn()], 'n');
    }

    /**
     * @return list<Article>
     */
    public function publicList(int $limit, int $offset, ?string $lang = null): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT ' . self::COLUMNS . ' FROM article a WHERE ' . self::LISTED . self::PUBLIC_WHERE . ' AND (?::text IS NULL OR a.lang = ?)
             ORDER BY a.published_at DESC, a.id DESC LIMIT ? OFFSET ?',
        );
        $stmt->execute([$this->clock->now(), $lang, $lang, $limit, $offset]);

        return $this->all($stmt);
    }

    /**
     * Public articles and pages matching a search, best first. Each is searched in its
     * own language, so "Häuser" finds "Haus" and "running" finds "run". The excerpt
     * marks the matches between \x01 and \x02, for the caller to escape around.
     *
     * @return list<array{article: Article, excerpt: string}>
     */
    public function search(string $query, int $limit, int $offset): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT ' . self::COLUMNS . ',
                    ts_headline(' . self::CONFIG . ', a.body_text, websearch_to_tsquery(' . self::CONFIG . ", ?),
                        'StartSel=\x01, StopSel=\x02, MaxWords=30, MinWords=12, MaxFragments=2, FragmentDelimiter=\x03') AS excerpt
             FROM article a
             WHERE " . self::PUBLIC_WHERE . ' AND a.search @@ websearch_to_tsquery(' . self::CONFIG . ', ?)
             ORDER BY ts_rank(a.search, websearch_to_tsquery(' . self::CONFIG . ', ?)) DESC, a.published_at DESC
             LIMIT ? OFFSET ?',
        );
        $stmt->execute([$query, $this->clock->now(), $query, $query, $limit, $offset]);
        $results = [];
        foreach ($stmt->fetchAll() as $row) {
            if (is_array($row)) {
                $results[] = ['article' => $this->hydrate($row), 'excerpt' => Row::str($row, 'excerpt')];
            }
        }

        return $results;
    }

    public function searchCount(string $query): int
    {
        $stmt = $this->pdo->prepare('SELECT count(*) FROM article a WHERE ' . self::PUBLIC_WHERE . ' AND a.search @@ websearch_to_tsquery(' . self::CONFIG . ', ?)');
        $stmt->execute([$this->clock->now(), $query]);

        return (int) $stmt->fetchColumn();
    }

    /**
     * Static pages readers can open, for choosing the imprint and privacy pages.
     *
     * @return list<Article>
     */
    public function publishedPages(): array
    {
        $stmt = $this->pdo->prepare('SELECT ' . self::COLUMNS . " FROM article a WHERE a.kind = 'page' AND " . self::PUBLIC_WHERE . ' ORDER BY a.title');
        $stmt->execute([$this->clock->now()]);

        return $this->all($stmt);
    }

    public function publicCount(?string $lang = null): int
    {
        $stmt = $this->pdo->prepare('SELECT count(*) FROM article a WHERE ' . self::LISTED . self::PUBLIC_WHERE . ' AND (?::text IS NULL OR a.lang = ?)');
        $stmt->execute([$this->clock->now(), $lang, $lang]);

        return Row::int(['n' => $stmt->fetchColumn()], 'n');
    }

    /**
     * The languages readers find articles and pages in, for the home page's structured data.
     *
     * @return list<string>
     */
    public function publicLanguages(): array
    {
        $stmt = $this->pdo->prepare('SELECT DISTINCT a.lang FROM article a WHERE ' . self::PUBLIC_WHERE . ' ORDER BY a.lang');
        $stmt->execute([$this->clock->now()]);

        return array_values(array_filter($stmt->fetchAll(\PDO::FETCH_COLUMN), is_string(...)));
    }

    /**
     * @return list<Article>
     */
    public function publicListByTag(string $tagSlug, int $limit, int $offset): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT ' . self::COLUMNS . ' FROM article a
             JOIN article_tag x ON x.article_id = a.id JOIN tag y ON y.id = x.tag_id
             WHERE y.slug = ? AND ' . self::LISTED . self::PUBLIC_WHERE . ' ORDER BY a.published_at DESC, a.id DESC LIMIT ? OFFSET ?',
        );
        $stmt->execute([$tagSlug, $this->clock->now(), $limit, $offset]);

        return $this->all($stmt);
    }

    public function publicCountByAuthor(int $authorId): int
    {
        $stmt = $this->pdo->prepare('SELECT count(*) FROM article a WHERE a.author_id = ? AND ' . self::LISTED . self::PUBLIC_WHERE);
        $stmt->execute([$authorId, $this->clock->now()]);

        return (int) $stmt->fetchColumn();
    }

    /**
     * @return list<Article>
     */
    public function publicListByAuthor(int $authorId, int $limit, int $offset): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT ' . self::COLUMNS . ' FROM article a WHERE a.author_id = ? AND ' . self::LISTED . self::PUBLIC_WHERE . ' ORDER BY a.published_at DESC, a.id DESC LIMIT ? OFFSET ?',
        );
        $stmt->execute([$authorId, $this->clock->now(), $limit, $offset]);

        return $this->all($stmt);
    }

    /**
     * Every public article and page, for the sitemap.
     *
     * @return list<array{slug: string, updated: int}>
     */
    public function sitemap(int $limit): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT a.slug, EXTRACT(EPOCH FROM coalesce(a.revised_at, a.published_at))::bigint AS updated
             FROM article a WHERE ' . self::PUBLIC_WHERE . ' ORDER BY a.published_at DESC LIMIT ?',
        );
        $stmt->execute([$this->clock->now(), $limit]);
        $entries = [];
        foreach ($stmt->fetchAll() as $row) {
            if (is_array($row)) {
                $entries[] = ['slug' => Row::str($row, 'slug'), 'updated' => Row::int($row, 'updated')];
            }
        }

        return $entries;
    }

    /**
     * Tags with at least one article readers can see, for the sitemap.
     *
     * @return list<string> slugs
     */
    public function publicTagSlugs(): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT DISTINCT y.slug FROM tag y JOIN article_tag x ON x.tag_id = y.id JOIN article a ON a.id = x.article_id
             WHERE ' . self::LISTED . self::PUBLIC_WHERE . ' ORDER BY y.slug',
        );
        $stmt->execute([$this->clock->now()]);

        return array_values(array_filter($stmt->fetchAll(\PDO::FETCH_COLUMN), is_string(...)));
    }

    public function publicCountByTag(string $tagSlug): int
    {
        $stmt = $this->pdo->prepare(
            'SELECT count(*) FROM article a JOIN article_tag x ON x.article_id = a.id JOIN tag y ON y.id = x.tag_id
             WHERE y.slug = ? AND ' . self::LISTED . self::PUBLIC_WHERE,
        );
        $stmt->execute([$tagSlug, $this->clock->now()]);

        return Row::int(['n' => $stmt->fetchColumn()], 'n');
    }

    public function tagName(string $slug): ?string
    {
        $stmt = $this->pdo->prepare('SELECT name FROM tag WHERE slug = ?');
        $stmt->execute([$slug]);
        $name = $stmt->fetchColumn();

        return is_string($name) ? $name : null;
    }

    /**
     * @return list<Article> for the admin list, most recently changed first
     */
    public function adminList(string $kind, bool $trash): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT ' . self::COLUMNS . ' FROM article a WHERE a.kind = ? AND a.deleted_at IS ' . ($trash ? 'NOT NULL' : 'NULL') . ' ORDER BY a.updated_at DESC, a.id DESC',
        );
        $stmt->execute([$kind]);

        return $this->all($stmt);
    }

    /**
     * What goes live by itself later, soonest first. Articles and pages alike.
     *
     * @return list<Article>
     */
    public function scheduled(int $limit): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT ' . self::COLUMNS . " FROM article a
             WHERE a.deleted_at IS NULL AND a.status = 'published' AND a.published_at > to_timestamp(?)
             ORDER BY a.published_at, a.id LIMIT ?",
        );
        $stmt->execute([$this->clock->now(), $limit]);

        return $this->all($stmt);
    }

    /**
     * What the admin has not finished: drafts, and published pieces with changes
     * readers don't see yet. Articles and pages alike, most recently changed first.
     *
     * @return list<Article>
     */
    public function unfinished(int $limit): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT ' . self::COLUMNS . " FROM article a
             WHERE a.deleted_at IS NULL AND (a.status <> 'published' OR a.draft IS NOT NULL)
             ORDER BY a.updated_at DESC, a.id DESC LIMIT ? OFFSET ?",
        );
        $unfinished = [];
        for ($offset = 0; count($unfinished) < $limit; $offset += $limit) {
            $stmt->execute([$limit, $offset]);
            $page = $this->all($stmt);
            foreach ($page as $article) {
                // A stored draft may say just what is published.
                if (!$article->isPublished() || $article->hasPendingChanges()) {
                    $unfinished[] = $article;
                }
            }
            if (count($page) < $limit) {
                break;
            }
        }

        return array_slice($unfinished, 0, $limit);
    }

    /**
     * The language the admin last started something in. What a program writes through the
     * API says nothing about that.
     */
    public function lastLanguage(): string
    {
        $stmt = $this->pdo->query('SELECT lang FROM article WHERE NOT via_api ORDER BY created_at DESC, id DESC LIMIT 1');
        $lang = $stmt === false ? false : $stmt->fetchColumn();

        return is_string($lang) ? $lang : 'de';
    }

    /**
     * An explicit slug must be free. Otherwise one is derived from the title, with a
     * number added if needed. Old slugs of other articles count as taken, because
     * links to them are still out there.
     *
     * @throws SlugTaken
     */
    private function slugFor(ArticleInput $input, ?int $articleId): string
    {
        if ($input->slug !== '') {
            if (!$this->slugIsFree($input->slug, $articleId)) {
                throw new SlugTaken($input->slug);
            }

            return $input->slug;
        }

        $base = Slugs::fromText($input->title);
        if ($base === '' || Slugs::isReserved($base)) {
            $base = trim($base . '-article', '-');
        }

        $slug = $base;
        for ($n = 2; !$this->slugIsFree($slug, $articleId); ++$n) {
            $suffix = '-' . $n;
            $slug = rtrim(substr($base, 0, Slugs::MAX_LENGTH - strlen($suffix)), '-') . $suffix;
        }

        return $slug;
    }

    private function slugIsFree(string $slug, ?int $articleId): bool
    {
        $stmt = $this->pdo->prepare(
            'SELECT 1 FROM article WHERE slug = ? AND id IS DISTINCT FROM ?
             UNION ALL
             SELECT 1 FROM slug_redirect WHERE old_slug = ? AND article_id IS DISTINCT FROM ?',
        );
        $stmt->execute([$slug, $articleId, $slug, $articleId]);

        return $stmt->fetchColumn() === false;
    }

    /**
     * A draft written through the API. Its address is taken at once, so sending the same
     * article twice is noticed instead of making two.
     *
     * @param int|null $authorId whose article it is; null for the admin's
     *
     * @throws SlugTaken
     */
    public function createViaApi(ArticleInput $input, string $writer, ?int $authorId): int
    {
        return $this->transaction(function () use ($input, $writer, $authorId): int {
            $now = $this->clock->now();
            $stmt = $this->pdo->prepare(
                "INSERT INTO article (kind, slug, lang, title, body_json, draft, draft_writer, via_api, author_id, created_at, updated_at)
                 VALUES ('article', ?, ?, ?, ?, ?, ?, true, ?, to_timestamp(?), to_timestamp(?)) RETURNING id",
            );
            $stmt->execute([$this->slugFor($input, null), $input->lang, $input->title, Body::EMPTY, $input->toJson(), $writer, $authorId, $now, $now]);

            return Row::int(['id' => $stmt->fetchColumn()], 'id');
        });
    }

    /**
     * An article a token may see: one the API created, for the token's author (null: the
     * admin). Everything else isn't there for it.
     */
    public function findViaApi(int $id, ?int $authorId): ?Article
    {
        $stmt = $this->pdo->prepare('SELECT ' . self::COLUMNS . " FROM article a WHERE a.id = ? AND a.via_api AND a.kind = 'article' AND a.author_id IS NOT DISTINCT FROM ?::bigint");
        $stmt->execute([$id, $authorId]);

        return $this->one($stmt);
    }

    /**
     * @return list<Article> the newest first, without the trash
     */
    public function listViaApi(int $limit, ?int $authorId): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT ' . self::COLUMNS . " FROM article a WHERE a.via_api AND a.kind = 'article' AND a.deleted_at IS NULL
                 AND a.author_id IS NOT DISTINCT FROM ?::bigint ORDER BY a.id DESC LIMIT ?",
        );
        $stmt->execute([$authorId, $limit]);

        return $this->all($stmt);
    }

    /**
     * Whether a piece could be published at this address.
     */
    public function canUseSlug(string $slug, int $articleId): bool
    {
        return $this->slugIsFree($slug, $articleId);
    }

    /**
     * The article within a token's reach that has this address, or whose draft asks for it.
     */
    public function idViaApiBySlug(string $slug, ?int $authorId): ?int
    {
        $stmt = $this->pdo->prepare("SELECT id FROM article WHERE (slug = ? OR draft->>'slug' = ?) AND via_api AND kind = 'article'
                                      AND author_id IS NOT DISTINCT FROM ?::bigint ORDER BY id LIMIT 1");
        $stmt->execute([$slug, $slug, $authorId]);
        $id = $stmt->fetchColumn();

        return $id === false ? null : Row::int(['id' => $id], 'id');
    }

    /**
     * Every tag with how many articles use it, for suggestions and the tag page.
     *
     * @return list<array{slug: string, name: string, count: int}>
     */
    public function tags(): array
    {
        $stmt = $this->pdo->query(
            'SELECT t.slug, t.name, count(x.article_id) AS n FROM tag t LEFT JOIN article_tag x ON x.tag_id = t.id GROUP BY t.id ORDER BY lower(t.name)',
        );
        $tags = [];
        foreach ($stmt === false ? [] : $stmt->fetchAll() as $row) {
            if (is_array($row)) {
                $tags[] = ['slug' => Row::str($row, 'slug'), 'name' => Row::str($row, 'name'), 'count' => Row::int($row, 'n')];
            }
        }

        return $tags;
    }

    /**
     * Renames a tag everywhere: on the published articles, and in drafts, so publishing
     * a draft doesn't bring the old name back. A name that becomes an existing tag
     * merges the two.
     *
     * @return string|null what is wrong, or null when done
     */
    public function renameTag(string $slug, string $newName): ?string
    {
        $clean = (new ArticleInput('', '', 'en', '', Body::EMPTY, $newName))->tagList();
        if (count($clean) !== 1 || mb_strlen($clean[0]['name']) > 64) {
            return 'Please enter one tag name of up to 64 characters, without commas.';
        }
        ['slug' => $newSlug, 'name' => $name] = $clean[0];
        if ($this->tagName($slug) === null) {
            return 'That tag no longer exists.';
        }

        return $this->transaction(function () use ($slug, $newSlug, $name): ?string {
            $target = $this->pdo->prepare('SELECT id FROM tag WHERE slug = ? FOR UPDATE');
            $target->execute([$newSlug]);
            $targetId = $target->fetchColumn();
            if ($newSlug !== $slug && $targetId !== false) {
                // Into the existing tag: its articles keep one link each.
                $this->pdo->prepare(
                    'INSERT INTO article_tag (article_id, tag_id)
                     SELECT x.article_id, ? FROM article_tag x JOIN tag t ON t.id = x.tag_id WHERE t.slug = ?
                     ON CONFLICT DO NOTHING',
                )->execute([$targetId, $slug]);
                $this->pdo->prepare('DELETE FROM tag WHERE slug = ?')->execute([$slug]);
                $this->pdo->prepare('UPDATE tag SET name = ? WHERE id = ?')->execute([$name, $targetId]);
            } else {
                $this->pdo->prepare('UPDATE tag SET slug = ?, name = ? WHERE slug = ?')->execute([$newSlug, $name, $slug]);
            }

            $this->retagDrafts($slug, $name);

            return null;
        });
    }

    /**
     * Takes a tag off every article and page, drafts included, and deletes it. Nothing
     * else about them changes. With the tag goes its page and its feed; the sitemap,
     * related articles and the editor's suggestions follow from the links.
     *
     * @return array{name: string, count: int}|null the tag and how many pieces had it, or null if there is no such tag
     */
    public function deleteTag(string $slug): ?array
    {
        return $this->transaction(function () use ($slug): ?array {
            $stmt = $this->pdo->prepare('SELECT id, name FROM tag WHERE slug = ? FOR UPDATE');
            $stmt->execute([$slug]);
            $tag = $stmt->fetch();
            if (!is_array($tag)) {
                return null;
            }
            $count = $this->pdo->prepare('SELECT count(*) FROM article_tag WHERE tag_id = ?');
            $count->execute([Row::int($tag, 'id')]);
            $pieces = (int) $count->fetchColumn();

            // The links go with it (ON DELETE CASCADE).
            $this->pdo->prepare('DELETE FROM tag WHERE id = ?')->execute([Row::int($tag, 'id')]);
            $this->retagDrafts($slug, null);

            return ['name' => Row::str($tag, 'name'), 'count' => $pieces];
        });
    }

    /**
     * Renames a tag in every draft, or with null takes it out, so that publishing a
     * draft doesn't bring the old tag back.
     */
    private function retagDrafts(string $slug, ?string $newName): void
    {
        $drafts = $this->pdo->query("SELECT id, draft::text AS draft FROM article WHERE draft IS NOT NULL AND draft->>'tags' <> ''");
        $update = $this->pdo->prepare('UPDATE article SET draft = ?::jsonb WHERE id = ?');
        foreach ($drafts === false ? [] : $drafts->fetchAll() as $row) {
            if (!is_array($row)) {
                continue;
            }
            $input = ArticleInput::fromJson(Row::str($row, 'draft'));
            $names = [];
            $changed = false;
            foreach ($input->tagList() as $tag) {
                if ($tag['slug'] !== $slug) {
                    $names[] = $tag['name'];

                    continue;
                }
                $changed = true;
                if ($newName !== null) {
                    $names[] = $newName;
                }
            }
            if ($changed) {
                $data = json_decode(Row::str($row, 'draft'), true);
                if (is_array($data)) {
                    $data['tags'] = implode(', ', array_unique($names));
                    $update->execute([json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), Row::int($row, 'id')]);
                }
            }
        }
    }

    private function setTags(int $articleId, ArticleInput $input): void
    {
        $this->pdo->prepare('DELETE FROM article_tag WHERE article_id = ?')->execute([$articleId]);

        $upsert = $this->pdo->prepare(
            'INSERT INTO tag (slug, name) VALUES (?, ?) ON CONFLICT (slug) DO UPDATE SET slug = EXCLUDED.slug RETURNING id',
        );
        $link = $this->pdo->prepare('INSERT INTO article_tag (article_id, tag_id) VALUES (?, ?)');
        foreach ($input->tagList() as $tag) {
            $upsert->execute([$tag['slug'], $tag['name']]);
            $link->execute([$articleId, $upsert->fetchColumn()]);
        }

        $this->removeOrphanTags();
    }

    private function removeOrphanTags(): void
    {
        $this->pdo->exec('DELETE FROM tag t WHERE NOT EXISTS (SELECT 1 FROM article_tag x WHERE x.tag_id = t.id)');
    }

    private function one(\PDOStatement $stmt): ?Article
    {
        $row = $stmt->fetch();

        return is_array($row) ? $this->hydrate($row) : null;
    }

    /**
     * @return list<Article>
     */
    private function all(\PDOStatement $stmt): array
    {
        $articles = [];
        foreach ($stmt->fetchAll() as $row) {
            if (is_array($row)) {
                $articles[] = $this->hydrate($row);
            }
        }

        return $articles;
    }

    /**
     * @param array<mixed> $row
     */
    private function hydrate(array $row): Article
    {
        $tags = [];
        $decoded = json_decode(Row::str($row, 'tags'), true);
        foreach (is_array($decoded) ? $decoded : [] as $tag) {
            if (is_array($tag)) {
                $tags[] = ['slug' => Row::str($tag, 'slug'), 'name' => Row::str($tag, 'name')];
            }
        }

        $author = is_string($row['author'] ?? null) ? json_decode($row['author'], true) : null;
        $draft = $row['draft'] ?? null;
        $status = Row::str($row, 'status');
        $publishedAt = Row::intOrNull($row, 'published_at');

        return new Article(
            Row::int($row, 'id'),
            Row::str($row, 'kind'),
            Row::str($row, 'slug'),
            Row::str($row, 'lang'),
            Row::str($row, 'title'),
            Row::str($row, 'teaser'),
            Row::str($row, 'body_json'),
            $status,
            $publishedAt,
            Row::int($row, 'updated_at'),
            Row::intOrNull($row, 'deleted_at'),
            $tags,
            is_string($draft) ? $draft : null,
            Row::int($row, 'draft_version'),
            Row::intOrNull($row, 'cover_media_id'),
            Row::str($row, 'cover_alt'),
            Row::intOrNull($row, 'revised_at'),
            $status === 'published' && $publishedAt !== null && $publishedAt > $this->clock->now(),
            Row::int($row, 'reading_minutes'),
            is_array($author) ? Authors::hydrate($author) : null,
            Row::intOrNull($row, 'translation_id'),
        );
    }

    /**
     * @template T
     *
     * @param callable(): T $work
     *
     * @return T
     */
    private function transaction(callable $work): mixed
    {
        $this->pdo->beginTransaction();
        try {
            $result = $work();
            $this->pdo->commit();

            return $result;
        } catch (\Throwable $e) {
            $this->pdo->rollBack();

            if ($e instanceof \PDOException && $e->getCode() === '23505') {
                // Another request took the slug between the check and the write.
                throw new SlugTaken('Slug already taken', 0, $e);
            }

            throw $e;
        }
    }
}
