<?php

declare(strict_types=1);

namespace Edict\Content;

/**
 * What differs between the version readers see and the draft beside it, for the admin's
 * "What changed" page. The fields are compared whole; the text block by block, and a
 * block that was rewritten word by word. Formatting shows as signs around the words, as
 * in Markdown, so that a word turned bold is visible as a change.
 *
 * @phpstan-type Part array{kind: 'same'|'removed'|'added', text: string}
 * @phpstan-type Block array{kind: 'same'|'removed'|'added'|'changed'|'skipped', label: string, parts: list<Part>, count: int, layout: bool}
 */
final class Changes
{
    /** Above this many comparisons, everything between the first and last difference counts as replaced. */
    private const MAX_CELLS = 1_000_000;
    /** The share of words two blocks must have in common to be one block that was rewritten. */
    private const ALIKE = 0.4;
    /** How many new blocks an old one is compared with. */
    private const LOOK_AHEAD = 20;
    private const MARKS = ['bold' => '**', 'italic' => '*', 'strike' => '~~', 'code' => '`'];

    /**
     * @return list<array{label: string, before: string, after: string}>
     */
    public static function fields(ArticleInput $live, ArticleInput $draft): array
    {
        $cover = static fn(ArticleInput $input): string => $input->cover === null ? '' : 'Image ' . $input->cover;
        $tags = static fn(ArticleInput $input): string => implode(', ', array_column($input->tagList(), 'name'));
        $languages = ['de' => 'German', 'en' => 'English'];
        $all = [
            ['Title', $live->title, $draft->title],
            // Left empty, it keeps the one it has.
            ['Address', $live->slug, $draft->slug === '' ? $live->slug : $draft->slug],
            ['Language', $languages[$live->lang] ?? $live->lang, $languages[$draft->lang] ?? $draft->lang],
            ['Teaser', $live->teaser, $draft->teaser],
            ['Cover image', $cover($live), $cover($draft)],
            ['Cover description', $live->coverAlt, $draft->coverAlt],
        ];
        if ($live->tagSlugs() !== $draft->tagSlugs()) {
            $all[] = ['Tags', $tags($live), $tags($draft)];
        }

        $fields = [];
        foreach ($all as [$label, $before, $after]) {
            if ($before !== $after) {
                $fields[] = ['label' => $label, 'before' => $before, 'after' => $after];
            }
        }

        return $fields;
    }

    /**
     * The changed blocks, each with the unchanged one before and after it.
     *
     * @return list<Block> empty if the text is the same
     */
    public static function text(string $liveBody, string $draftBody): array
    {
        $before = Body::comparable($liveBody);
        $after = Body::comparable($draftBody);
        if ($before === $after) {
            return [];
        }
        $encode = static fn(array $node): string => json_encode($node, JSON_THROW_ON_ERROR);

        $blocks = [];
        $removed = $added = [];
        $i = $j = 0;
        foreach (self::diff(array_map($encode, $before), array_map($encode, $after)) as $kind) {
            if ($kind === 'removed') {
                $removed[] = $before[$i++];
                continue;
            }
            if ($kind === 'added') {
                $added[] = $after[$j++];
                continue;
            }
            $blocks = [...$blocks, ...self::replaced($removed, $added), self::whole('same', $after[$j])];
            $removed = $added = [];
            ++$i;
            ++$j;
        }

        return self::shortened([...$blocks, ...self::replaced($removed, $added)]);
    }

    /**
     * A run of blocks that others took the place of. Those alike are one, rewritten.
     *
     * @param list<array<mixed>> $removed
     * @param list<array<mixed>> $added
     *
     * @return list<Block>
     */
    private static function replaced(array $removed, array $added): array
    {
        $blocks = [];
        $next = 0;
        foreach ($removed as $old) {
            $match = null;
            for ($k = $next; $k < min(count($added), $next + self::LOOK_AHEAD) && $match === null; ++$k) {
                $match = self::rewritten($old, $added[$k]);
            }
            if ($match === null) {
                $blocks[] = self::whole('removed', $old);
                continue;
            }
            for (; $next < $k - 1; ++$next) {
                $blocks[] = self::whole('added', $added[$next]);
            }
            $blocks[] = $match;
            $next = $k;
        }
        foreach (array_slice($added, $next) as $new) {
            $blocks[] = self::whole('added', $new);
        }

        return $blocks;
    }

