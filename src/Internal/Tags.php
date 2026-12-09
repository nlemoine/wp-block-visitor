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
    private const array VOID_ELEMENTS = [
        'area', 'base', 'br', 'col', 'embed', 'hr', 'img', 'input', 'link', 'meta', 'param', 'source', 'track', 'wbr',
    ];

    private function __construct()
    {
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
     * Whether the trailing slash of a tag closes it. HTML only honors it in SVG and MathML
     * content: `<div/>` opens a div, `<path/>` inside an svg opens nothing.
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
