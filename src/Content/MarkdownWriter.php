<?php

declare(strict_types=1);

namespace Edict\Content;

use League\CommonMark\Util\UrlEncoder;

/**
 * An article body as the Markdown that Markdown::toBody() makes it from, so that a program
 * can change a text instead of sending a new one. The result is read again and compared
 * with the body: whatever Markdown can't carry, such as merged table cells, gives null
 * rather than a text that has lost something.
 *
 * Not seen as a loss: empty paragraphs, repeated spaces, formatting on a space, and a
 * gallery of one image, which becomes an image.
 *
 * The kind of a segment is text, space, code, address or break.
 *
 * @phpstan-type Segment array{kind: string, text: string, marks: list<string>}
 */
final class MarkdownWriter
{
    private const DELIMITERS = ['bold' => '**', 'italic' => '*', 'strike' => '~~'];
    private const SPACE = '[\s\p{Z}]';

    /**
     * @param array<mixed> $body a clean document
     */
    public static function write(array $body): ?string
    {
        try {
            $markdown = self::blocks(self::children($body));

            return self::canonical(self::children(Markdown::toBody($markdown))) === self::canonical(self::children($body)) ? $markdown : null;
        } catch (MarkdownProblem) {
            return null;
        }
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

    /**
     * @param array<mixed> $node
     */
    private static function attr(array $node, string $name): mixed
    {
        return is_array($node['attrs'] ?? null) ? ($node['attrs'][$name] ?? null) : null;
    }

    /**
     * @param array<mixed> $node
     */
    private static function text(array $node, string $name): string
    {
        $value = self::attr($node, $name);

        return is_string($value) ? trim(self::squeeze($value), ' ') : '';
    }

    /**
     * @param array<mixed> $node
     */
    private static function number(array $node, string $name, int $default): int
    {
        $value = self::attr($node, $name);

        return is_int($value) ? $value : $default;
    }

    private static function squeeze(string $text): string
    {
        return preg_replace('/[ \t\r\n]+/', ' ', $text) ?? $text;
    }

    /**
     * @param list<array<mixed>> $nodes
     */
    private static function blocks(array $nodes): string
    {
        $blocks = [];
        $last = null;
        $alternate = false;
        foreach ($nodes as $node) {
            $type = $node['type'] ?? null;
            // Two lists in a row stay two only if their markers differ.
            $differs = $type === $last && !$alternate;
            $block = self::block($node, $differs);
            if ($block !== '') {
                $blocks[] = $block;
                $alternate = $differs;
                $last = $type;
            }
        }

        return implode("\n\n", $blocks);
    }

    /**
     * @param array<mixed> $node
     */
    private static function block(array $node, bool $alternate): string
    {
        return match ($node['type'] ?? null) {
            'paragraph' => self::inline($node),
            'heading' => rtrim(str_repeat('#', self::number($node, 'level', 2)) . ' ' . self::inline($node, heading: true)),
            'bulletList' => self::items($node, static fn(): string => $alternate ? '*' : '-'),
            'orderedList' => self::items($node, static fn(int $i): string => (self::number($node, 'start', 1) + $i) . ($alternate ? ')' : '.')),
            'blockquote' => self::quote($node),
            'codeBlock' => self::code($node),
            // Neither "---" nor "***": after a list's marker, those would be one line with it.
            'horizontalRule' => '___',
            'table' => self::table($node),
            'image' => self::media('image', $node, self::text($node, 'alt')),
            'gallery' => self::gallery($node),
            'player' => self::media('player', $node),
            'file' => self::media('file', $node),
            default => throw new MarkdownProblem('Not in Markdown.'),
        };
    }

    /**
     * @param array<mixed> $list
     * @param callable(int): string $marker
     */
    private static function items(array $list, callable $marker): string
    {
        $items = [];
        $tight = true;
        foreach (self::children($list) as $i => $item) {
            $content = '';
            $last = null;
            $alternate = false;
            foreach (self::children($item) as $child) {
                $type = $child['type'] ?? null;
                $differs = $type === $last && !$alternate;
                $block = self::block($child, $differs);
                if ($block === '') {
                    continue;
                }
                // Right below a line of text, only these begin a list; "2." or an empty "-" wouldn't.
                $attached = $content === '' || ($last === 'paragraph' && !str_contains($content, "\n") && preg_match('/^(?:-|1\.) \S/', $block) === 1
                    && in_array($type, ['bulletList', 'orderedList'], true));
                $tight = $tight && $attached;
                $content .= ($content === '' ? '' : ($attached ? "\n" : "\n\n")) . $block;
                $last = $type;
                $alternate = $differs;
            }
            $start = $marker($i);
            $items[] = $content === '' ? $start : $start . ' ' . self::indent($content, strlen($start) + 1);
        }

        return implode($tight ? "\n" : "\n\n", $items);
    }

    /**
     * All lines but the first, and no empty ones.
     */
    private static function indent(string $text, int $by): string
    {
        return preg_replace('/\n(?=[^\n])/', "\n" . str_repeat(' ', $by), $text) ?? $text;
    }

    /**
     * @param array<mixed> $node
     */
    private static function quote(array $node): string
    {
        $content = self::blocks(self::children($node));
        $source = self::text($node, 'source');
        if ($source !== '') {
            $content .= "\n\n— " . self::escape($source);
        }

        return implode("\n", array_map(static fn(string $line): string => $line === '' ? '>' : '> ' . $line, explode("\n", $content)));
    }

    /**
     * @param array<mixed> $node
     */
    private static function code(array $node): string
    {
        $text = rtrim(self::plain($node), "\n");
        $fence = self::backticks($text, 3);

        return $fence . self::text($node, 'language') . "\n" . ($text === '' ? '' : $text . "\n") . $fence;
    }

    /**
     * More backticks than any run of them in the text.
     */
    private static function backticks(string $text, int $atLeast): string
    {
        preg_match_all('/`+/', $text, $runs);

        return str_repeat('`', max([$atLeast, ...array_map(static fn(string $run): int => strlen($run) + 1, $runs[0])]));
    }

    /**
     * @param array<mixed> $node
     */
    private static function plain(array $node): string
    {
        $text = '';
        foreach (self::children($node) as $child) {
            $text .= is_string($child['text'] ?? null) ? $child['text'] : '';
        }

        return $text;
    }

    /**
     * @param array<mixed> $table
     */
    private static function table(array $table): string
    {
        $lines = [];
        foreach (self::children($table) as $i => $row) {
            $cells = array_map(self::cell(...), self::children($row));
            $lines[] = '| ' . implode(' | ', $cells) . ' |';
            if ($i === 0) {
                $lines[] = '|' . str_repeat(' --- |', count($cells));
            }
        }

        return implode("\n", $lines);
    }

    /**
     * @param array<mixed> $cell
     *
     * @throws MarkdownProblem when it has more than a line of text
     */
    private static function cell(array $cell): string
    {
        $text = '';
        foreach (self::children($cell) as $block) {
            $line = ($block['type'] ?? null) === 'paragraph' ? self::inline($block, table: true) : throw new MarkdownProblem('Only text fits into a cell.');
            if ($line !== '' && $text !== '') {
                throw new MarkdownProblem('Only one paragraph fits into a cell.');
            }
            $text .= $line;
        }

        return $text;
    }

    /**
     * @param array<mixed> $node
     */
    private static function gallery(array $node): string
    {
        $items = self::attr($node, 'items');
        $images = [];
        foreach (is_array($items) ? $items : [] as $item) {
            $image = ['attrs' => $item];
            $images[] = self::media('image', $image, self::text($image, 'alt'));
        }

        return implode("\n", $images);
    }

    /**
     * @param array<mixed> $node
     */
    private static function media(string $kind, array $node, string $alt = ''): string
    {
        $caption = self::text($node, 'caption');
        $title = $caption === '' ? '' : ' "' . (preg_replace('/["\\\\]|&(?=#?\w+;)/', '\\\\$0', $caption) ?? '') . '"';

        return '![' . self::escape($alt) . '](' . $kind . ':' . self::number($node, 'mediaId', 0) . $title . ')';
    }

    /**
     * @param array<mixed> $node
     */
    private static function inline(array $node, bool $heading = false, bool $table = false): string
    {
        $segments = self::segments($node);
        $out = '';
        $open = [];
        $lineStart = !$heading && !$table;

        foreach ($segments as $i => $segment) {
            if ($segment['kind'] === 'break') {
                $out .= self::close($open, 0) . "\\\n";
                $lineStart = true;
                continue;
            }

            // What stays open: all that this piece has too, from the outside in. At a space,
            // only what goes on behind it, since formatting can't end right after one.
            $isSpace = $segment['kind'] === 'space';
            $wanted = $isSpace ? ($segments[$i + 1]['marks'] ?? []) : $segment['marks'];
            $keep = 0;
            while ($keep < count($open) && in_array($open[$keep], $wanted, true)) {
                ++$keep;
            }
            $ends = self::close($open, $keep);
            if ($isSpace) {
                $out .= $ends . $segment['text'];
                continue;
            }

            $start = array_values(array_diff($segment['marks'], $open));
            // The longest-lasting one outside.
            usort($start, static fn(string $a, string $b): int => self::lasts($segments, $i, $b) <=> self::lasts($segments, $i, $a));
            $begins = '';
            foreach ($start as $mark) {
                $begins .= self::DELIMITERS[$mark] ?? '[';
                $open[] = $mark;
            }

            $text = $segment['text'];
            $hidden = '';
            if ($segment['kind'] === 'text') {
                [$hideBefore, $hideAfter] = self::toHide(mb_substr($out, -1), $ends, $begins, mb_substr($text, 0, 1));
                if ($hideAfter) {
                    $hidden = self::entity(mb_substr($text, 0, 1));
                    $text = mb_substr($text, 1);
                }
            } else {
                [$hideBefore] = self::toHide(mb_substr($out, -1), $ends, $begins, '`');
            }
            if ($hideBefore) {
                $out = mb_substr($out, 0, -1) . self::entity(mb_substr($out, -1));
            }
            // Before a link, it would make an image.
            if (str_ends_with($out, '!') && str_starts_with($ends . $begins, '[')) {
                $out = substr($out, 0, -1) . '\\!';
            }
            $out .= $ends . $begins . $hidden . match ($segment['kind']) {
                'code' => self::codeSpan($text, $table),
                'address' => '<' . $text . '>',
                default => self::escape($text, $lineStart && $hidden === '', $heading, $table),
            };
            $lineStart = false;
        }

        return $out . self::close($open, 0);
    }

    /**
     * Formatting that ends between a sign and a letter, as in "**(a)**b", or begins between
     * a letter and a sign, counts only if the letter looks like a sign. As an entity, it does.
     *
     * @return array{bool, bool} whether to hide the character before and the one after
     */
    private static function toHide(string $before, string $ends, string $begins, string $after): array
    {
        $kinds = count_chars((string) preg_replace('/\]\(.*?\)(?=[*~\[]|$)/', ']', $ends . $begins), 3);
        if (strpbrk($kinds, '*~') === false || self::isSpace($before) || self::isSpace($after)) {
            return [false, false];
        }
        $mixed = strlen($kinds) > 1;

        return [
            $begins !== '' && ($mixed || self::isSign($after)) && !self::isAsciiSign($before),
            $ends !== '' && ($mixed || self::isSign($before)) && !self::isAsciiSign($after),
        ];
    }

    private static function codeSpan(string $text, bool $table): string
    {
        $ticks = self::backticks($text, 1);
        $pad = preg_match('/^`|`$|^ .*[^ ].* $/D', $text) === 1 ? ' ' : '';

        return $ticks . $pad . ($table ? str_replace('|', '\\|', $text) : $text) . $pad . $ticks;
    }

    /**
     * Over how many pieces a formatting goes on.
     *
     * @param list<Segment> $segments
     */
    private static function lasts(array $segments, int $from, string $mark): int
    {
        $end = $from;
        while (isset($segments[$end]) && ($segments[$end]['kind'] === 'space' || in_array($mark, $segments[$end]['marks'], true))) {
            ++$end;
        }

        return $end - $from;
    }

    /**
     * @param list<string> $open
     */
    private static function close(array &$open, int $keep): string
    {
        $out = '';
        while (count($open) > $keep) {
            $mark = array_pop($open) ?? '';
            $out .= self::DELIMITERS[$mark] ?? '](' . self::destination(substr($mark, strlen('link '))) . ')';
        }

        return $out;
    }

    private static function destination(string $href): string
    {
        $href = str_replace(['<', '>', '|'], ['%3C', '%3E', '%7C'], $href);
        $href = preg_replace('/&(?=#?\w+;)/', '\\\\&', $href) ?? $href;

        return preg_match('/[()]/', $href) === 1 ? "<$href>" : $href;
    }

    private static function isSign(string $char): bool
    {
        return preg_match('/^[\p{P}\p{S}]$/u', $char) === 1;
    }

    private static function isAsciiSign(string $char): bool
    {
        return preg_match('/^[!-\/:-@\[-`{-~]$/D', $char) === 1;
    }

    private static function isSpace(string $char): bool
    {
        return $char === '' || preg_match('/^' . self::SPACE . '$/uD', $char) === 1;
    }

    private static function entity(string $char): string
    {
        return '&#' . mb_ord($char) . ';';
    }

    /**
     * Whatever would mean something in Markdown, so that it is read as plain text.
     */
    private static function escape(string $text, bool $lineStart = false, bool $heading = false, bool $table = false): string
    {
        $rules = [
            '/[\\\\`*\[\]<~' . ($heading ? '#' : '') . ($table ? '|' : '') . ']/u' => '\\\\$0',
            '/(?<![\p{L}\p{N}])_|_(?![\p{L}\p{N}])/u' => '\\\\_',
            '/&(?=#?\w+;)/u' => '\\\\&',
            // Addresses would become links.
            '~(?<=http|https|ftp)://~iu' => '\\\\://',
            '/(?<=www)\./iu' => '\\\\.',
            '/(?<=[\w.+-])@(?=[\w-])/u' => '\\\\@',
        ];
        if ($lineStart) {
            $rules['/^[#>+=:|-]/u'] = '\\\\$0';
            $rules['/^(\d{1,9})(?=[.)](?:\s|$))/u'] = '$1\\\\';
        }

        return preg_replace(array_keys($rules), array_values($rules), $text) ?? throw new MarkdownProblem('Not readable as text.');
    }

    /**
     * The text of a paragraph or heading in pieces of equal formatting, with the spaces
     * around a piece on their own, and none at the start or end of a line.
     *
     * @param array<mixed> $node
     *
     * @return list<Segment>
     */
    private static function segments(array $node): array
    {
        $segments = [];
        foreach (self::pieces($node) as $piece) {
            $link = 'link ' . trim($piece['text']);
            $parts = match ($piece['kind']) {
                'text' => preg_split('/^(' . self::SPACE . '+)|(' . self::SPACE . '+)$/uD', $piece['text'], -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY),
                default => [$piece['text']],
            };
            foreach ($parts === false ? throw new MarkdownProblem('Not readable as text.') : $parts as $part) {
                $segment = match (true) {
                    $piece['kind'] !== 'text' => $piece,
                    preg_match('/^' . self::SPACE . '+$/uD', $part) === 1 => ['kind' => 'space', 'text' => $part, 'marks' => []],
                    // A link that shows its own address is shorter as <https://example.org>.
                    in_array($link, $piece['marks'], true) && preg_match('~^https?://[^\s<>|]+$~uD', $part) === 1
                        => ['kind' => 'address', 'text' => $part, 'marks' => array_values(array_diff($piece['marks'], [$link]))],
                    default => ['kind' => 'text', 'text' => $part, 'marks' => $piece['marks']],
                };
                $last = array_key_last($segments);
                $afterSpace = $last !== null && $segments[$last]['kind'] === 'space';
                if ($segment['kind'] === 'space' && ($last === null || $segments[$last]['kind'] === 'break')) {
                    continue;
                }
                if ($segment['kind'] === 'space' && $afterSpace) {
                    $segments[$last]['text'] = self::squeeze($segments[$last]['text'] . $part);
                    continue;
                }
                if ($segment['kind'] === 'break' && $afterSpace) {
                    array_pop($segments);
                }
                $segments[] = $segment;
            }
        }
        while ($segments !== [] && in_array($segments[count($segments) - 1]['kind'], ['space', 'break'], true)) {
            array_pop($segments);
        }

        return $segments;
    }

    /**
     * The text nodes, with neighbours of equal formatting as one.
     *
     * @param array<mixed> $node
     *
     * @return list<Segment>
     */
    private static function pieces(array $node): array
    {
        $pieces = [];
        foreach (self::children($node) as $child) {
            if (($child['type'] ?? null) === 'hardBreak') {
                $pieces[] = ['kind' => 'break', 'text' => '', 'marks' => []];
                continue;
            }
            $kind = 'text';
            $marks = [];
            foreach (is_array($child['marks'] ?? null) ? $child['marks'] : [] as $mark) {
                $type = is_array($mark) ? ($mark['type'] ?? null) : null;
                if ($type === 'code') {
                    $kind = 'code';
                } elseif (is_array($mark) && is_string($type)) {
                    $marks[] = $type === 'link' ? 'link ' . self::text($mark, 'href') : $type;
                }
            }
            sort($marks);
            $text = is_string($child['text'] ?? null) ? self::squeeze($child['text']) : '';
            $last = count($pieces) - 1;
            if ($last >= 0 && $pieces[$last]['kind'] === $kind && $pieces[$last]['marks'] === $marks) {
                $pieces[$last]['text'] = self::squeeze($pieces[$last]['text'] . $text);
            } else {
                $pieces[] = ['kind' => $kind, 'text' => $text, 'marks' => $marks];
            }
        }

        return $pieces;
    }

    /**
     * What has to survive, in a form that can be compared.
     *
     * @param list<array<mixed>> $nodes
     *
     * @return list<mixed>
     */
    private static function canonical(array $nodes): array
    {
        $blocks = [];
        foreach ($nodes as $node) {
            $block = match ($node['type'] ?? null) {
                'paragraph' => self::words($node),
                'heading' => ['heading', self::attr($node, 'level'), self::words($node)],
                'blockquote' => self::canonicalQuote($node),
                'codeBlock' => ['codeBlock', self::text($node, 'language'), rtrim(self::plain($node), "\n")],
                'image', 'player', 'file' => [$node['type'], self::attr($node, 'mediaId'), self::text($node, 'alt'), self::text($node, 'caption')],
                'gallery' => self::canonicalGallery($node),
                default => [$node['type'] ?? null, $node['attrs'] ?? [], self::canonical(self::children($node))],
            };
            if ($block !== []) {
                $blocks[] = $block;
            }
        }

        return $blocks;
    }

    /**
     * @param array<mixed> $node
     *
     * @return list<mixed>
     */
    private static function canonicalQuote(array $node): array
    {
        $content = self::children($node);
        $source = self::text($node, 'source');
        // From before quotes had a source: the same text, in its last paragraph.
        if ($source === '') {
            ['source' => $source, 'content' => $content] = Markdown::splitSource($content);
        }

        return ['blockquote', $source, self::canonical($content)];
    }

    /**
     * @param array<mixed> $node
     *
     * @return list<mixed>
     */
    private static function canonicalGallery(array $node): array
    {
        $items = self::attr($node, 'items');
        $images = [];
        foreach (is_array($items) ? $items : [] as $item) {
            $image = ['attrs' => $item];
            $images[] = ['image', self::attr($image, 'mediaId'), self::text($image, 'alt'), ''];
        }

        return count($images) === 1 ? $images[0] : ['gallery', $images];
    }

    /**
     * Every word with its formatting. Spaces have none.
     *
     * @param array<mixed> $node
     *
     * @return list<array{string, string}>
     */
    private static function words(array $node): array
    {
        $words = [];
        foreach (self::segments($node) as $segment) {
            $marks = $segment['kind'] === 'address' ? [...$segment['marks'], 'link ' . $segment['text']] : $segment['marks'];
            $marks = array_map(UrlEncoder::unescapeAndEncode(...), $marks);
            sort($marks);
            $style = ($segment['kind'] === 'code' ? 'code ' : '') . ($segment['kind'] === 'break' ? 'break' : implode(',', $marks));
            $parts = $segment['kind'] === 'text'
                ? preg_split('/(' . self::SPACE . '+)/u', $segment['text'], -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY)
                : [$segment['text']];
            foreach ($parts === false ? [] : $parts as $part) {
                $isSpace = $segment['kind'] !== 'code' && preg_match('/^' . self::SPACE . '+$/uD', $part) === 1;
                $last = count($words) - 1;
                if ($last >= 0 && !$isSpace && $words[$last][0] === $style) {
                    $words[$last][1] .= $part;
                } else {
                    $words[] = [$isSpace ? 'space' : $style, $part];
                }
            }
        }

        return $words;
    }
}