    /**
     * @param array<mixed> $old
     * @param array<mixed> $new
     *
     * @return Block|null null if they have too little in common
     */
    private static function rewritten(array $old, array $new): ?array
    {
        if (($old['type'] ?? null) !== ($new['type'] ?? null)) {
            return null;
        }
        $before = self::words(self::plain($old));
        $after = self::words(self::plain($new));
        $parts = [];
        $i = $j = $common = 0;
        foreach (self::diff($before, $after) as $kind) {
            $word = $kind === 'added' ? $after[$j] : $before[$i];
            $i += $kind === 'added' ? 0 : 1;
            $j += $kind === 'removed' ? 0 : 1;
            $common += $kind === 'same' && trim($word) !== '' ? 1 : 0;
            $last = count($parts) - 1;
            if ($last >= 0 && $parts[$last]['kind'] === $kind) {
                $parts[$last]['text'] .= $word;
            } else {
                $parts[] = ['kind' => $kind, 'text' => $word];
            }
        }
        $real = static fn(array $words): int => count(array_filter($words, static fn(string $word): bool => trim($word) !== ''));
        $most = max($real($before), $real($after));
        if ($most > 0 && $common / $most < self::ALIKE) {
            return null;
        }
        $was = self::label($old);
        $is = self::label($new);

        return [
            'kind' => 'changed',
            'label' => $was === $is ? $is : "$was → $is",
            'parts' => $parts,
            'count' => 1,
            // The words are the same, so it is something they don't show, such as merged table cells.
            'layout' => $was === $is && array_filter($parts, static fn(array $part): bool => $part['kind'] !== 'same') === [],
        ];
    }

    /**
     * @param 'same'|'removed'|'added' $kind
     * @param array<mixed> $node
     *
     * @return Block
     */
    private static function whole(string $kind, array $node): array
    {
        return ['kind' => $kind, 'label' => self::label($node), 'parts' => [['kind' => $kind, 'text' => self::plain($node)]], 'count' => 1, 'layout' => false];
    }

    /**
     * Leaves out what is unchanged, except right beside a change.
     *
     * @param list<Block> $blocks
     *
     * @return list<Block>
     */
    private static function shortened(array $blocks): array
    {
        $short = [];
        foreach ($blocks as $i => $block) {
            $beside = ($blocks[$i - 1]['kind'] ?? 'same') !== 'same' || ($blocks[$i + 1]['kind'] ?? 'same') !== 'same';
            if ($block['kind'] !== 'same' || $beside) {
                $short[] = $block;
                continue;
            }
            $last = count($short) - 1;
            if ($last >= 0 && $short[$last]['kind'] === 'skipped') {
                ++$short[$last]['count'];
            } else {
                $short[] = ['kind' => 'skipped', 'label' => '', 'parts' => [], 'count' => 1, 'layout' => false];
            }
        }

        return $short;
    }

    /**
     * The shortest way from one list to the other (longest common subsequence).
     *
     * @param list<string> $before
     * @param list<string> $after
     *
     * @return list<'same'|'removed'|'added'>
     */
    private static function diff(array $before, array $after): array
    {
        $start = 0;
        while ($start < count($before) && $start < count($after) && $before[$start] === $after[$start]) {
            ++$start;
        }
        $end = 0;
        while ($end < count($before) - $start && $end < count($after) - $start && $before[count($before) - 1 - $end] === $after[count($after) - 1 - $end]) {
            ++$end;
        }
        $a = array_slice($before, $start, count($before) - $start - $end);
        $b = array_slice($after, $start, count($after) - $start - $end);
        $m = count($a);
        $n = count($b);

        $steps = array_fill(0, $start, 'same');
        if ($m * $n > self::MAX_CELLS) {
            $steps = [...$steps, ...array_fill(0, $m, 'removed'), ...array_fill(0, $n, 'added')];
        } else {
            // $length[$i][$j]: how much the rests from there on have in common.
            $length = array_fill(0, $m + 1, array_fill(0, $n + 1, 0));
            for ($i = $m - 1; $i >= 0; --$i) {
                for ($j = $n - 1; $j >= 0; --$j) {
                    $length[$i][$j] = $a[$i] === $b[$j] ? $length[$i + 1][$j + 1] + 1 : max($length[$i + 1][$j], $length[$i][$j + 1]);
                }
            }
            $i = $j = 0;
            while ($i < $m || $j < $n) {
                if ($i < $m && $j < $n && $a[$i] === $b[$j]) {
                    $steps[] = 'same';
                    ++$i;
                    ++$j;
                } elseif ($j >= $n || ($i < $m && $length[$i + 1][$j] >= $length[$i][$j + 1])) {
                    $steps[] = 'removed';
                    ++$i;
                } else {
                    $steps[] = 'added';
                    ++$j;
                }
            }
        }

        return [...$steps, ...array_fill(0, $end, 'same')];
    }

