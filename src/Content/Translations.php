<?php

declare(strict_types=1);

namespace Edict\Content;

use Edict\Database\Row;

/**
 * Pairs an article or page with the same one in the other language. The pair is no part of
 * the draft, because it belongs to both: it counts at once. Readers see it only while both
 * are public and in different languages (Articles::publicTranslation).
 */
final readonly class Translations
{
    /** A draft's language and title count before the published ones: the editor shows those. */
    private const LANG = "coalesce(nullif(a.draft->>'lang', ''), a.lang)";
    private const TITLE = "coalesce(nullif(a.draft->>'title', ''), a.title)";

    public function __construct(private \PDO $pdo) {}

    /**
     * What the editor offers: everything of the same kind that has no translation yet, and
     * the present one. In both languages, as the language can be changed in the editor.
     *
     * @return list<array{id: int, title: string, lang: string, live: bool}>
     */
    public function candidates(Article $article): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT a.id, ' . self::LANG . ' AS lang, ' . self::TITLE . " AS title, (a.status = 'published' AND a.deleted_at IS NULL)::int AS live
             FROM article a WHERE a.kind = ? AND a.id <> ?
                 AND (a.translation_id = ? OR (a.translation_id IS NULL AND a.deleted_at IS NULL))
             ORDER BY a.updated_at DESC, a.id DESC",
        );
        $stmt->execute([$article->kind, $article->id, $article->id]);
        $candidates = [];
        foreach ($stmt->fetchAll() as $row) {
            if (is_array($row)) {
                $candidates[] = ['id' => Row::int($row, 'id'), 'title' => Row::str($row, 'title'), 'lang' => Row::str($row, 'lang'), 'live' => Row::int($row, 'live') === 1];
            }
        }

        return $candidates;
    }

    /**
     * Why this piece can't be the translation of that one, or null if it can.
     *
     * @param string $lang the language it is in, or will be
     */
    public static function problem(?Article $article, string $kind, string $lang, Article $other): ?string
    {
        return match (true) {
            $other->id === $article?->id => 'It can’t be its own translation.',
            $other->deletedAt !== null => 'That one is in the trash.',
            $other->kind !== $kind => 'An article and a page can’t be translations of each other.',
            $other->input()->lang === $lang => 'Both are in the same language.',
            $other->translationId !== null && $other->translationId !== $article?->id => 'That one is already the translation of another.',
            default => null,
        };
    }

    /**
     * Makes the two each other's translation, or with null ends the pair. A translation the
     * first one had before is let go.
     *
     * @return bool false if the other one got a translation, or went away, in the meantime
     */
    public function link(int $id, ?int $otherId): bool
    {
        $this->pdo->beginTransaction();
        try {
            $free = true;
            if ($otherId !== null) {
                // Both rows, always in the same order, so that two requests can't block each other.
                $lock = $this->pdo->prepare('SELECT id, translation_id FROM article WHERE id IN (?, ?) ORDER BY id FOR UPDATE');
                $lock->execute([$id, $otherId]);
                $found = 0;
                foreach ($lock->fetchAll() as $row) {
                    if (is_array($row)) {
                        ++$found;
                        $taken = Row::intOrNull($row, 'translation_id');
                        $free = $free && (Row::int($row, 'id') === $id || $taken === null || $taken === $id);
                    }
                }
                $free = $free && $found === 2;
            }
            if ($free) {
                $this->pdo->prepare('UPDATE article SET translation_id = NULL WHERE id = ? OR translation_id = ?')->execute([$id, $id]);
                if ($otherId !== null) {
                    $this->pdo->prepare('UPDATE article SET translation_id = CASE WHEN id = ?::bigint THEN ?::bigint ELSE ?::bigint END WHERE id IN (?, ?)')
                        ->execute([$id, $otherId, $id, $id, $otherId]);
                }
            }
            $this->pdo->commit();

            return $free;
        } catch (\Throwable $e) {
            $this->pdo->rollBack();

            throw $e;
        }
    }
}
