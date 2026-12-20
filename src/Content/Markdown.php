<?php

declare(strict_types=1);

namespace Edict\Content;

use League\CommonMark\Environment\Environment;
use League\CommonMark\Extension\Autolink\AutolinkExtension;
use League\CommonMark\Extension\CommonMark\CommonMarkCoreExtension;
use League\CommonMark\Extension\CommonMark\Node\Block\BlockQuote;
use League\CommonMark\Extension\CommonMark\Node\Block\FencedCode;
use League\CommonMark\Extension\CommonMark\Node\Block\Heading;
use League\CommonMark\Extension\CommonMark\Node\Block\HtmlBlock;
use League\CommonMark\Extension\CommonMark\Node\Block\IndentedCode;
use League\CommonMark\Extension\CommonMark\Node\Block\ListBlock;
use League\CommonMark\Extension\CommonMark\Node\Block\ListItem;
use League\CommonMark\Extension\CommonMark\Node\Block\ThematicBreak;
use League\CommonMark\Extension\CommonMark\Node\Inline\Code;
use League\CommonMark\Extension\CommonMark\Node\Inline\Emphasis;
use League\CommonMark\Extension\CommonMark\Node\Inline\HtmlInline;
use League\CommonMark\Extension\CommonMark\Node\Inline\Image;
use League\CommonMark\Extension\CommonMark\Node\Inline\Link;
use League\CommonMark\Extension\CommonMark\Node\Inline\Strong;
use League\CommonMark\Extension\Strikethrough\Strikethrough;
use League\CommonMark\Extension\Strikethrough\StrikethroughExtension;
use League\CommonMark\Extension\Table\Table;
use League\CommonMark\Extension\Table\TableCell;
use League\CommonMark\Extension\Table\TableExtension;
use League\CommonMark\Extension\Table\TableRow;
use League\CommonMark\Extension\Table\TableSection;
use League\CommonMark\Node\Block\Paragraph;
use League\CommonMark\Node\Inline\Newline;
use League\CommonMark\Node\Inline\Text;
use League\CommonMark\Node\Node;
use League\CommonMark\Parser\MarkdownParser;

/**
 * Markdown to Edict's own body format (see Body), for text written outside the editor:
 * CommonMark with tables, strikethrough and bare web addresses as links. No HTML is ever
 * made from it. What the format can't hold is refused with a message, never dropped.
 * MarkdownWriter goes the other way.
 *
 * @phpstan-type Marks list<array<string, mixed>>
 */
final class Markdown
{
    public const MAX_BYTES = 500_000;
    private const MAX_NESTING = 30;

