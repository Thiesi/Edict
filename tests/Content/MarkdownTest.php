<?php

declare(strict_types=1);

namespace Edict\Tests\Content;

use Edict\Content\Body;
use Edict\Content\Markdown;
use Edict\Content\MarkdownProblem;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class MarkdownTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string}> Markdown, and what readers get
     */
    public static function supported(): iterable
    {
        yield 'paragraphs' => ["One\nline.\n\nTwo.", "<p>One line.</p>\n<p>Two.</p>\n"];
        yield 'hard break' => ["One  \ntwo", "<p>One<br>two</p>\n"];
        yield 'marks' => ['**bold** *italic* ~~gone~~ `code`', "<p><strong>bold</strong> <em>italic</em> <s>gone</s> <code>code</code></p>\n"];
        yield 'nested marks' => ['***both***', "<p><strong><em>both</em></strong></p>\n"];
        yield 'code drops other marks' => ['**a `b`**', "<p><strong>a </strong><code>b</code></p>\n"];
        yield 'headings' => ["## A\n\n### B\n\n#### C", "<h2>A</h2>\n<h3>B</h3>\n<h4>C</h4>\n"];
        yield 'link' => ['[x](https://example.org/a?b=1&c=2)', "<p><a href=\"https://example.org/a?b=1&amp;c=2\" rel=\"noopener\">x</a></p>\n"];
        yield 'reference link' => ["[x][1]\n\n[1]: /about", "<p><a href=\"/about\" rel=\"noopener\">x</a></p>\n"];
        yield 'code in a link stays a link' => ['[`x`](/about)', "<p><a href=\"/about\" rel=\"noopener\">x</a></p>\n"];
        yield 'bare address' => ['See https://example.org.', "<p>See <a href=\"https://example.org\" rel=\"noopener\">https://example.org</a>.</p>\n"];
        yield 'bullets' => ["- a\n- b", "<ul>\n<li><p>a</p>\n</li>\n<li><p>b</p>\n</li>\n</ul>\n"];
        yield 'numbers from 3' => ["3. a\n4. b", "<ol start=\"3\">\n<li><p>a</p>\n</li>\n<li><p>b</p>\n</li>\n</ol>\n"];
        yield 'nested list' => ["- a\n  - b", "<ul>\n<li><p>a</p>\n<ul>\n<li><p>b</p>\n</li>\n</ul>\n</li>\n</ul>\n"];
        yield 'list item without a paragraph gets one' => ['- ## a', "<ul>\n<li><p></p>\n<h2>a</h2>\n</li>\n</ul>\n"];
        yield 'quote' => ['> a', self::quote('<p>a</p>')];
        yield 'a source with formatting stays text' => ["> a\n>\n> — B, *C*? No: plain", self::quote("<p>a</p>\n<p>— B, <em>C</em>? No: plain</p>")];
        yield 'quote from someone' => ["> a\n>\n> b\n>\n> -- Ada & Co.", self::quote("<p>a</p>\n<p>b</p>", 'Ada &amp; Co.')];
        yield 'a lone dash is no source' => ["> a\n>\n> —", self::quote("<p>a</p>\n<p>—</p>")];
        yield 'a quote of one paragraph has no source' => ['> — a', self::quote('<p>— a</p>')];
        yield 'rule' => ["a\n\n---\n\nb", "<p>a</p>\n<hr>\n<p>b</p>\n"];
        yield 'code block' => ["```PHP\n<b>\n\n\$x\n```", "<pre><code class=\"language-php\">&lt;b&gt;\n\n\$x</code></pre>\n"];
        yield 'table' => ["| a | b |\n|---|---|\n| **c** | |", "<table><tbody>\n<tr><th><p>a</p>\n</th><th><p>b</p>\n</th></tr>\n<tr><td><p><strong>c</strong></p>\n</td><td><p></p>\n</td></tr>\n</tbody></table>\n"];
        yield 'escapes and entities' => ['5 \* 3 &amp; 2 < 4', "<p>5 * 3 &amp; 2 &lt; 4</p>\n"];
    }

    private static function quote(string $text, ?string $source = null): string
    {
        return "<figure class=\"quote\">\n<blockquote>\n$text\n</blockquote>\n" . ($source === null ? '' : "<figcaption>$source</figcaption>\n") . "</figure>\n";
    }

    #[DataProvider('supported')]
    public function testSupportedMarkdown(string $markdown, string $html): void
    {
        $body = Markdown::toBody($markdown);

        self::assertSame($html, Body::toHtml(Body::encode($body)));
        self::assertSame($body, Body::clean($body), 'saving keeps all of it');
    }

    public function testTextTheParserSplitsIsOneNode(): void
    {
        self::assertSame(
            ['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'a_b! c (d) [e]']]]]],
            Markdown::toBody('a_b! c (d) [e]'),
        );
    }

    public function testMediaByTheirIds(): void
    {
        $markdown = <<<'MD'
            ![A *red* `x`
            & "co"](image:1 "Says \"hi\"")

            ![a](image:2) ![](image:3)
            ![c](image:2)

            - ![](player:4 "A song")

            ![](file:5)
            MD;

        self::assertSame([
            ['type' => 'image', 'attrs' => ['mediaId' => 1, 'alt' => 'A red x & "co"', 'caption' => 'Says "hi"']],
            ['type' => 'gallery', 'attrs' => ['items' => [['mediaId' => 2, 'alt' => 'a'], ['mediaId' => 3, 'alt' => ''], ['mediaId' => 2, 'alt' => 'c']]]],
            ['type' => 'bulletList', 'content' => [['type' => 'listItem', 'content' => [
                ['type' => 'paragraph'],
                ['type' => 'player', 'attrs' => ['mediaId' => 4, 'caption' => 'A song']],
            ]]]],
            ['type' => 'file', 'attrs' => ['mediaId' => 5, 'caption' => '']],
        ], Markdown::toBody($markdown)['content']);
    }

    /**
     * @return iterable<string, array{string, string}> Markdown, and part of the message
     */
    public static function refused(): iterable
    {
        yield 'h1' => ['# Title', 'start at “##”'];
        yield 'h5' => ['##### Small', 'down to “####”'];
        yield 'image from elsewhere' => ['![alt](https://example.org/a.png)', 'Upload it first'];
        yield 'image without an ID' => ['![alt](image:shot.png)', 'Upload it first'];
        yield 'image within text' => ['a ![alt](image:1) b', 'a paragraph of its own'];
        yield 'image in a link' => ['[![alt](image:1)](/about)', 'a paragraph of its own'];
        yield 'image in a table' => ["| ![alt](image:1) |\n|---|", 'a paragraph of its own'];
        yield 'gallery with a caption' => ["![a](image:1)\n![b](image:2 \"B\")", 'a gallery has no captions'];
        yield 'gallery with a player' => ['![a](image:1) ![](player:2)', 'Only images can stand together'];
        yield 'player with a description' => ['![a](player:1)', 'only a caption'];
        yield 'description that is too long' => ['![' . str_repeat('a', 501) . '](image:1)', 'up to 500 characters'];
        yield 'html block' => ['<div>x</div>', 'HTML isn’t supported: “<div>x</div>”'];
        yield 'html inline' => ['a <br> b', 'HTML isn’t supported: “<br>”'];
        yield 'script link' => ['[x](javascript:alert(1))', 'This link can’t be used'];
        yield 'other host without a scheme' => ['[x](//evil.example)', 'This link can’t be used'];
        yield 'relative link' => ['[x](other-article)', 'This link can’t be used'];
        yield 'not UTF-8' => ["a\xff", 'UTF-8'];
        yield 'too long' => [str_repeat('a', Markdown::MAX_BYTES + 1), 'too long'];
    }

    #[DataProvider('refused')]
    public function testWhatTheFormatCannotHoldIsRefused(string $markdown, string $message): void
    {
        $this->expectException(MarkdownProblem::class);
        $this->expectExceptionMessage($message);

        Markdown::toBody($markdown);
    }

    public function testDeepNestingLosesNoText(): void
    {
        $body = Markdown::toBody(str_repeat('> ', 200) . 'deep');

        self::assertNull(Body::problem($body));
        self::assertStringContainsString('deep', Body::encode($body));
    }
}
