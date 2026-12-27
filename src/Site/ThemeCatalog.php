<?php

declare(strict_types=1);

namespace Edict\Site;

use Edict\Config;
use Edict\Site\Package\InstalledThemes;
use Edict\Site\Package\ThemePackage;

/**
 * Every theme this site can wear: Edict's own (Themes) and the uploaded ones. Edict's
 * own are answered without the database.
 *
 * @phpstan-import-type Mark from ThemePackage
 * @phpstan-import-type Colours from ThemePackage
 */
final readonly class ThemeCatalog
{
    public function __construct(private InstalledThemes $installed, private Config $config) {}

    public function exists(string $id): bool
    {
        return Themes::exists($id) || isset($this->installed->all()[$id]);
    }

    /**
     * @return array<string, array{name: string, character: string, version: string|null}> Edict's own first; the version only for uploaded ones
     */
    public function all(): array
    {
        $all = array_map(static fn(array $theme): array => $theme + ['version' => null], Themes::ALL);
        foreach ($this->installed->all() as $id => $theme) {
            $all[$id] ??= ['name' => $theme['name'], 'character' => $theme['character'], 'version' => $theme['version']];
        }

        return $all;
    }

    public function name(string $id): string
    {
        return Themes::ALL[$id]['name'] ?? $this->installed->all()[$id]['name'] ?? $id;
    }

    /** The address of the theme's stylesheet. */
    public function stylesheet(string $id): string
    {
        return Themes::exists($id)
            ? '/assets/build/themes/' . $id . '.css?v=' . $this->config->release()
            : $this->address($id, 'theme.css');
    }

    /** Changes when an uploaded theme does; Edict's own change with the release. */
    public function revision(string $id): string
    {
        return Themes::exists($id) ? '' : $this->installed->all()[$id]['revision'] ?? '';
    }

    /**
     * @return Colours|null
     */
    public function backgrounds(string $id): ?array
    {
        return Themes::BACKGROUNDS[$id] ?? $this->installed->all()[$id]['backgrounds'] ?? null;
    }

    /**
     * What sits behind the header: its own background, or the page's.
     *
     * @return Colours|null
     */
    public function headerBackgrounds(string $id): ?array
    {
        return Themes::headerBackgrounds($id) ?? $this->installed->all()[$id]['headerBackgrounds'] ?? $this->backgrounds($id);
    }

    /**
     * The theme's own site icon, or null: then Edict's seal stands in.
     *
     * @return array{svg: string, png: string, touch: string}|null
     */
    public function icons(string $id): ?array
    {
        if (Themes::exists($id)) {
            $icons = Themes::icons($id, $this->config->projectDir . '/public');

            return $icons === null ? null : array_map(fn(string $path): string => $path . '?v=' . $this->config->release(), $icons);
        }
        if (!($this->installed->all()[$id]['icons'] ?? false)) {
            return null;
        }

        return array_map(fn(string $file): string => $this->address($id, $file), Themes::ICON_FILES);
    }

    /**
     * A mark the theme puts in the header, for a site that belongs to something larger:
     * linked to where it belongs, and beside it `home`, a word for this site instead of a
     * title that would only repeat the mark. The admin's own logo comes first.
     *
     * @return array{src: string, href: string, alt: string, width: int, height: int, home: string}|null
     */
    public function mark(string $id): ?array
    {
        $mark = Themes::exists($id) ? null : $this->installed->all()[$id]['mark'] ?? null;

        return $mark === null ? null : ['src' => $this->address($id, 'mark.svg')] + $mark;
    }

    private function address(string $id, string $file): string
    {
        return '/themes/' . $id . '/' . $this->revision($id) . '/' . $file;
    }
}