    /**
     * @return array{type: 'doc', content: list<array<string, mixed>>} a clean document
     *
     * @throws MarkdownProblem
     */
    public static function toBody(string $markdown): array
    {
        if (strlen($markdown) > self::MAX_BYTES) {
            throw new MarkdownProblem('The text is too long.');
        }
        if (!mb_check_encoding($markdown, 'UTF-8')) {
            throw new MarkdownProblem('The text must be UTF-8.');
        }
        $environment = new Environment(['max_nesting_level' => self::MAX_NESTING, 'max_delimiters_per_line' => 1000]);
        $environment->addExtension(new CommonMarkCoreExtension());
        $environment->addExtension(new TableExtension());
        $environment->addExtension(new StrikethroughExtension());
        $environment->addExtension(new AutolinkExtension());

        return Body::clean(['type' => 'doc', 'content' => self::blocks((new MarkdownParser($environment))->parse($markdown))]);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function blocks(Node $parent): array
    {
        $blocks = [];
        foreach ($parent->children() as $node) {
            $blocks[] = self::block($node);
        }

        return $blocks;
    }

    /**
     * @return array<string, mixed>
     */
    private static function block(Node $node): array
    {
        return match (true) {
            $node instanceof Paragraph => self::media($node) ?? self::node('paragraph', self::inline($node, [])),
            $node instanceof Heading => self::heading($node),
            $node instanceof BlockQuote => self::quote($node),
            $node instanceof ListBlock => self::listBlock($node),
            $node instanceof FencedCode => self::code($node->getLiteral(), strtolower($node->getInfoWords()[0] ?? '')),
            $node instanceof IndentedCode => self::code($node->getLiteral(), ''),
            $node instanceof ThematicBreak => ['type' => 'horizontalRule'],
            $node instanceof Table => self::table($node),
            $node instanceof HtmlBlock => throw self::html($node->getLiteral()),
            default => throw new MarkdownProblem('This Markdown isn’t supported: ' . $node::class . '.'),
        };
    }

    /**
     * @return array<string, mixed>
     */
    private static function heading(Heading $node): array
    {
        $level = $node->getLevel();
        if ($level < 2 || $level > 4) {
            throw new MarkdownProblem($level === 1
                ? 'Headings start at “##”: the title is a field of its own, not part of the text.'
                : 'Headings go down to “####” only.');
        }

        return self::node('heading', self::inline($node, []), ['level' => $level]);
    }

    /**
     * @return array<string, mixed>
     */
    private static function quote(BlockQuote $node): array
    {
        ['source' => $source, 'content' => $blocks] = self::splitSource(self::blocks($node));

        return $source === '' ? self::node('blockquote', self::atLeastAParagraph($blocks)) : self::node('blockquote', $blocks, ['source' => $source]);
    }

    /**
     * A quote's last paragraph says where it is from if it starts with a dash. With a link or
     * other formatting it stays text, because a source has none.
     *
     * @template T of array<mixed>
     *
     * @param list<T> $blocks
     *
     * @return array{source: string, content: list<T>}
     */
    public static function splitSource(array $blocks): array
    {
        $last = count($blocks) > 1 ? $blocks[count($blocks) - 1] : [];
        $content = ($last['type'] ?? null) === 'paragraph' && is_array($last['content'] ?? null) ? $last['content'] : [];
        $only = count($content) === 1 && is_array($content[0] ?? null) && !isset($content[0]['marks']) ? ($content[0]['text'] ?? null) : null;
        if (!is_string($only) || mb_strlen($only) > Body::MAX_SHORT_TEXT || preg_match('/^(?:—|–|―|--)\s*(\S.*)$/uD', $only, $source) !== 1) {
            return ['source' => '', 'content' => $blocks];
        }
        array_pop($blocks);

        return ['source' => $source[1], 'content' => $blocks];
    }

    /**
     * Images, players and files are named by their ID, as in ![What it shows](image:12 "Caption"),
     * in a paragraph of their own. Several images in one paragraph are a gallery.
     *
     * @return array<string, mixed>|null null for a paragraph of text
     */
    private static function media(Paragraph $node): ?array
    {
        $items = [];
        foreach ($node->children() as $child) {
            if ($child instanceof Image) {
                $items[] = $child;
            } elseif (!$child instanceof Newline && !($child instanceof Text && trim($child->getLiteral()) === '')) {
                return null;
            }
        }
        $items = array_map(self::mediaItem(...), $items);
        if (count($items) < 2) {
            return $items[0] ?? null;
        }

        $images = [];
        foreach ($items as ['type' => $type, 'attrs' => $attrs]) {
            if ($type !== 'image') {
                throw new MarkdownProblem('Only images can stand together, as a gallery. A player or file needs a paragraph of its own.');
            }
            if ($attrs['caption'] !== '') {
                throw new MarkdownProblem('Images in one paragraph are a gallery, and a gallery has no captions. For captions, put a blank line between the images.');
            }
            $images[] = ['mediaId' => $attrs['mediaId'], 'alt' => $attrs['alt'] ?? ''];
        }
        $gallery = ['type' => 'gallery', 'attrs' => ['items' => $images]];
        $problem = Body::problem($gallery);

        return $problem === null ? $gallery : throw new MarkdownProblem($problem);
    }

    /**
     * @return array{type: string, attrs: array{mediaId: int, alt?: string, caption: string}}
     */
    private static function mediaItem(Image $image): array
    {
        if (preg_match('/^(image|player|file):([1-9][0-9]{0,17})$/D', $image->getUrl(), $match) !== 1) {
            throw new MarkdownProblem('This image can’t be shown: “' . mb_substr($image->getUrl(), 0, 100) . '”. Upload it first, then name it by its ID, as in ![What it shows](image:12 "Caption").');
        }
        $alt = trim(self::plain($image));
        $caption = trim($image->getTitle() ?? '');
        foreach ([$alt, $caption] as $text) {
            if (mb_strlen($text) > Body::MAX_SHORT_TEXT) {
                throw new MarkdownProblem('Descriptions and captions can have up to ' . Body::MAX_SHORT_TEXT . ' characters: “' . mb_substr($text, 0, 60) . '…”.');
            }
        }
        if ($match[1] === 'image') {
            return ['type' => 'image', 'attrs' => ['mediaId' => (int) $match[2], 'alt' => $alt, 'caption' => $caption]];
        }
        if ($alt !== '') {
            throw new MarkdownProblem('A player or file has no description, only a caption: ![](' . $match[0] . ' "Caption").');
        }

        return ['type' => $match[1], 'attrs' => ['mediaId' => (int) $match[2], 'caption' => $caption]];
    }

    /**
     * An image's description: what its brackets hold, without any formatting.
     */
    private static function plain(Node $node): string
    {
        $text = '';
        foreach ($node->children() as $child) {
            $text .= match (true) {
                $child instanceof Newline => ' ',
                $child instanceof Text, $child instanceof Code, $child instanceof HtmlInline => $child->getLiteral(),
                default => self::plain($child),
            };
        }

        return $text;
    }

    /**
     * @return array<string, mixed>
     */
    private static function listBlock(ListBlock $list): array
    {
        $items = [];
        foreach ($list->children() as $item) {
            if ($item instanceof ListItem) {
                $blocks = self::blocks($item);
                // The editor's list items start with a paragraph, whatever follows.
                if (($blocks[0]['type'] ?? null) !== 'paragraph') {
                    array_unshift($blocks, ['type' => 'paragraph']);
                }
                $items[] = self::node('listItem', $blocks);
            }
        }
        $data = $list->getListData();

        return $data->type === ListBlock::TYPE_ORDERED
            ? self::node('orderedList', $items, ['start' => $data->start ?? 1])
            : self::node('bulletList', $items);
    }

    /**
     * @return array<string, mixed>
     */
    private static function code(string $text, string $language): array
    {
        $text = rtrim($text, "\n");

        return self::node('codeBlock', $text === '' ? [] : [['type' => 'text', 'text' => $text]], ['language' => $language]);
    }

    /**
     * @return array<string, mixed>
     */
    private static function table(Table $table): array
    {
        $rows = [];
        foreach ($table->children() as $section) {
            foreach ($section instanceof TableSection ? $section->children() : [] as $row) {
                $cells = [];
                foreach ($row instanceof TableRow ? $row->children() : [] as $cell) {
                    if ($cell instanceof TableCell) {
                        $cells[] = self::node(
                            $cell->getType() === TableCell::TYPE_HEADER ? 'tableHeader' : 'tableCell',
                            [self::node('paragraph', self::inline($cell, []))],
                        );
                    }
                }
                $rows[] = self::node('tableRow', $cells);
            }
        }

        return self::node('table', $rows);
    }

    /**
     * @param Marks $marks
     *
     * @return list<array<string, mixed>>
     */
    private static function inline(Node $parent, array $marks): array
    {
        $nodes = [];
        foreach ($parent->children() as $node) {
            $more = match (true) {
                $node instanceof Text => self::text($node->getLiteral(), $marks),
                $node instanceof Newline => $node->getType() === Newline::HARDBREAK ? [['type' => 'hardBreak']] : self::text(' ', $marks),
                $node instanceof Code => self::text($node->getLiteral(), self::codeMarks($marks)),
                $node instanceof Strong => self::inline($node, self::with($marks, ['type' => 'bold'])),
                $node instanceof Emphasis => self::inline($node, self::with($marks, ['type' => 'italic'])),
                $node instanceof Strikethrough => self::inline($node, self::with($marks, ['type' => 'strike'])),
                $node instanceof Link => self::inline($node, self::with($marks, self::link($node->getUrl()))),
                $node instanceof Image => throw new MarkdownProblem('An image needs a paragraph of its own, with an empty line before and after it.'),
                $node instanceof HtmlInline => throw self::html($node->getLiteral()),
                default => throw new MarkdownProblem('This Markdown isn’t supported: ' . $node::class . '.'),
            };
            foreach ($more as $next) {
                $last = array_key_last($nodes);
                // The parser splits text at every special character; the editor doesn't.
                if ($last !== null && $next['type'] === 'text' && $nodes[$last]['type'] === 'text'
                    && ($next['marks'] ?? []) === ($nodes[$last]['marks'] ?? [])
                    && is_string($nodes[$last]['text'] ?? null) && is_string($next['text'] ?? null)) {
                    $nodes[$last]['text'] .= $next['text'];
                } else {
                    $nodes[] = $next;
                }
            }
        }

        return $nodes;
    }

    /**
     * @param Marks $marks
     *
     * @return list<array<string, mixed>>
     */
    private static function text(string $text, array $marks): array
    {
        return match (true) {
            $text === '' => [],
            $marks === [] => [['type' => 'text', 'text' => $text]],
            default => [['type' => 'text', 'text' => $text, 'marks' => $marks]],
        };
    }

    /**
     * @param Marks $marks
     * @param array<string, mixed> $mark
     *
     * @return Marks
     */
    private static function with(array $marks, array $mark): array
    {
        return in_array($mark['type'], array_column($marks, 'type'), true) ? $marks : [...$marks, $mark];
    }

    /**
     * In the editor, code goes with no other mark. Inside a link, the link matters more.
     *
     * @param Marks $marks
     *
     * @return Marks
     */
    private static function codeMarks(array $marks): array
    {
        foreach ($marks as $mark) {
            if ($mark['type'] === 'link') {
                return [$mark];
            }
        }

        return [['type' => 'code']];
    }

    /**
     * @return array<string, mixed>
     */
    private static function link(string $url): array
    {
        if (!Body::canLinkTo($url)) {
            throw new MarkdownProblem('This link can’t be used: “' . mb_substr($url, 0, 100) . '”. Links start with https://, http://, mailto:, tel:, / or #.');
        }

        return ['type' => 'link', 'attrs' => ['href' => $url]];
    }

    private static function html(string $html): MarkdownProblem
    {
        return new MarkdownProblem('HTML isn’t supported: “' . mb_substr(trim($html), 0, 60) . '”. Use Markdown, or put it in a code block to show it.');
    }

    /**
     * @param list<array<string, mixed>> $blocks
     *
     * @return list<array<string, mixed>>
     */
    private static function atLeastAParagraph(array $blocks): array
    {
        return $blocks === [] ? [['type' => 'paragraph']] : $blocks;
    }

    /**
     * @param list<array<string, mixed>> $content
     * @param array<string, mixed> $attrs
     *
     * @return array<string, mixed>
     */
    private static function node(string $type, array $content, array $attrs = []): array
    {
        return ['type' => $type] + ($attrs === [] ? [] : ['attrs' => $attrs]) + ($content === [] ? [] : ['content' => $content]);
    }
}
