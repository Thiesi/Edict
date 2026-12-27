<?php

declare(strict_types=1);

namespace Edict\Site;

/**
 * The themes in this release. Each is a folder in themes/ with its stylesheet and
 * fonts, built into public/assets/build/themes/. New themes arrive as code.
 */
final class Themes
{
    public const DEFAULT = 'decree';

    /** @var array<string, array{name: string, character: string}> */
    public const ALL = [
        'decree' => ['name' => 'Decree', 'character' => 'Edict’s own identity: heraldic, deep colour with a gold accent, formal serif headings.'],
        'broadsheet' => ['name' => 'Broadsheet', 'character' => 'A newspaper: strong rules, a dense multi-column home page, classic serif type.'],
        'quiet' => ['name' => 'Quiet', 'character' => 'Minimal: one column, lots of white space, nothing competes with the text.'],
        'almanac' => ['name' => 'Almanac', 'character' => 'Warm paper, a notebook feel, generous margins, friendly old-style type.'],
        'terminal' => ['name' => 'Terminal', 'character' => 'Monospace and retro: phosphor green in the dark, for the nerdy articles.'],
        'zine' => ['name' => 'Zine', 'character' => 'Loud: big type, high contrast, an asymmetrical layout, unapologetic colour.'],
        'blueprint' => ['name' => 'Blueprint', 'character' => 'A drawing sheet: grid paper, a title block, numbered sections and figures. For how-it-works writing.'],
        'gallery' => ['name' => 'Gallery', 'character' => 'Pictures first: a wall of covers, wide images, type the size of a wall label. Posts without a picture hang as labels.'],
        'station' => ['name' => 'Station', 'character' => 'NETWORK XXIII’s own look: near-black steel, the network’s mark and type. Dark only, as on the station.'],
    ];

    /**
     * Each theme's page background, light and dark, as in its theme.css. The admin's
     * accent colour is checked against these (see Accent); a test keeps them in step.
     *
     * @var array<string, array{light: string, dark: string}>
     */
    public const BACKGROUNDS = [
        'decree' => ['light' => '#f7f3ea', 'dark' => '#14121f'],
        'broadsheet' => ['light' => '#fbfaf6', 'dark' => '#161514'],
        'quiet' => ['light' => '#ffffff', 'dark' => '#141414'],
        'almanac' => ['light' => '#f5eedf', 'dark' => '#221e19'],
        'terminal' => ['light' => '#e9efe6', 'dark' => '#050805'],
        'zine' => ['light' => '#fffdf2', 'dark' => '#0d0d0d'],
        'blueprint' => ['light' => '#f3f6fb', 'dark' => '#0f2747'],
        'gallery' => ['light' => '#f2f1ee', 'dark' => '#121214'],
        // Dark in both, by the station's decision.
        'station' => ['light' => '#09090b', 'dark' => '#09090b'],
    ];

    /**
     * The header's background where a theme gives it one of its own, as in its
     * theme.css. An accent that reads well on the page can vanish on such a header,
     * so it is fitted a second time against these; the same test keeps them in step.
     *
     * @var array<string, array{light: string, dark: string}>
     */
    public const HEADER_BACKGROUNDS = [
        'decree' => ['light' => '#1d1a2e', 'dark' => '#0c0b14'],
        'zine' => ['light' => '#0d0d0d', 'dark' => '#ffe600'],
    ];

    /**
     * What sits behind the header in this theme: its own background, or the page's.
     *
     * @return array{light: string, dark: string}|null
     */
    public static function headerBackgrounds(string $id): ?array
    {
        return self::HEADER_BACKGROUNDS[$id] ?? self::BACKGROUNDS[$id] ?? null;
    }

    /** The files a theme's own site icon is made of, in public/assets/themes/<id>/. */
    public const ICON_FILES = ['svg' => 'favicon.svg', 'png' => 'icon-192.png', 'touch' => 'apple-touch-icon.png'];

    /**
     * The theme's own site icon, as addresses, or null when the theme has none (or only
     * part of one): then Edict's seal stands in.
     *
     * @return array{svg: string, png: string, touch: string}|null
     */
    public static function icons(string $id, string $publicDir): ?array
    {
        if (!self::exists($id)) {
            return null;
        }
        $icons = [];
        foreach (self::ICON_FILES as $key => $file) {
            if (!is_file($publicDir . '/assets/themes/' . $id . '/' . $file)) {
                return null;
            }
            $icons[$key] = '/assets/themes/' . $id . '/' . $file;
        }

        return $icons;
    }

    /**
     * A mark a theme brings in public/assets/themes/<id>/mark.svg, linked to where it
     * belongs: the station's theme carries the network's, as every station service does.
     * Beside it, `home` names this site in the header, where its title would only repeat
     * the mark. The admin's own logo comes first, and then the title stays.
     *
     * @var array<string, array{href: string, alt: string, width: int, height: int, home: string}>
     */
    public const MARKS = [
        'station' => ['href' => 'https://networkxxiii.de/', 'alt' => 'NETWORK XXIII station', 'width' => 150, 'height' => 48, 'home' => 'Edict'],
    ];

    /**
     * @return array{src: string, href: string, alt: string, width: int, height: int, home: string}|null
     */
    public static function mark(string $id, string $publicDir): ?array
    {
        $mark = self::MARKS[$id] ?? null;
        if ($mark === null || !self::exists($id) || !is_file($publicDir . '/assets/themes/' . $id . '/mark.svg')) {
            return null;
        }

        return ['src' => '/assets/themes/' . $id . '/mark.svg'] + $mark;
    }

    public static function exists(string $id): bool
    {
        return isset(self::ALL[$id]);
    }
}
