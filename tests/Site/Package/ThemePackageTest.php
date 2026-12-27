<?php

declare(strict_types=1);

namespace Edict\Tests\Site\Package;

use Edict\Site\Package\Stylesheet;
use Edict\Site\Package\ThemeArchive;
use Edict\Site\Package\ThemePackage;
use Edict\Site\Package\ThemeRefused;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;

final class ThemePackageTest extends TestCase
{
    private const FIXTURE = __DIR__ . '/../../fixtures/theme-harbour/';

    /**
     * @return array<string, string>
     */
    public static function harbour(): array
    {
        $files = [];
        foreach (['theme.json', 'theme.css', 'mark.svg'] as $file) {
            $files[$file] = (string) file_get_contents(self::FIXTURE . $file);
        }

        return $files;
    }

    /**
     * @param array<string, mixed> $changes
     */
    private static function manifest(array $changes): string
    {
        $manifest = json_decode(self::harbour()['theme.json'], true);
        self::assertIsArray($manifest);

        return json_encode(array_filter($changes + $manifest, static fn(mixed $value): bool => $value !== null), JSON_THROW_ON_ERROR);
    }

    /**
     * @param array<array-key, string> $files
     *
     * @return list<string>
     */
    private static function problems(array $files): array
    {
        try {
            ThemePackage::fromFiles($files);
        } catch (ThemeRefused $e) {
            return $e->problems;
        }

        return [];
    }

    private static function png(int $size): string
    {
        $chunk = static fn(string $type, string $data): string => pack('N', strlen($data)) . $type . $data . pack('N', crc32($type . $data));

        return "\x89PNG\r\n\x1a\n" . $chunk('IHDR', pack('NNCCCCC', $size, $size, 8, 0, 0, 0, 0)) . $chunk('IDAT', (string) gzcompress(str_repeat("\0", $size * ($size + 1)))) . $chunk('IEND', '');
    }

    public function testAThemeIsReadFromItsFiles(): void
    {
        $theme = ThemePackage::fromFiles(self::harbour());

        self::assertSame(['harbour', 'Harbour', '2026.12.1'], [$theme->id, $theme->name, $theme->version]);
        self::assertSame(['light' => '#102030', 'dark' => '#102030'], $theme->backgrounds, 'one --bg stands for both');
        self::assertNull($theme->headerBackgrounds);
        self::assertSame(['href' => 'https://harbour.example/', 'alt' => 'Harbour Collective', 'width' => 40, 'height' => 40, 'home' => 'The Log'], $theme->mark);
        self::assertFalse($theme->icons);
        self::assertSame(['mark.svg', 'theme.css'], array_keys($theme->files));
        self::assertMatchesRegularExpression('/^[0-9a-f]{16}$/', $theme->revision);
    }

    public function testTheRevisionFollowsTheContent(): void
    {
        $files = self::harbour();
        $revision = ThemePackage::fromFiles($files)->revision;

        self::assertSame($revision, ThemePackage::fromFiles(array_reverse($files))->revision, 'the order in the ZIP says nothing');
        self::assertNotSame($revision, ThemePackage::fromFiles(['theme.css' => $files['theme.css'] . "\n"] + $files)->revision);
        self::assertNotSame($revision, ThemePackage::fromFiles(['theme.json' => self::manifest(['version' => '2'])] + $files)->revision);
    }

    public function testFontsAndIconsComeWithTheTheme(): void
    {
        $theme = ThemePackage::fromFiles([
            'theme.css' => "@font-face { src: url('./fonts/a-b.woff2') format('woff2') }\n:root { --bg: #fff; --header-bg: #123456 }\n@media (prefers-color-scheme: dark) { :root { --bg: #000000; } }",
            'fonts/a-b.woff2' => 'wOF2…',
            'fonts/OFL.txt' => 'SIL Open Font License',
            'favicon.svg' => '<svg xmlns="http://www.w3.org/2000/svg"/>',
            'icon-192.png' => self::png(192),
            'apple-touch-icon.png' => self::png(180),
        ] + self::harbour());

        self::assertSame(['light' => '#ffffff', 'dark' => '#000000'], $theme->backgrounds);
        self::assertSame(['light' => '#123456', 'dark' => '#123456'], $theme->headerBackgrounds);
        self::assertTrue($theme->icons);
    }

    public function testATextWithoutAWordForTheSiteKeepsItsTitle(): void
    {
        $mark = ['href' => 'https://harbour.example/', 'alt' => 'Harbour', 'width' => 1, 'height' => 1];
        $theme = ThemePackage::fromFiles(['theme.json' => self::manifest(['mark' => $mark, 'about' => null])] + self::harbour());

        self::assertSame('', $theme->mark['home'] ?? null);
        self::assertSame('', $theme->about);
    }

