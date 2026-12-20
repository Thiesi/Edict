<?php

declare(strict_types=1);

namespace Edict\Content;

use Edict\Auth\Accounts;
use Edict\Clock;
use Edict\Database\Row;

/**
 * The authors the admin has set up for articles from the API.
 */
final readonly class Authors
{
    public const MAX_NAME_LENGTH = 64;
    public const MAX_BIO_LENGTH = 300;

    private const COLUMNS = 'w.id, w.slug, w.name, w.bio, w.is_ai';

    public function __construct(private \PDO $pdo, private Clock $clock) {}

    /**
     * @return list<array{author: Author, articles: int, tokens: int}> by name; articles include drafts and the trash
     */
    public function all(): array
    {
        $stmt = $this->pdo->query(
            'SELECT ' . self::COLUMNS . ',
                    (SELECT count(*) FROM article a WHERE a.author_id = w.id) AS articles,
                    (SELECT count(*) FROM api_token t WHERE t.author_id = w.id) AS tokens
             FROM author w ORDER BY lower(w.name), w.id',
        );
        $authors = [];
        foreach ($stmt === false ? [] : $stmt->fetchAll() as $row) {
            if (is_array($row)) {
                $authors[] = ['author' => self::hydrate($row), 'articles' => Row::int($row, 'articles'), 'tokens' => Row::int($row, 'tokens')];
            }
        }

        return $authors;
    }

    public function find(int $id): ?Author
    {
        $stmt = $this->pdo->prepare('SELECT ' . self::COLUMNS . ' FROM author w WHERE w.id = ?');
        $stmt->execute([$id]);
        $row = $stmt->fetch();

        return is_array($row) ? self::hydrate($row) : null;
    }

    public function findBySlug(string $slug): ?Author
    {
        $stmt = $this->pdo->prepare('SELECT ' . self::COLUMNS . ' FROM author w WHERE w.slug = ?');
        $stmt->execute([$slug]);
        $row = $stmt->fetch();

        return is_array($row) ? self::hydrate($row) : null;
    }

    /**
     * @return string|null what is wrong with these fields
     */
    public static function problem(string $name, string $bio): ?string
    {
        return match (true) {
            Accounts::cleanName($name) === null => 'Please enter a name of 1 to ' . self::MAX_NAME_LENGTH . ' characters.',
            Slugs::fromText($name) === '' => 'Please use a name with at least one letter or digit: its address is made from it.',
            mb_strlen(self::cleanBio($bio)) > self::MAX_BIO_LENGTH => 'Please keep the description to ' . self::MAX_BIO_LENGTH . ' characters.',
            default => null,
        };
    }

    /**
     * @return bool false if another author has, or had, the address this name would get
     */
    public function create(string $name, string $bio, bool $isAi): bool
    {
        $clean = Accounts::cleanName($name) ?? throw new \InvalidArgumentException('Unusable author name');
        if (!$this->slugIsFree(Slugs::fromText($clean), null)) {
            return false;
        }
        $stmt = $this->pdo->prepare('INSERT INTO author (slug, name, bio, is_ai, created_at) VALUES (?, ?, ?, ?, to_timestamp(?)) ON CONFLICT (slug) DO NOTHING');
        $stmt->execute([Slugs::fromText($clean), $clean, self::cleanBio($bio), $isAi ? 'true' : 'false', $this->clock->now()]);

        return $stmt->rowCount() === 1;
    }

    /**
     * Changes what readers see on all the author's articles. The address follows the name,
     * unless another author has it. If readers may know the old one, it forwards.
     */
    public function update(int $id, string $name, string $bio, bool $isAi): void
    {
        $clean = Accounts::cleanName($name) ?? throw new \InvalidArgumentException('Unusable author name');
        $slug = Slugs::fromText($clean);
        $this->pdo->beginTransaction();
        try {
            $stmt = $this->pdo->prepare('SELECT slug FROM author WHERE id = ? FOR UPDATE');
            $stmt->execute([$id]);
            $old = $stmt->fetchColumn();
            if (is_string($old) && $slug !== $old && $this->slugIsFree($slug, $id)) {
                $this->pdo->prepare('DELETE FROM author_redirect WHERE old_slug = ?')->execute([$slug]);
                $this->pdo->prepare('UPDATE author SET slug = ? WHERE id = ?')->execute([$slug, $id]);
                $this->pdo->prepare(
                    'INSERT INTO author_redirect (old_slug, author_id)
                     SELECT ?, ? WHERE EXISTS (SELECT 1 FROM article WHERE author_id = ? AND published_at <= to_timestamp(?))',
                )->execute([$old, $id, $id, $this->clock->now()]);
            }
            $this->pdo->prepare('UPDATE author SET name = ?, bio = ?, is_ai = ? WHERE id = ?')->execute([$clean, self::cleanBio($bio), $isAi ? 'true' : 'false', $id]);
            $this->pdo->commit();
        } catch (\Throwable $e) {
            $this->pdo->rollBack();

            throw $e;
        }
    }

    /**
     * Where an old address leads now, if readers can find the author there.
     */
    public function redirectTarget(string $slug): ?string
    {
        $stmt = $this->pdo->prepare('SELECT w.slug FROM author_redirect r JOIN author w ON w.id = r.author_id WHERE r.old_slug = ?');
        $stmt->execute([$slug]);
        $target = $stmt->fetchColumn();

        return is_string($target) && in_array($target, $this->publicSlugs(), true) ? $target : null;
    }

    private function slugIsFree(string $slug, ?int $authorId): bool
    {
        $stmt = $this->pdo->prepare(
            'SELECT 1 FROM author WHERE slug = ? AND id IS DISTINCT FROM ?
             UNION ALL
             SELECT 1 FROM author_redirect WHERE old_slug = ? AND author_id IS DISTINCT FROM ?',
        );
        $stmt->execute([$slug, $authorId, $slug, $authorId]);

        return $stmt->fetchColumn() === false;
    }

    /**
     * The author's tokens stop working with it.
     *
     * @return bool false if there are articles by this author, also in the trash
     */
    public function delete(int $id): bool
    {
        try {
            $this->pdo->prepare('DELETE FROM author WHERE id = ?')->execute([$id]);
        } catch (\PDOException $e) {
            // The article table still refers to it.
            if ($e->getCode() === '23503') {
                return false;
            }

            throw $e;
        }

        return true;
    }

    /**
     * Authors readers can find: those with something published, for the sitemap.
     *
     * @return list<string>
     */
    public function publicSlugs(): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT w.slug FROM author w WHERE EXISTS (
                 SELECT 1 FROM article a WHERE a.author_id = w.id AND a.kind = 'article' AND a.status = 'published'
                 AND a.deleted_at IS NULL AND a.published_at <= to_timestamp(?)
             ) ORDER BY w.slug",
        );
        $stmt->execute([$this->clock->now()]);

        return array_values(array_filter($stmt->fetchAll(\PDO::FETCH_COLUMN), is_string(...)));
    }

    /**
     * For the JSON export.
     *
     * @return list<array{slug: string, name: string, bio: string, ai: bool, old_slugs: list<string>}>
     */
    public function export(): array
    {
        $old = [];
        $stmt = $this->pdo->query('SELECT old_slug, author_id FROM author_redirect ORDER BY old_slug');
        foreach ($stmt === false ? [] : $stmt->fetchAll() as $row) {
            if (is_array($row)) {
                $old[Row::int($row, 'author_id')][] = Row::str($row, 'old_slug');
            }
        }

        return array_map(
            static fn(array $row): array => [
                'slug' => $row['author']->slug, 'name' => $row['author']->name, 'bio' => $row['author']->bio, 'ai' => $row['author']->isAi,
                'old_slugs' => $old[$row['author']->id] ?? [],
            ],
            $this->all(),
        );
    }

    /**
     * @param array<mixed> $row
     */
    public static function hydrate(array $row): Author
    {
        return new Author(Row::int($row, 'id'), Row::str($row, 'slug'), Row::str($row, 'name'), Row::str($row, 'bio'), Row::bool($row, 'is_ai'));
    }

    /**
     * One line of text.
     */
    private static function cleanBio(string $bio): string
    {
        return trim((string) preg_replace('/[\s\p{C}]+/u', ' ', mb_scrub($bio)));
    }
}
