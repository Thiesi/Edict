<?php

declare(strict_types=1);

namespace Edict\Tests\Content;

use Edict\Content\ArticleInput;
use Edict\Content\Changes;
use PHPUnit\Framework\TestCase;

final class ChangesTest extends TestCase
{
    /**
     * @param array<mixed> ...$blocks
     */
    private static function doc(array ...$blocks): string
    {
        return json_encode(['type' => 'doc', 'content' => $blocks], JSON_THROW_ON_ERROR);
    }

    /**
     * @param list<string> $marks
     *
     * @return array<string, mixed>
     */
    private static function text(string $text, array $marks = []): array
    {
        return ['type' => 'text', 'text' => $text] + ($marks === [] ? [] : ['marks' => array_map(static fn(string $mark): array => ['type' => $mark], $marks)]);
    }

    /**
     * @param array<string, mixed>|string ...$content
     *
     * @return array<string, mixed>
     */
    private static function p(array|string ...$content): array
    {
        return ['type' => 'paragraph', 'content' => array_map(static fn(array|string $part): array => is_string($part) ? self::text($part) : $part, array_values($content))];
    }

    /**
     * One line per block, with [-gone-] and {+new+}.
     *
     * @return list<string>
     */
    private static function shown(string $before, string $after): array
    {
        return array_map(static function (array $block): string {
            $text = '';
            foreach ($block['parts'] as $part) {
                $text .= match ($part['kind']) {
                    'removed' => "[-{$part['text']}-]",
                    'added' => "{+{$part['text']}+}",
                    default => $part['text'],
                };
            }

            return $block['kind'] === 'skipped' ? "skipped {$block['count']}" : "{$block['kind']} {$block['label']}: $text" . ($block['layout'] ? ' (layout)' : '');
        }, Changes::text($before, $after));
    }

    public function testBodiesThatLookTheSameAreTheSame(): void
    {
        $before = self::doc(self::p(self::text('Both', ['bold', 'italic']), ' and plain'));
        $after = self::doc(self::p(self::text('Bo', ['italic', 'bold']), self::text('th', ['bold', 'italic']), ' and ', 'plain'), ['type' => 'paragraph'], ['type' => 'paragraph']);

        self::assertSame([], self::shown($before, $after));
    }

    public function testShowsTheWordsThatChangedAndLeavesOutTheRest(): void
    {
        $before = self::doc(self::p('One'), self::p('Two'), self::p('Three'), self::p('The quick brown fox'), self::p('Five'), self::p('Six'));
        $after = self::doc(self::p('One'), self::p('Two'), self::p('Three'), self::p('The slow brown fox jumps'), self::p('Five'), self::p('Six'));

        self::assertSame([
            'skipped 2',
            'same Paragraph: Three',
            'changed Paragraph: The [-quick-]{+slow+} brown fox{+ jumps+}',
            'same Paragraph: Five',
            'skipped 1',
        ], self::shown($before, $after));
    }

    public function testBlocksComeAndGo(): void
    {
        $before = self::doc(self::p('Stays'), self::p('Something entirely different'));
        $after = self::doc(self::p('Brand new'), self::p('Stays'));

        self::assertSame(['added Paragraph: {+Brand new+}', 'same Paragraph: Stays', 'removed Paragraph: [-Something entirely different-]'], self::shown($before, $after));
    }

    public function testANewBlockBeforeARewrittenOne(): void
    {
        $before = self::doc(self::p('The old text here'));
        $after = self::doc(self::p('Something else'), self::p('The new text here'));

        self::assertSame(['added Paragraph: {+Something else+}', 'changed Paragraph: The [-old-]{+new+} text here'], self::shown($before, $after));
    }