    /**
     * @return iterable<string, array{array<array-key, string|null>, string}>
     */
    public static function refusals(): iterable
    {
        $mark = ['href' => 'https://harbour.example/', 'alt' => 'Harbour', 'width' => 1, 'height' => 1];
        yield 'no description' => [['theme.json' => null], 'no theme.json'];
        yield 'broken description' => [['theme.json' => '{'], 'not valid JSON'];
        yield 'a list' => [['theme.json' => '[1]'], 'not valid JSON'];
        yield 'empty description' => [['theme.json' => '{}'], '“id” must be'];
        yield 'another format' => [['theme.json' => self::manifest(['format' => 2])], '“format” must be 1'];
        yield 'unknown key' => [['theme.json' => self::manifest(['script' => 'x.js'])], '“script” is not known'];
        yield 'one of Edict’s own' => [['theme.json' => self::manifest(['id' => 'quiet'])], 'one of Edict’s own'];
        yield 'an id that is a path' => [['theme.json' => self::manifest(['id' => '../x'])], '“id” must be'];
        yield 'a name of two lines' => [['theme.json' => self::manifest(['name' => "a\nb"])], '“name” must be'];
        yield 'a name that turns the text around' => [['theme.json' => self::manifest(['name' => "a\u{202E}b"])], '“name” must be'];
        yield 'no version' => [['theme.json' => self::manifest(['version' => null])], '“version” must be'];
        yield 'mark without a file' => [['mark.svg' => null], 'needs both'];
        yield 'file without a mark' => [['theme.json' => self::manifest(['mark' => null])], 'needs both'];
        yield 'mark leading to a script' => [['theme.json' => self::manifest(['mark' => ['href' => 'javascript:alert(1)'] + $mark])], 'mark.href'];
        yield 'mark of no size' => [['theme.json' => self::manifest(['mark' => ['width' => 0] + $mark])], 'mark.width'];
        yield 'mark with a stranger key' => [['theme.json' => self::manifest(['mark' => ['onclick' => 'x'] + $mark])], 'mark.onclick'];
        yield 'no stylesheet' => [['theme.css' => null], 'no theme.css'];
        yield 'no background' => [['theme.css' => 'a { color: red }'], 'must set --bg'];
        yield 'a background by reference' => [['theme.css' => ':root { --bg: var(--x); }'], 'must set --bg'];
        yield 'a script' => [['app.js' => 'x'], 'can’t hold “app.js”'];
        yield 'a name that is a number' => [['12' => 'x'], 'can’t hold “12”'];
        yield 'a page' => [['fonts/index.html' => 'x'], 'can’t hold'];
        yield 'a way out' => [['../../etc/passwd' => 'x'], 'can’t hold'];
        yield 'a way out as a font' => [['fonts/../x.woff2' => 'wOF2'], 'can’t hold'];
        yield 'a font without a licence' => [['fonts/a.woff2' => 'wOF2'], 'licence'];
        yield 'something else as a font' => [['fonts/a.woff2' => 'GIF89a', 'fonts/OFL.txt' => 'x'], 'not a WOFF2 font'];
        yield 'half an icon' => [['favicon.svg' => '<svg/>'], 'needs all of'];
        yield 'an icon of the wrong size' => [['favicon.svg' => '<svg/>', 'icon-192.png' => self::png(180), 'apple-touch-icon.png' => self::png(180)], '192 × 192'];
        foreach ([
            'script' => '<svg><script>alert(1)</script></svg>',
            'handler' => '<svg onload="alert(1)"/>',
            'handler after a slash' => '<svg/onload=alert(1)>',
            'page' => '<svg><foreignObject><p/></foreignObject></svg>',
            'entity' => '<!DOCTYPE svg [<!ENTITY x "y">]><svg/>',
            'picture from elsewhere' => '<svg><use href="https://example.org/x.svg#a"/></svg>',
            'reference without quotes' => '<svg><use href=https://example.org/x.svg /></svg>',
            'style from elsewhere' => '<svg><style>a{fill:url( "https://example.org/x")}</style></svg>',
            'link' => '<svg><a href="#x"/></svg>',
            'not an svg' => '<html><svg/></html>',
        ] as $what => $svg) {
            yield "mark: $what" => [['mark.svg' => $svg], 'plain SVG'];
        }
    }

    /**
     * @param array<array-key, string|null> $changes
     */
    #[DataProvider('refusals')]
    public function testWhatIsRefused(array $changes, string $reason): void
    {
        $files = array_filter($changes + self::harbour(), is_string(...));

        self::assertStringContainsString($reason, implode("\n", self::problems($files)));
    }

