<?php

declare(strict_types=1);

namespace Edict\Tests\Content;

use Edict\Content\Body;
use Edict\Content\Markdown;
use Edict\Content\MarkdownWriter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class MarkdownWriterTest extends TestCase
{
    /**
     * @return iterable<string, array{string}> Markdown as the writer itself would put it
     */
    public static function unchanged(): iterable
    {
        yield 'nothing' => [''];
        yield 'text' => ["One.\n\nTwo\\\nlines."];
        yield 'formatting' => ['**bold *both*** ~~gone~~ `code` snake_case'];
        yield 'headings' => ["## A\n\n### C\\#\n\n#### D"];
        yield 'links' => ['[text](/about) <https://example.org/a_b> [brackets](<https://example.org/a_(b)>) **[bold](#x)**'];
        yield 'lists' => ["- a\n- b\n  - c\n    1. d\n\n* another list\n\n3. x\n4. y"];
        yield 'a list with more than lines of text' => ["- a\n\n  b\n\n- ```php\n  x\n\n    y\n  ```\n\n- ___"];
        yield 'quotes' => ["> a\n>\n> - b\n>\n> — Ada & Co., 1843\n\n> > twice"];
        yield 'code' => ["````md\n```\n    x\n```\n````"];
        yield 'code with backticks' => ['``a`b`` and `` ` ``'];
        yield 'table' => ["| a \\| b | `c\\|d` |\n| --- | --- |\n| **e** |  |"];
        yield 'image' => ['![A phone](image:12 "The \\"start\\" screen")'];
        yield 'gallery' => ["![One](image:1)\n![Two](image:2)"];
        yield 'player and file' => ["![](player:3 \"A song\")\n\n![](file:4)"];
        yield 'an image in a list' => ["- a\n\n  ![One](image:1)"];
        yield 'signs that mean nothing' => ['\\*a\\* \\_b\\_ \\[c\\] \\<d> \\`e\\` \\~f \\\\ \\&amp; g & h > i'];
        yield 'signs at the start' => ["\\- a\n\n1\\. b\n\n\\# c\n\n\\> d\n\n3.5 million"];
        yield 'addresses that are no links' => ['https\\://example.org www\\.example.org me\\@example.org'];
        yield 'formatting next to signs' => ['Some **text**. (*Really*), „**so**“: ~~no~~! [A link](/about)\\![b](#b). `x`, "*y*"—**z**—'];
        yield 'formatting inside words' => ['half**bold**ed &#97;**„b“**&#99;'];
    }

    #[DataProvider('unchanged')]
    public function testMarkdownComesBackAsItWas(string $markdown): void
    {
        self::assertSame($markdown, MarkdownWriter::write(Markdown::toBody($markdown)));
    }

    public function testWhatTheEditorLeavesBehindDoesNotMatter(): void
    {
        $body = Body::clean(['type' => 'doc', 'content' => [
            ['type' => 'paragraph', 'content' => [
                ['type' => 'text', 'text' => 'Very '],
                ['type' => 'text', 'text' => 'bold ', 'marks' => [['type' => 'bold']]],
                ['type' => 'text', 'text' => 'text'],
                ['type' => 'hardBreak'],
            ]],
            ['type' => 'gallery', 'attrs' => ['items' => [['mediaId' => 5, 'alt' => 'Alone']]]],
            ['type' => 'paragraph'],
        ]]);

        self::assertSame("Very **bold** text\n\n![Alone](image:5)", MarkdownWriter::write($body));
    }

    public function testAQuoteFromBeforeSourcesIsWrittenWithOne(): void
    {
        $body = Body::clean(['type' => 'doc', 'content' => [['type' => 'blockquote', 'content' => [
            ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'a']]],
            ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => '— Ada']]],
        ]]]]);

        self::assertSame("> a\n>\n> — Ada", MarkdownWriter::write($body));
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function beyondMarkdown(): iterable
    {
        $text = static fn(string $text): array => ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => $text]]];
        $row = static fn(string $type, array ...$cells): array => [
            'type' => 'tableRow',
            'content' => array_map(static fn(array $cell): array => ['type' => $type] + $cell, $cells),
        ];

        yield 'merged cells' => [['type' => 'table', 'content' => [
            $row('tableHeader', ['attrs' => ['colspan' => 2], 'content' => [$text('a')]]),
            $row('tableCell', ['content' => [$text('b')]], ['content' => [$text('c')]]),
        ]]];
        yield 'a table without a header' => [['type' => 'table', 'content' => [$row('tableCell', ['content' => [$text('a')]])]]];
        yield 'two paragraphs in a cell' => [['type' => 'table', 'content' => [$row('tableHeader', ['content' => [$text('a'), $text('b')]])]]];
        yield 'an image in a cell' => [['type' => 'table', 'content' => [
            $row('tableHeader', ['content' => [['type' => 'image', 'attrs' => ['mediaId' => 1, 'alt' => '', 'caption' => '']]]]),
        ]]];
        yield 'a line break in a heading' => [['type' => 'heading', 'attrs' => ['level' => 2], 'content' => [
            ['type' => 'text', 'text' => 'a'], ['type' => 'hardBreak'], ['type' => 'text', 'text' => 'b'],
        ]]];
    }

    /**
     * @param array<string, mixed> $block
     */
    #[DataProvider('beyondMarkdown')]
    public function testWhatMarkdownCannotCarryGivesNothing(array $block): void
    {
        $body = Body::clean(['type' => 'doc', 'content' => [$block]]);

        self::assertNotSame([], $body['content']);
        self::assertNull(MarkdownWriter::write($body));
    }
}
