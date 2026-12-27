<?php

declare(strict_types=1);

namespace Edict\Site\Package;

use Edict\Site\Themes;

/**
 * A theme from outside the release: the files of an uploaded package, checked. A theme
 * is a look and nothing more: a stylesheet, fonts, a site icon and a mark for the
 * header. No scripts, no templates, nothing loaded from elsewhere. docs/THEMES.md
 * describes the format.
 *
 * @phpstan-type Mark array{href: string, alt: string, width: int, height: int, home: string}
 * @phpstan-type Colours array{light: string, dark: string}
 */
final readonly class ThemePackage
{
    private const FORMAT = 1;
    private const KEYS = ['format', 'id', 'name', 'version', 'about', 'mark'];
    private const MARK_KEYS = ['href', 'alt', 'width', 'height', 'home'];
    private const FONT = '~^fonts/[a-z0-9][a-z0-9._-]{0,60}\.woff2$~D';
    private const LICENCE = '~^fonts/[A-Za-z0-9][A-Za-z0-9._-]{0,60}\.txt$~D';
    private const MAX_PICTURE = 200_000;

    /** What each kind of file is served as. */
    public const TYPES = ['css' => 'text/css; charset=utf-8', 'woff2' => 'font/woff2', 'txt' => 'text/plain; charset=utf-8', 'svg' => 'image/svg+xml', 'png' => 'image/png'];

    /**
     * @param Colours $backgrounds
     * @param Colours|null $headerBackgrounds
     * @param Mark|null $mark
     * @param array<string, string> $files content by path, without theme.json
     */
    private function __construct(
        public string $id,
        public string $name,
        public string $version,
        public string $about,
        public array $backgrounds,
        public ?array $headerBackgrounds,
        public ?array $mark,
        public bool $icons,
        public array $files,
        public string $revision,
    ) {}

    /**
     * @param array<array-key, string> $files content by path, as in the package; PHP makes a number of a name like "1"
     *
     * @throws ThemeRefused
     */
    public static function fromFiles(array $files): self
    {
        $manifest = json_decode($files['theme.json'] ?? '', true, 8);
        if (!is_array($manifest) || ($manifest !== [] && array_is_list($manifest))) {
            throw new ThemeRefused([isset($files['theme.json'])
                ? 'theme.json is not valid JSON.'
                : 'There is no theme.json at the top of the package. Zip the files themselves, not the folder they are in.']);
        }
        unset($files['theme.json']);
        ksort($files);

        $problems = [];
        if (($manifest['format'] ?? null) !== self::FORMAT) {
            $problems[] = 'theme.json: “format” must be 1.';
        }
        foreach (array_diff(array_map(strval(...), array_keys($manifest)), self::KEYS) as $key) {
            $problems[] = 'theme.json: “' . self::short($key) . '” is not known.';
        }
        $id = $manifest['id'] ?? null;
        if (!is_string($id) || preg_match('~^[a-z][a-z0-9-]{1,30}$~D', $id) !== 1) {
            $problems[] = 'theme.json: “id” must be 2 to 31 lower-case letters, digits or hyphens, starting with a letter.';
            $id = '';
        } elseif (Themes::exists($id)) {
            $problems[] = "theme.json: “{$id}” is one of Edict’s own themes. Please choose another “id”.";
        }
        $name = self::text($manifest, 'name', 40, $problems);
        $version = self::text($manifest, 'version', 20, $problems);
        $about = self::text($manifest, 'about', 300, $problems, optional: true);

        $fonts = [];
        $licences = 0;
        foreach ($files as $path => $content) {
            $path = (string) $path;
            if (preg_match(self::FONT, $path) === 1) {
                $fonts[] = $path;
                if (!str_starts_with($content, 'wOF2')) {
                    $problems[] = "$path is not a WOFF2 font.";
                }
            } elseif (preg_match(self::LICENCE, $path) === 1) {
                ++$licences;
                if (preg_match('//u', $content) !== 1) {
                    $problems[] = "$path must be UTF-8 text.";
                }
            } elseif (!in_array($path, ['theme.css', 'mark.svg', ...array_values(Themes::ICON_FILES)], true)) {
                $problems[] = 'The package can’t hold “' . self::short($path) . '”.';
            }
        }
        if ($fonts !== [] && $licences === 0) {
            $problems[] = 'Fonts need their licence with them, as a .txt file in fonts/.';
        }

        $css = Stylesheet::check($files['theme.css'] ?? '', $fonts);
        $problems = [...$problems, ...(isset($files['theme.css']) ? $css->problems : ['There is no theme.css.'])];

        $mark = self::mark($manifest['mark'] ?? null, isset($files['mark.svg']), $problems);
        $icons = array_filter(Themes::ICON_FILES, static fn(string $file): bool => isset($files[$file]));
        if ($icons !== [] && count($icons) !== count(Themes::ICON_FILES)) {
            $problems[] = 'A site icon needs all of ' . implode(', ', Themes::ICON_FILES) . '.';
        }
        foreach (['mark.svg', 'favicon.svg'] as $file) {
            if (isset($files[$file]) && !self::isPlainSvg($files[$file])) {
                $problems[] = "$file must be a plain SVG of up to 200 KB: no scripts, no event handlers, nothing loaded from elsewhere.";
            }
        }
        foreach (['icon-192.png' => 192, 'apple-touch-icon.png' => 180] as $file => $size) {
            if (!isset($files[$file])) {
                continue;
            }
            $info = strlen($files[$file]) > self::MAX_PICTURE ? false : @getimagesizefromstring($files[$file]);
            if ($info === false || $info[0] !== $size || $info[1] !== $size || $info[2] !== IMAGETYPE_PNG) {
                $problems[] = "$file must be a PNG of $size × $size pixels.";
            }
        }

        if ($problems !== [] || $css->backgrounds === null) {
            throw new ThemeRefused($problems);
        }

        $hash = hash_init('sha256');
        hash_update($hash, json_encode([$id, $name, $version, $about, $mark], JSON_THROW_ON_ERROR));
        foreach ($files as $path => $content) {
            hash_update($hash, "\0$path\0" . hash('sha256', $content));
        }

        return new self($id, $name, $version, $about, $css->backgrounds, $css->headerBackgrounds, $mark, $icons !== [], $files, substr(hash_final($hash), 0, 16));
    }

    /**
     * @param array<mixed> $manifest
     * @param list<string> $problems
     */
    private static function text(array $manifest, string $key, int $max, array &$problems, bool $optional = false, string $where = ''): string
    {
        $value = $manifest[$key] ?? ($optional ? '' : null);
        if (is_string($value) && ($value !== '' || $optional) && preg_match('~^\P{C}{0,' . $max . '}$~uD', $value) === 1 && trim($value) === $value) {
            return $value;
        }
        $problems[] = "theme.json: “{$where}{$key}” must be one line of text with up to $max characters.";

        return '';
    }

    /**
     * @param list<string> $problems
     *
     * @return Mark|null
     */
    private static function mark(mixed $mark, bool $hasFile, array &$problems): ?array
    {
        if ($mark === null && !$hasFile) {
            return null;
        }
        if (!is_array($mark) || !$hasFile) {
            $problems[] = 'A mark for the header needs both mark.svg and “mark” in theme.json.';

            return null;
        }
        foreach (array_diff(array_map(strval(...), array_keys($mark)), self::MARK_KEYS) as $key) {
            $problems[] = 'theme.json: “mark.' . self::short($key) . '” is not known.';
        }
        $href = $mark['href'] ?? null;
        if (!is_string($href) || strlen($href) > 500 || preg_match('~^https://[a-z0-9.-]+(?::\d+)?(?:[/?#][!-\~]*)?$~iD', $href) !== 1) {
            $problems[] = 'theme.json: “mark.href” must be an https:// address.';
            $href = '';
        }
        $size = [];
        foreach (['width', 'height'] as $side) {
            $size[$side] = $mark[$side] ?? null;
            if (!is_int($size[$side]) || $size[$side] < 1 || $size[$side] > 1200) {
                $problems[] = "theme.json: “mark.{$side}” must be a whole number of pixels from 1 to 1200.";
                $size[$side] = 1;
            }
        }

        return [
            'href' => $href,
            'alt' => self::text($mark, 'alt', 100, $problems, where: 'mark.'),
            'width' => $size['width'],
            'height' => $size['height'],
            'home' => self::text($mark, 'home', 60, $problems, optional: true, where: 'mark.'),
        ];
    }

    /**
     * Shown as an image, an SVG can't run anything. Opened by itself it could, so it is
     * also served with a policy that forbids it; this check keeps such files out at all.
     */
    private static function isPlainSvg(string $svg): bool
    {
        $start = preg_replace('~^(?:<\?xml[^>]*>|\s|<!--.*?-->)+~s', '', $svg) ?? '';

        return strlen($svg) <= self::MAX_PICTURE
            && preg_match('//u', $svg) === 1
            && preg_match('~^<svg[\s>]~', $start) === 1
            && preg_match('~<!DOCTYPE|<!ENTITY|<\?xml-stylesheet|<\s*(?:[\w-]+:)?(?:script|foreignObject|iframe|image|a|animate|set)\b|[\s"\'/]on[a-z]+\s*=|@import|javascript:~i', $svg) !== 1
            // References only within the file.
            && preg_match('~(?:href|src)\s*+=\s*+(?!["\']#)~i', $svg) !== 1
            && preg_match('~url\(\s*+["\']?(?!["\']?#)~i', $svg) !== 1;
    }

    private static function short(string $text): string
    {
        return mb_strimwidth(mb_scrub($text), 0, 60, '…');
    }
}
