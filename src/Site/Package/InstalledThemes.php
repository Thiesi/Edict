<?php

declare(strict_types=1);

namespace Edict\Site\Package;

use Edict\Database\Row;
use Edict\Services;

/**
 * The themes the admin uploaded, in the database. Their descriptions are read once per
 * request, and only when a page needs a theme that isn't one of Edict's own.
 *
 * @phpstan-import-type Mark from ThemePackage
 * @phpstan-import-type Colours from ThemePackage
 *
 * @phpstan-type Installed array{name: string, character: string, version: string, revision: string, backgrounds: Colours, headerBackgrounds: Colours|null, mark: Mark|null, icons: bool}
 */
final class InstalledThemes
{
    public const MAX = 5;

    /** @var array<string, Installed>|null */
    private ?array $all = null;

    /** Services rather than the connection, so that a page in one of Edict's own themes opens none for this. */
    public function __construct(private readonly Services $services) {}

    /**
     * @return array<string, Installed> by id
     */
    public function all(): array
    {
        if ($this->all === null) {
            $this->all = [];
            $stmt = $this->pdo()->query('SELECT id, revision, manifest::text AS manifest FROM theme_package ORDER BY id');
            foreach ($stmt === false ? [] : $stmt->fetchAll() as $row) {
                if (is_array($row)) {
                    /** @var array{name: string, character: string, version: string, backgrounds: Colours, headerBackgrounds: Colours|null, mark: Mark|null, icons: bool} $manifest written by store(), from a checked package */
                    $manifest = json_decode(Row::str($row, 'manifest'), true, 8, JSON_THROW_ON_ERROR);
                    $this->all[Row::str($row, 'id')] = $manifest + ['revision' => Row::str($row, 'revision')];
                }
            }
        }

        return $this->all;
    }

    /**
     * Installs a theme, or replaces the one with the same id.
     *
     * @throws ThemeRefused
     */
    public function store(ThemePackage $package): void
    {
        $this->all = null;
        if (!isset($this->all()[$package->id]) && count($this->all()) >= self::MAX) {
            throw new ThemeRefused(['There are already ' . self::MAX . ' uploaded themes. Please remove one first.']);
        }

        $pdo = $this->pdo();
        $pdo->beginTransaction();

        try {
            $pdo->prepare('DELETE FROM theme_package WHERE id = ?')->execute([$package->id]);
            $pdo->prepare('INSERT INTO theme_package (id, revision, manifest) VALUES (?, ?, ?::jsonb)')->execute([
                $package->id,
                $package->revision,
                json_encode([
                    'name' => $package->name,
                    'character' => $package->about,
                    'version' => $package->version,
                    'backgrounds' => $package->backgrounds,
                    'headerBackgrounds' => $package->headerBackgrounds,
                    'mark' => $package->mark,
                    'icons' => $package->icons,
                ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            ]);
            $insert = $pdo->prepare("INSERT INTO theme_package_file (theme_id, path, content) VALUES (?, ?, decode(?, 'base64'))");
            foreach ($package->files as $path => $content) {
                $insert->execute([$package->id, $path, base64_encode($content)]);
            }
            $pdo->commit();
        } catch (\Throwable $e) {
            $pdo->rollBack();

            throw $e;
        } finally {
            $this->all = null;
        }
    }

    public function remove(string $id): void
    {
        $this->pdo()->prepare('DELETE FROM theme_package WHERE id = ?')->execute([$id]);
        $this->all = null;
    }

    /**
     * A file of the theme as it is now, or null. An old revision's address finds nothing,
     * so what a browser caches under an address never changes.
     */
    public function file(string $id, string $revision, string $path): ?string
    {
        $stmt = $this->pdo()->prepare(
            "SELECT encode(f.content, 'base64') AS content
             FROM theme_package p JOIN theme_package_file f ON f.theme_id = p.id
             WHERE p.id = ? AND p.revision = ? AND f.path = ?",
        );
        $stmt->execute([$id, $revision, $path]);
        $row = $stmt->fetch();
        $content = is_array($row) ? base64_decode(Row::str($row, 'content'), false) : false;

        return $content === false ? null : $content;
    }

    private function pdo(): \PDO
    {
        return $this->services->get(\PDO::class);
    }
}
