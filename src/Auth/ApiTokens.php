<?php

declare(strict_types=1);

namespace Edict\Auth;

use Edict\Clock;
use Edict\Content\ArticleDate;
use Edict\Database\Row;

/**
 * Access tokens for the article API. The token is 32 random bytes, shown once, and only
 * its SHA-256 is stored, as for sessions and preview links. A token is no way into the
 * admin: it opens /api/ and nothing else.
 */
final readonly class ApiTokens
{
    public const DAYS = 365;
    public const MAX_NAME_LENGTH = 64;
    /** Says what it is, so that a leaked one is recognised, by people and by secret scanners. */
    private const PREFIX = 'edict_';

    public function __construct(private \PDO $pdo, private Clock $clock) {}

    /**
     * @return string the token, which can't be shown again
     *
     * @throws \InvalidArgumentException for an unusable name
     */
    public function create(int $userId, string $name, bool $mayPublish): string
    {
        $clean = self::cleanName($name) ?? throw new \InvalidArgumentException('Unusable token name');
        $token = self::PREFIX . rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $now = $this->clock->now();
        $this->pdo->prepare(
            'INSERT INTO api_token (user_id, name, token_hash, may_publish, created_at, expires_at)
             VALUES (?, ?, ?, ?, to_timestamp(?), to_timestamp(?))',
        )->execute([$userId, $clean, self::hash($token), $mayPublish ? 'true' : 'false', $now, $now + self::DAYS * 86400]);

        return $token;
    }

    /**
     * @return ApiToken|null null for a token that is unknown, revoked or expired, or
     *                       whose owner is no longer the admin. The caller can't tell which.
     */
    public function use(#[\SensitiveParameter] string $token): ?ApiToken
    {
        $now = $this->clock->now();
        $stmt = $this->pdo->prepare(
            'UPDATE api_token t SET last_used_at = to_timestamp(?) FROM app_user u
             WHERE t.token_hash = ? AND t.expires_at > to_timestamp(?) AND u.id = t.user_id AND u.is_admin AND u.deleted_at IS NULL
             RETURNING t.id, t.name, t.may_publish',
        );
        $stmt->execute([$now, self::hash($token), $now]);
        $row = $stmt->fetch();

        return is_array($row) ? new ApiToken(Row::int($row, 'id'), Row::str($row, 'name'), Row::bool($row, 'may_publish')) : null;
    }

    /**
     * @return list<array{id: int, name: string, may_publish: bool, expired: bool, created: string, expires: string, last_used: string|null}>
     */
    public function all(int $userId): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT id, name, may_publish, EXTRACT(EPOCH FROM created_at)::bigint AS created_at,
                    EXTRACT(EPOCH FROM expires_at)::bigint AS expires_at, EXTRACT(EPOCH FROM last_used_at)::bigint AS last_used_at
             FROM api_token WHERE user_id = ? ORDER BY id',
        );
        $stmt->execute([$userId]);
        $tokens = [];
        foreach ($stmt->fetchAll() as $row) {
            if (is_array($row)) {
                $used = Row::intOrNull($row, 'last_used_at');
                $tokens[] = [
                    'id' => Row::int($row, 'id'),
                    'name' => Row::str($row, 'name'),
                    'may_publish' => Row::bool($row, 'may_publish'),
                    'expired' => Row::int($row, 'expires_at') <= $this->clock->now(),
                    'created' => ArticleDate::adminDateTime(Row::int($row, 'created_at')),
                    'expires' => ArticleDate::adminDateTime(Row::int($row, 'expires_at')),
                    'last_used' => $used === null ? null : ArticleDate::adminDateTime($used),
                ];
            }
        }

        return $tokens;
    }

    /**
     * @return string|null the revoked token's name
     */
    public function revoke(int $userId, int $id): ?string
    {
        $stmt = $this->pdo->prepare('DELETE FROM api_token WHERE id = ? AND user_id = ? RETURNING name');
        $stmt->execute([$id, $userId]);
        $name = $stmt->fetchColumn();

        return is_string($name) ? $name : null;
    }

    public static function cleanName(string $name): ?string
    {
        $clean = Accounts::cleanName($name);

        return $clean === null || mb_strlen($clean) > self::MAX_NAME_LENGTH ? null : $clean;
    }

    private static function hash(#[\SensitiveParameter] string $token): string
    {
        return hash('sha256', $token);
    }
}
