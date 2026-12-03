<?php

declare(strict_types=1);

namespace n5s\BlockVisitor\Internal;

use WP_HTML_Tag_Processor;

/**
 * What `BlockNode` needs to know about the tags of an HTML chunk.
 *
 * Pure functions over a string, so they can be tested with plain markup. They read the chunk
 * with the WordPress HTML API rather than searching the text, which would also match inside
 * comments.
 *
 * @internal Used by `BlockNode`; not part of the supported API.
 */
final class Tags
{
    /**
     * HTML elements that never have a closing tag.
     *
     * @see https://html.spec.whatwg.org/multipage/syntax.html#void-elements
     */
    public const array VOID_ELEMENTS = [
        'area', 'base', 'br', 'col', 'embed', 'hr', 'img', 'input', 'link', 'meta', 'param', 'source', 'track', 'wbr',
    ];

    /**
     * Elements whose content the WordPress HTML API reads as part of their opening token, so
     * their closing tag is never visited.
     *
     * @see https://html.spec.whatwg.org/multipage/syntax.html#raw-text-elements
     */
    private const array RAW_TEXT_ELEMENTS = [
        'iframe', 'noembed', 'noframes', 'script', 'style', 'textarea', 'title', 'xmp',
    ];

    /**
     * Elements whose opening tag ends a paragraph still open: a `p` cannot hold them, so the
     * HTML parser closes it first, and a `</p>` written after them would open an empty one.
     *
     * @see https://html.spec.whatwg.org/multipage/parsing.html#parsing-main-inbody
     */
    private const array PARAGRAPH_ENDERS = [
        'address', 'article', 'aside', 'blockquote', 'center', 'dd', 'details', 'dialog', 'dir', 'div', 'dl', 'dt',
        'fieldset', 'figcaption', 'figure', 'footer', 'form', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'header', 'hgroup',
        'hr', 'li', 'listing', 'main', 'menu', 'nav', 'ol', 'p', 'plaintext', 'pre', 'search', 'section', 'summary',
        'table', 'ul', 'xmp',
    ];

    /**
     * Elements an open paragraph is not closed through: it is out of reach behind them.
     *
     * @see https://html.spec.whatwg.org/multipage/parsing.html#has-an-element-in-button-scope
     */
    private const array PARAGRAPH_BOUNDARIES = [
        'applet', 'button', 'caption', 'html', 'marquee', 'math', 'object', 'svg', 'table', 'td', 'template', 'th',
    ];

    private function __construct()
    {
    }

    /**
     * The elements the markup leaves open, outermost first.
     *
     * A closer also ends the elements still open inside the one it closes, and a block-level
     * opener ends a paragraph still open, as in a browser.
     *
     * @return list<string>|null Lowercase tag names. An empty list when the markup closes every
     *                           element it opens or only opens void ones, null when it holds no
     *                           opening tag at all, as plain text or a lone closing tag.
     */
    public static function openElements(string $html): ?array
    {
        $processor = new WP_HTML_Tag_Processor($html);
        $open = [];
        $found = false;
        while ($processor->next_tag(['tag_closers' => 'visit'])) {
            $tagName = \strtolower((string) $processor->get_tag());

            if ($processor->is_tag_closer()) {
                $index = \array_search($tagName, \array_reverse($open, true), true);
                if ($index !== false) {
                    \array_splice($open, $index);
                }
                continue;
            }

            $found = true;
            if (\in_array($tagName, self::PARAGRAPH_ENDERS, true)) {
                $open = self::withoutOpenParagraph($open);
            }
            if (\in_array($tagName, self::VOID_ELEMENTS, true) || \in_array($tagName, self::RAW_TEXT_ELEMENTS, true)) {
                continue;
            }
            if ($processor->has_self_closing_flag() && self::isForeign($tagName, $open)) {
                continue;
            }
            $open[] = $tagName;
        }

        return $found ? $open : null;
    }