    public function testFormattingLinksAndHeadingsCount(): void
    {
        $link = static fn(string $href): array => ['type' => 'text', 'text' => 'site', 'marks' => [['type' => 'link', 'attrs' => ['href' => $href]]]];
        $heading = static fn(int $level): array => ['type' => 'heading', 'attrs' => ['level' => $level], 'content' => [self::text('Part one')]];

        self::assertSame(['changed Paragraph: a [-word-]{+**word**+} here'], self::shown(self::doc(self::p('a word here')), self::doc(self::p('a ', self::text('word', ['bold']), ' here'))));
        self::assertSame(
            ['changed Paragraph: Our new [-[site](https://a.example)-]{+[site](https://b.example)+}'],
            self::shown(self::doc(self::p('Our new ', $link('https://a.example'))), self::doc(self::p('Our new ', $link('https://b.example')))),
        );
        self::assertSame(['changed Heading 2 → Heading 3: Part one'], self::shown(self::doc($heading(2)), self::doc($heading(3))));
    }

    public function testEveryOtherBlockHasWordsToo(): void
    {
        $list = static fn(string ...$items): array => ['type' => 'bulletList', 'content' => array_map(static fn(string $item): array => ['type' => 'listItem', 'content' => [self::p($item)]], array_values($items))];
        $image = static fn(int $id, string $caption): array => ['type' => 'image', 'attrs' => ['mediaId' => $id, 'alt' => 'A cat', 'caption' => $caption]];
        $cell = static fn(string $text, int $span): array => ['type' => 'tableCell', 'attrs' => ['colspan' => $span], 'content' => [self::p($text)]];
        $table = static fn(int $span): array => ['type' => 'table', 'content' => [['type' => 'tableRow', 'content' => [$cell('a', $span), $cell('b', 1)]]]];

        self::assertSame(["changed List: - one\n- two{+\n- three+}"], self::shown(self::doc($list('one', 'two')), self::doc($list('one', 'two', 'three'))));
        self::assertSame(["changed Image: No. 7\nDescription: A cat\nCaption: [-Old-]{+New+}"], self::shown(self::doc($image(7, 'Old')), self::doc($image(7, 'New'))));
        self::assertSame(['changed Table: a | b (layout)'], self::shown(self::doc($table(1)), self::doc($table(2))));
        self::assertSame(['added Quote: {+Said' . "\n" . '— Ada+}'], self::shown(self::doc(), self::doc(['type' => 'blockquote', 'attrs' => ['source' => 'Ada'], 'content' => [self::p('Said')]])));
        self::assertSame(['added Code block (php): {+echo 1;+}'], self::shown(self::doc(), self::doc(['type' => 'codeBlock', 'attrs' => ['language' => 'php'], 'content' => [self::text('echo 1;')]])));
    }

    public function testAVeryLongTextStaysQuick(): void
    {
        $long = static fn(string $word): string => self::doc(...array_map(static fn(int $i): array => self::p("$word$i and {$word}s"), range(1, 3000)));

        $started = hrtime(true);
        self::assertCount(6000, Changes::text($long('before'), $long('after')));
        self::assertLessThan(20, (hrtime(true) - $started) / 1e9);
    }

    public function testFields(): void
    {
        $live = new ArticleInput('Title', 'title', 'en', '', self::doc(), 'PHP, Web', null, '');

        self::assertSame([], Changes::fields($live, new ArticleInput('Title', '', 'en', '', self::doc(), 'web, php', null, '')));
        self::assertSame([
            ['label' => 'Address', 'before' => 'title', 'after' => 'other'],
            ['label' => 'Language', 'before' => 'English', 'after' => 'German'],
            ['label' => 'Teaser', 'before' => '', 'after' => 'Hi'],
            ['label' => 'Cover image', 'before' => '', 'after' => 'Image 9'],
            ['label' => 'Tags', 'before' => 'PHP, Web', 'after' => 'PHP'],
        ], Changes::fields($live, new ArticleInput('Title', 'other', 'de', 'Hi', self::doc(), 'PHP', 9, '')));
    }
}
