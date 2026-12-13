<?php

declare(strict_types=1);

namespace Edict\Content;

use Edict\Clock;
use Edict\Database\Row;

/**
 * Against link spam from new accounts: readers report comments, and what the filters,
 * reports and the admin notice about an account is counted, so the network's automatic
 * sign-up can pause when it lets spammers in.
 */
final readonly class Moderation
{
    /** An account this young that isn't approved gets its comments with links held. */
    public const NEW_ACCOUNT_DAYS = 7;
    /** This many readers reporting a comment take it down until the admin looks. */
    public const REPORTS_TO_HOLD = 3;
    /** Reports one reader can make in a day. */
    public const REPORTS_PER_DAY = 20;
    /** How long a counted event is kept. */
    public const KEEP_DAYS = 90;
    public const KINDS = ['link-held', 'word-held', 'word-rejected', 'reported', 'removed', 'banned'];

    public function __construct(private \PDO $pdo, private Clock $clock) {}

    public function isNewAccount(int $userId): bool
    {
        $stmt = $this->pdo->prepare('SELECT created_at > to_timestamp(?) AS young FROM app_user WHERE id = ?');
        $stmt->execute([$this->clock->now() - self::NEW_ACCOUNT_DAYS * 86400, $userId]);
        $row = $stmt->fetch();

        return is_array($row) && Row::bool($row, 'young');
    }

    /**
     * Counts one thing noticed about a reader's account. Never the admin's.
     *
     * @param value-of<self::KINDS> $kind
     */
    public function record(int $userId, string $kind): void
    {
        $now = $this->clock->now();
        $this->pdo->prepare(
            'INSERT INTO moderation_event (user_id, kind, created_at)
             SELECT id, ?, to_timestamp(?) FROM app_user WHERE id = ? AND NOT is_admin',
        )->execute([$kind, $now, $userId]);
        $this->pdo->prepare('DELETE FROM moderation_event WHERE created_at <= to_timestamp(?)')->execute([$now - self::KEEP_DAYS * 86400]);
    }

    /**
     * A reader reports someone else's visible comment. The admin's comments, and a
     * comment the reader can't see, are not found.
     *
     * @return 'reported'|'already'|'limit'|'not-found'
     */
    public function report(int $commentId, int $reporterId): string
    {
        $now = $this->clock->now();
        $this->pdo->beginTransaction();
        try {
            $stmt = $this->pdo->prepare(
                "SELECT c.user_id, u.trusted FROM comment c JOIN app_user u ON u.id = c.user_id
                 WHERE c.id = ? AND c.state = 'visible' AND NOT u.is_admin AND u.deleted_at IS NULL AND c.user_id <> ?
                 FOR UPDATE OF c",
            );
            $stmt->execute([$commentId, $reporterId]);
            $comment = $stmt->fetch();
            $reporter = $this->pdo->prepare(
                'SELECT count(r.comment_id) AS today, coalesce(u.banned_until > to_timestamp(?), false) AS banned
                 FROM app_user u LEFT JOIN comment_report r ON r.user_id = u.id AND r.created_at > to_timestamp(?)
                 WHERE u.id = ? AND u.deleted_at IS NULL GROUP BY u.id, u.banned_until',
            );
            $reporter->execute([$now, $now - 86400, $reporterId]);
            $by = $reporter->fetch();
            if (!is_array($comment) || !is_array($by) || Row::bool($by, 'banned')) {
                $this->pdo->rollBack();

                return 'not-found';
            }
            if (Row::int($by, 'today') >= self::REPORTS_PER_DAY) {
                $this->pdo->rollBack();

                return 'limit';
            }

            $author = Row::int($comment, 'user_id');
            // A reader's further reports against the same author, while one is still open,
            // don't count again: one reader alone mustn't pile up the author's count.
            $known = $this->pdo->prepare(
                'SELECT EXISTS (SELECT 1 FROM comment_report r JOIN comment c ON c.id = r.comment_id WHERE r.user_id = ? AND c.user_id = ?) AS known',
            );
            $known->execute([$reporterId, $author]);
            $knownRow = $known->fetch();
            $newReporter = !(is_array($knownRow) && Row::bool($knownRow, 'known'));

            $insert = $this->pdo->prepare(
                'INSERT INTO comment_report (comment_id, user_id, created_at) VALUES (?, ?, to_timestamp(?)) ON CONFLICT DO NOTHING',
            );
            $insert->execute([$commentId, $reporterId, $now]);
            if ($insert->rowCount() === 0) {
                $this->pdo->rollBack();

                return 'already';
            }
            if ($newReporter) {
                $this->record($author, 'reported');
            }
            if (!Row::bool($comment, 'trusted') && $this->reportCount($commentId) >= self::REPORTS_TO_HOLD) {
                $this->pdo->prepare("UPDATE comment SET state = 'held' WHERE id = ?")->execute([$commentId]);
            }
            $this->pdo->commit();
        } catch (\Throwable $e) {
            $this->pdo->rollBack();

            throw $e;
        }

        return 'reported';
    }

    /**
     * The admin keeps a reported comment: the reports go.
     */
    public function dismissReports(int $commentId): void
    {
        $this->pdo->prepare('DELETE FROM comment_report WHERE comment_id = ?')->execute([$commentId]);
    }

    /**
     * For the queue: visible comments that readers reported, most reported first.
     *
     * @return list<array{id: int, body: string, createdAt: int, author: string, authorId: int|null, authorDeleted: bool, trusted: bool, slug: string, title: string, reports: int}>
     */
    public function reported(int $limit): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT c.id, c.body, EXTRACT(EPOCH FROM c.created_at)::bigint AS created_at, c.user_id,
                    coalesce(u.display_name, '[deleted user]') AS author, coalesce(u.deleted_at IS NOT NULL, true) AS author_deleted,
                    coalesce(u.trusted, false) AS trusted, a.slug, a.title, r.reports
             FROM (SELECT comment_id, count(*) AS reports, max(created_at) AS latest FROM comment_report GROUP BY comment_id) r
             JOIN comment c ON c.id = r.comment_id JOIN article a ON a.id = c.article_id LEFT JOIN app_user u ON u.id = c.user_id
             WHERE c.state = 'visible' ORDER BY r.reports DESC, r.latest DESC LIMIT ?",
        );
        $stmt->execute([$limit]);
        $rows = [];
        foreach ($stmt->fetchAll() as $row) {
            if (is_array($row)) {
                $rows[] = [
                    'id' => Row::int($row, 'id'),
                    'body' => Row::str($row, 'body'),
                    'createdAt' => Row::int($row, 'created_at'),
                    'author' => Row::str($row, 'author'),
                    'authorId' => Row::intOrNull($row, 'user_id'),
                    'authorDeleted' => Row::bool($row, 'author_deleted'),
                    'trusted' => Row::bool($row, 'trusted'),
                    'slug' => Row::str($row, 'slug'),
                    'title' => Row::str($row, 'title'),
                    'reports' => Row::int($row, 'reports'),
                ];
            }
        }

        return $rows;
    }

    /**
     * The counts of every account with anything counted in the last $days, or of the
     * one account that signs in with this NETWORK XXIII ID. $centralOnly leaves out
     * accounts without a NETWORK XXIII login.
     *
     * @return list<array{userId: int, name: string, created: int, centralId: string|null, counts: array<string, int>}>
     */
    public function counts(int $days, ?string $centralId = null, bool $centralOnly = false): array
    {
        $kinds = implode(', ', array_map(static fn(string $kind): string => "count(*) FILTER (WHERE e.kind = '$kind') AS \"$kind\"", self::KINDS));
        $stmt = $this->pdo->prepare(
            "SELECT u.id, u.display_name, EXTRACT(EPOCH FROM u.created_at)::bigint AS created, i.subject, $kinds
             FROM app_user u
             LEFT JOIN user_identity i ON i.user_id = u.id AND i.provider = 'networkxxiii'
             LEFT JOIN moderation_event e ON e.user_id = u.id AND e.created_at > to_timestamp(?)
             WHERE NOT u.is_admin AND u.deleted_at IS NULL AND (?::text IS NULL OR i.subject = ?::text)
               AND (i.subject IS NOT NULL OR NOT ?::boolean)
             GROUP BY u.id, u.display_name, u.created_at, i.subject
             HAVING ?::text IS NOT NULL OR count(e.id) > 0
             ORDER BY count(e.id) DESC, u.id",
        );
        $stmt->execute([$this->clock->now() - $days * 86400, $centralId, $centralId, $centralOnly ? 'true' : 'false', $centralId]);
        $rows = [];
        foreach ($stmt->fetchAll() as $row) {
            if (is_array($row)) {
                $counts = [];
                foreach (self::KINDS as $kind) {
                    $counts[$kind] = Row::int($row, $kind);
                }
                $rows[] = [
                    'userId' => Row::int($row, 'id'),
                    'name' => Row::str($row, 'display_name'),
                    'created' => Row::int($row, 'created'),
                    'centralId' => is_string($row['subject'] ?? null) ? $row['subject'] : null,
                    'counts' => $counts,
                ];
            }
        }

        return $rows;
    }

    private function reportCount(int $commentId): int
    {
        $stmt = $this->pdo->prepare('SELECT count(*) FROM comment_report WHERE comment_id = ?');
        $stmt->execute([$commentId]);

        return (int) $stmt->fetchColumn();
    }
}