    public function testEveryProblemIsNamedAtOnce(): void
    {
        $problems = self::problems(['theme.json' => '{"format": 1}', 'x.js' => '', 'theme.css' => '@import "x";']);
        self::assertGreaterThanOrEqual(6, count($problems));

        $many = self::problems(array_fill_keys(array_map(static fn(int $i): string => "$i.js", range(1, 30)), '') + self::harbour());
        self::assertCount(21, $many);
        self::assertSame('And 10 more.', $many[20]);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function stylesheetsThatLoad(): iterable
    {
        yield 'import' => ['@import "https://example.org/x.css";'];
        yield 'import of an address' => ['@import url(fonts/a.woff2);'];
        yield 'address' => ['a { background: url(https://example.org/x.png) }'];
        yield 'address in quotes' => ['a { background: url( "//example.org/x.png" ) }'];
        yield 'data' => ['a { background: url(data:image/svg+xml,x) }'];
        yield 'another file here' => ['a { background: url(/search?q=x) }'];
        yield 'out of the package' => ['a { background: url(../../fonts/a.woff2) }'];
        yield 'escaped' => ['a { background: u\\72l(https://example.org/x.png) }'];
        yield 'escaped inside' => ['a { background: url(https\\3a //example.org) }'];
        yield 'image-set' => ['a { background: image-set("https://example.org/x.png" 1x) }'];
        yield 'prefixed image-set' => ['a { background: -webkit-image-set("https://example.org/x.png" 1x) }'];
        yield 'capitals' => ['a { background: URL("https://example.org/x.png") }'];
        yield 'after a comment in a string' => ['a { content: "/*"; background: url(https://example.org/x) } /* " */'];
        yield 'after a quote in a comment' => ['/* " */ a { background: url(https://example.org/x) } /* " */'];
        yield 'after an escaped quote' => ['a { content: "\\""; background: url(https://example.org/x) }'];
        yield 'with quotes that don’t match' => ['a { background: url("https://example.org/x\') }'];
        yield 'an open comment' => ['/* a { }'];
        yield 'an open quotation' => ["a { content: \"x\n; }"];
    }

    #[DataProvider('stylesheetsThatLoad')]
    public function testAStylesheetLoadsNothingFromElsewhere(string $css): void
    {
        self::assertNotSame([], Stylesheet::check(":root { --bg: #fff; }\n" . $css, ['fonts/a.woff2'])->problems);
    }

    public function testAnOrdinaryStylesheetPasses(): void
    {
        $css = <<<'CSS'
            /* It's "quoted", url(https://example.org) and all. */
            @font-face { font-family: 'A'; src: url(fonts/a.woff2) format("woff2"), url("./fonts/a.woff2"); }
            :root { --bg: #fff; --bg-soft: #eee; }
            @media (width <= 40rem) and (prefers-color-scheme: dark) { :root { --bg: #000 } }
            q::before { content: '\201E'; } q::after { content: "/* \" */"; }
            .a > .b:not([href^="https:"]) { color: color-mix(in srgb, var(--bg) 50%, #fff); grid-area: 1 / 2; }
            CSS;
        $check = Stylesheet::check($css, ['fonts/a.woff2']);

        self::assertSame([], $check->problems);
        self::assertSame(['light' => '#ffffff', 'dark' => '#000000'], $check->backgrounds);
    }

    public function testEdictsOwnThemesWouldPassToo(): void
    {
        foreach (glob(dirname(__DIR__, 3) . '/themes/*/theme.css') ?: [] as $file) {
            $css = preg_replace('~^@import .*;$~m', '', (string) file_get_contents($file)) ?? '';
            self::assertSame([], Stylesheet::check($css, [])->problems, $file);
        }
    }

    #[RequiresPhpExtension('zip')]
    public function testAPackageIsReadFromAZip(): void
    {
        $file = (string) tempnam(sys_get_temp_dir(), 'edict-theme-');

        try {
            self::zip($file, self::harbour() + ['fonts/' => '']);
            self::assertEquals(self::harbour(), ThemeArchive::read($file), 'the folder itself is nothing');

            self::zip($file, ['big' => str_repeat('a', 4_000_001)]);
            self::assertLessThan(ThemeArchive::MAX_BYTES, filesize($file));
            self::assertSame('The package is larger than 4 MB once unpacked.', self::refusal($file));

            self::zip($file, array_fill_keys(array_map(static fn(int $i): string => "$i", range(100, 140)), 'x'));
            self::assertStringContainsString('more than 40 files', self::refusal($file));

            file_put_contents($file, random_bytes(2_000_001));
            self::assertStringContainsString('larger than 2 MB', self::refusal($file));
            clearstatcache();
            file_put_contents($file, 'not a zip');
            clearstatcache();
            self::assertStringContainsString('not a ZIP file', self::refusal($file));
        } finally {
            unlink($file);
        }
    }

    private static function refusal(string $file): string
    {
        clearstatcache();

        try {
            ThemeArchive::read($file);
        } catch (ThemeRefused $e) {
            return $e->getMessage();
        }

        return '';
    }

    /**
     * @param array<array-key, string> $files
     */
    public static function zip(string $file, array $files): void
    {
        $zip = new \ZipArchive();
        self::assertTrue($zip->open($file, \ZipArchive::CREATE | \ZipArchive::OVERWRITE));
        foreach ($files as $name => $content) {
            str_ends_with((string) $name, '/') ? $zip->addEmptyDir((string) $name) : $zip->addFromString((string) $name, $content);
        }
        $zip->close();
        clearstatcache();
    }
}