    /**
     * @return list<string> words and the spaces between them
     */
    private static function words(string $text): array
    {
        $words = preg_split('/(\s+)/u', $text, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY);

        return $words === false ? [$text] : $words;
    }

    /**
     * @param array<mixed> $node
     */
    private static function label(array $node): string
    {
        $level = self::attr($node, 'level');
        $language = self::attr($node, 'language');

        return match ($node['type'] ?? null) {
            'heading' => 'Heading ' . (is_int($level) ? $level : 2),
            'bulletList' => 'List',
            'orderedList' => 'Numbered list',
            'blockquote' => 'Quote',
            'codeBlock' => is_string($language) ? "Code block ($language)" : 'Code block',
            'horizontalRule' => 'Divider',
            'table' => 'Table',
            'image' => 'Image',
            'gallery' => 'Gallery',
            'player' => 'Audio or video',
            'file' => 'File',
            default => 'Paragraph',
        };
    }

    /**
     * @param array<mixed> $node
     */
    private static function plain(array $node): string
    {
        $children = self::children($node);
        $lines = static fn(string $between): string => implode($between, array_map(self::plain(...), $children));

        return match ($node['type'] ?? null) {
            'text' => self::inline($node),
            'hardBreak' => "\n",
            'horizontalRule' => '———',
            'bulletList' => self::items($children, static fn(): string => '- '),
            'orderedList' => self::items($children, static function (int $i) use ($node): string {
                $start = self::attr($node, 'start');

                return ((is_int($start) ? $start : 1) + $i) . '. ';
            }),
            'blockquote' => $lines("\n") . (is_string(self::attr($node, 'source')) ? "\n— " . self::attr($node, 'source') : ''),
            'table', 'listItem', 'tableCell', 'tableHeader' => $lines("\n"),
            'tableRow' => $lines(' | '),
            'image', 'player', 'file' => self::media($node['attrs'] ?? null),
            'gallery' => implode("\n", array_map(self::media(...), is_array(self::attr($node, 'items')) ? array_values(self::attr($node, 'items')) : [])),
            default => $lines(''),
        };
    }

    /**
     * @param list<array<mixed>> $items
     * @param callable(int): string $marker
     */
    private static function items(array $items, callable $marker): string
    {
        $lines = [];
        foreach ($items as $i => $item) {
            $lines[] = $marker($i) . str_replace("\n", "\n  ", self::plain($item));
        }

        return implode("\n", $lines);
    }

    private static function media(mixed $attrs): string
    {
        $attrs = is_array($attrs) ? $attrs : [];
        $lines = ['No. ' . (is_int($attrs['mediaId'] ?? null) ? $attrs['mediaId'] : '?')];
        foreach (['alt' => 'Description', 'caption' => 'Caption'] as $name => $label) {
            if (is_string($attrs[$name] ?? null) && $attrs[$name] !== '') {
                $lines[] = $label . ': ' . $attrs[$name];
            }
        }

        return implode("\n", $lines);
    }

    /**
     * @param array<mixed> $node
     */
    private static function inline(array $node): string
    {
        $text = is_string($node['text'] ?? null) ? $node['text'] : '';
        foreach (is_array($node['marks'] ?? null) ? $node['marks'] : [] as $mark) {
            if (!is_array($mark)) {
                continue;
            }
            $type = is_string($mark['type'] ?? null) ? $mark['type'] : '';
            if ($type === 'link') {
                $href = self::attr($mark, 'href');
                $text = "[$text](" . (is_string($href) ? $href : '') . ')';
            } else {
                $sign = self::MARKS[$type] ?? '';
                $text = $sign . $text . $sign;
            }
        }

        return $text;
    }

    /**
     * @param array<mixed> $node
     */
    private static function attr(array $node, string $name): mixed
    {
        return is_array($node['attrs'] ?? null) ? ($node['attrs'][$name] ?? null) : null;
    }

    /**
     * @param array<mixed> $node
     *
     * @return list<array<mixed>>
     */
    private static function children(array $node): array
    {
        return array_values(array_filter(is_array($node['content'] ?? null) ? $node['content'] : [], is_array(...)));
    }
}
