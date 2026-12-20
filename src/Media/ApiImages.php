<?php

declare(strict_types=1);

namespace Edict\Media;

use Edict\Clock;
use Edict\Content\Body;
use Edict\Database\Row;

/**
 * Images uploaded through the API, and which of them a token may put into a text: those
 * uploaded for its own author. It can't find out about or use anything else that is stored,
 * except for what the admin has already put into the same article.
 */
final readonly class ApiImages
{
    public const MAX_BYTES = 20_000_000;
    /** Images no article shows. A program gone wrong stops here, not when the storage is full. */
    public const MAX_UNUSED = 50;

    private const KINDS = ['image' => ['image'], 'gallery' => ['image'], 'player' => ['audio', 'video'], 'file' => ['file']];

    public function __construct(
        private \PDO $pdo,
        private MediaLibrary $library,
        private MediaInventory $inventory,
        private Clock $clock,
    ) {}

    /**
     * @param resource $stream
     *
     * @return array<string, mixed> the media row
     *
     * @throws MediaError
     */
    public function store(string $name, int $bytes, $stream, ?int $authorId): array
    {
        if ($bytes > self::MAX_BYTES) {
            throw new MediaError('Images can be up to ' . MediaInventory::human(self::MAX_BYTES) . ' here.');
        }
        // Looked at before anything is stored: the library would take any file.
        $head = (string) fread($stream, FileType::HEAD_BYTES);
        rewind($stream);
        if (FileType::ofHead($head)['kind'] !== 'image') {
            throw new MediaError('This is no image. Send the file itself as the request’s body: PNG, JPEG, WebP, AVIF, GIF or HEIC.');
        }
        if ($this->unused($authorId) >= self::MAX_UNUSED) {
            throw new MediaError(self::MAX_UNUSED . ' uploaded images are in no article. Use them, or ask the admin to delete them in the media library.');
        }

        $media = $this->library->importStream($name, $bytes, $stream);
        $this->pdo->prepare('INSERT INTO api_image (media_id, author_id, created_at) VALUES (?, ?, to_timestamp(?)) ON CONFLICT DO NOTHING')
            ->execute([$media['id'], $authorId, $this->clock->now()]);

        return $media;
    }

    /**
     * @return array<string, mixed>|null the media row, or null unless it was uploaded for this author
     */
    public function find(int $id, ?int $authorId): ?array
    {
        return $this->of($authorId, [$id]) === [] ? null : $this->library->find($id);
    }

    /**
     * Why a token may not give its article this text, if it may not.
     *
     * @param array<mixed> $body the new text
     * @param array<mixed> $current the text as it is
     */
    public function problem(array $body, array $current, ?int $authorId): ?string
    {
        $there = Body::mediaIds($current);
        $own = $this->of($authorId, Body::mediaIds($body));
        foreach (Body::media($body) as ['type' => $type, 'id' => $id, 'alt' => $alt]) {
            $isNew = !in_array($id, $there, true);
            if ($isNew && !in_array($id, $own, true)) {
                return "There is no image $id among those this token can use. Upload it first.";
            }
            $media = $this->library->find($id);
            if ($media === null) {
                continue; // Deleted by the admin: readers see nothing there, before and after.
            }
            if (!in_array($media['kind'], self::KINDS[$type] ?? [], true)) {
                return "$id is no " . ($type === 'gallery' ? 'image' : $type) . '. Name it as “' . match ($media['kind']) {
                    'image' => 'image',
                    'file' => 'file',
                    default => 'player',
                } . ":{$id}”.";
            }
            if ($isNew && $media['status'] === 'failed') {
                return "Image $id can’t be shown: " . (is_string($media['error']) ? $media['error'] : 'it could not be processed.');
            }
            if ($isNew && trim($alt) === '') {
                return "Image $id has no description. Say between the brackets what it shows, for readers who can’t see it: ![What it shows](image:$id).";
            }
        }

        return null;
    }

    /**
     * What the new text would lose although it isn't this token's to remove.
     *
     * @param array<mixed> $body the new text
     * @param array<mixed> $current the text as it is
     *
     * @return list<int>
     */
    public function lost(array $body, array $current, ?int $authorId): array
    {
        $gone = array_values(array_diff(Body::mediaIds($current), Body::mediaIds($body)));
        $others = array_diff($gone, $this->of($authorId, $gone));

        // What the admin has deleted shows nothing any more, so it can go.
        return array_values(array_filter($others, fn(int $id): bool => $this->library->find($id) !== null));
    }

    private function unused(?int $authorId): int
    {
        return count($this->inventory->unusedOf($this->of($authorId)));
    }

    /**
     * @param list<int>|null $among null for all
     *
     * @return list<int> the IDs of the images uploaded for this author
     */
    private function of(?int $authorId, ?array $among = null): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT media_id FROM api_image WHERE author_id IS NOT DISTINCT FROM ?::bigint AND (?::bigint[] IS NULL OR media_id = ANY(?::bigint[]))',
        );
        $list = $among === null ? null : '{' . implode(',', $among) . '}';
        $stmt->execute([$authorId, $list, $list]);
        $ids = [];
        foreach ($stmt->fetchAll() as $row) {
            if (is_array($row)) {
                $ids[] = Row::int($row, 'media_id');
            }
        }

        return $ids;
    }
}