    /**
     * The open elements once the innermost paragraph within reach is closed, with everything
     * still open inside it.
     *
     * @param list<string> $open
     * @return list<string>
     */
    private static function withoutOpenParagraph(array $open): array
    {
        for ($index = \count($open) - 1; $index >= 0; $index--) {
            if ($open[$index] === 'p') {
                return \array_slice($open, 0, $index);
            }
            if (\in_array($open[$index], self::PARAGRAPH_BOUNDARIES, true)) {
                break;
            }
        }

        return $open;
    }

    /**
     * Whether a tag belongs to SVG or MathML content, the only place where HTML honors the
     * self-closing slash: `<path/>` inside an svg opens nothing, `<div/>` opens a div.
     *
     * @param list<string> $open The elements open around the tag.
     */
    private static function isForeign(string $tagName, array $open): bool
    {
        return $tagName === 'svg'
            || $tagName === 'math'
            || \in_array('svg', $open, true)
            || \in_array('math', $open, true);
    }

    /**
     * Where the children of an empty container go in its markup.
     *
     * Inside the last empty `div`, which is the one the editor leaves for the inner blocks of a
     * cover, a media-text or a legacy group (an empty `figure` or `video` after it is media, not a
     * slot); otherwise, as in a details block whose summary holds text, before the last closing
     * tag. Null when the markup has no closing tag.
     */
    public static function emptyPosition(string $html): ?int
    {
        // The processor knows where each token lies but only exposes it through a bookmark, which
        // subclasses can read.
        $processor = new class ($html) extends WP_HTML_Tag_Processor {
            /**
             * @return array{int, int}|null Start offset and length of the current token.
             */
            public function tokenSpan(): ?array
            {
                return $this->set_bookmark('token')
                    ? [$this->bookmarks['token']->start, $this->bookmarks['token']->length]
                    : null;
            }
        };

        $lastCloser = null;
        $lastEmpty = null;
        // The last opener, with the offset right after it, as long as only whitespace followed.
        $opener = null;
        // How many svg or math elements are open, the only place where a trailing slash closes a tag.
        $foreign = 0;
        while ($processor->next_token()) {
            $type = $processor->get_token_type();
            if ($type === '#text') {
                if (\trim($processor->get_modifiable_text()) !== '') {
                    $opener = null;
                }
                continue;
            }

            if ($type !== '#tag') {
                $opener = null;
                continue;
            }

            $span = $processor->tokenSpan();
            $tagName = \strtolower((string) $processor->get_tag());
            $isCloser = $processor->is_tag_closer();
            $hasSlash = $processor->has_self_closing_flag();
            $selfClosed = self::isSelfClosed($tagName, $hasSlash, $foreign);
            $foreign = self::foreignDepth($foreign, $tagName, $isCloser, $hasSlash);

            if ($isCloser) {
                $lastCloser = $span[0] ?? $lastCloser;
                if ($tagName === 'div' && $opener !== null && $opener[0] === $tagName) {
                    $lastEmpty = $opener[1];
                }
                $opener = null;
                continue;
            }

            $opener = $span !== null && !$selfClosed && !\in_array($tagName, self::VOID_ELEMENTS, true)
                ? [$tagName, $span[0] + $span[1]]
                : null;
        }

        return $lastEmpty ?? $lastCloser;
    }

    /**
     * Whether the trailing slash of a tag closes it, as in `openElements()`: `<div/>` opens a
     * div, `<path/>` inside an svg opens nothing.
     *
     * @param int $foreign How many svg or math elements are open around the tag.
     */
    private static function isSelfClosed(string $tagName, bool $hasSlash, int $foreign): bool
    {
        return $hasSlash && ($foreign > 0 || $tagName === 'svg' || $tagName === 'math');
    }

    /**
     * How many svg or math elements are open once the given tag is read.
     */
    private static function foreignDepth(int $depth, string $tagName, bool $isCloser, bool $hasSlash): int
    {
        if ($tagName !== 'svg' && $tagName !== 'math') {
            return $depth;
        }

        if ($isCloser) {
            return \max(0, $depth - 1);
        }

        return $hasSlash ? $depth : $depth + 1;
    }
}
