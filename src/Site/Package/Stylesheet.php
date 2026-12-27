<?php

declare(strict_types=1);

namespace Edict\Site\Package;

use Edict\Site\Accent;

/**
 * Checks a theme's stylesheet. It may lay out and colour the pages as it likes, as the
 * built-in themes do, but it loads nothing except fonts from its own package. The
 * browser enforces the same through the pages' Content-Security-Policy.
 */
final readonly class Stylesheet
{
    private const MAX_BYTES = 256_000;
    /** Rules and functions that load something, other than url(). */
    private const LOADERS = '~@import|@namespace|\b(?:url|src|image|image-set|cross-fade|element|paint)\s*\(~i';

    /**
     * @param list<string> $problems
     * @param array{light: string, dark: string}|null $backgrounds
     * @param array{light: string, dark: string}|null $headerBackgrounds
     */
    private function __construct(public array $problems, public ?array $backgrounds, public ?array $headerBackgrounds) {}

    /**
     * @param list<string> $fonts the font files in the package
     */
    public static function check(string $css, array $fonts): self
    {
        if (strlen($css) > self::MAX_BYTES || preg_match('//u', $css) !== 1 || str_contains($css, "\0")) {
            return new self(['theme.css must be UTF-8 text of up to 250 KB.'], null, null);
        }

        $problems = [];
        // One pass from left to right, as a browser reads it, so that a comment in a
        // string or a string in a comment can't hide anything from the checks below.
        $bare = preg_replace_callback(
            '~/\*.*?\*/|\burl\(\s*(["\']?)([^"\'()\\\\\s]*)\1\s*\)|"(?:[^"\\\\\n]|\\\\.)*+"|\'(?:[^\'\\\\\n]|\\\\.)*+\'~is',
            static function (array $match) use ($fonts, &$problems): string {
                if (!isset($match[2])) {
                    return str_starts_with($match[0], '/*') ? ' ' : '""';
                }
                $path = str_starts_with($match[2], './') ? substr($match[2], 2) : $match[2];
                if (!in_array($path, $fonts, true)) {
                    $problems[] = 'theme.css loads “' . mb_strimwidth($match[2], 0, 80, '…') . '”, which is not a font in this package.';
                }

                return ' ';
            },
            $css,
        );
        if ($bare === null) {
            return new self(['theme.css could not be read.'], null, null);
        }
        if (preg_match(self::LOADERS, $bare, $found) === 1) {
            $problems[] = 'theme.css uses “' . $found[0] . '”. A theme can load only its own fonts, with url().';
        }
        if (str_contains($bare, '\\')) {
            $problems[] = 'theme.css has a backslash outside quotation marks.';
        }
        if (str_contains($bare, '/*') || str_contains(str_replace('""', '', $bare), '"') || str_contains($bare, "'")) {
            $problems[] = 'theme.css has a comment or a quotation that never ends.';
        }

        $backgrounds = self::colours($bare, 'bg');
        if ($backgrounds === null) {
            $problems[] = 'theme.css must set --bg to a colour such as #ffffff once, or twice: first for light, then for dark.';
        }

        return new self($problems, $backgrounds, self::colours($bare, 'header-bg'));
    }

    /**
     * @return array{light: string, dark: string}|null
     */
    private static function colours(string $css, string $name): ?array
    {
        preg_match_all('~(?<![\w-])--' . $name . ':\s*(#[0-9a-fA-F]{3,6})\s*[;}]~', $css, $found);
        $colours = array_filter(array_map(Accent::parse(...), $found[1]), is_string(...));
        if (count($colours) !== count($found[1]) || !in_array(count($colours), [1, 2], true)) {
            return null;
        }

        return ['light' => $colours[0], 'dark' => $colours[1] ?? $colours[0]];
    }
}
