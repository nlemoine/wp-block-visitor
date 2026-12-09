<?php

declare(strict_types=1);

namespace n5s\BlockVisitor\Tests\Unit\Internal;

use n5s\BlockVisitor\Internal\Tags;
use n5s\BlockVisitor\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

final class TagsTest extends TestCase
{
    #[DataProvider('emptyPositionProvider')]
    public function testEmptyPositionIsWhereTheChildrenGo(string $html, ?int $expected): void
    {
        $this->assertSame($expected, Tags::emptyPosition($html));
    }

    /**
     * Each case is the markup split where the children go, so the expected position reads as
     * the length of the first half.
     *
     * @return \Iterator<string, array{string, int|null}>
     */
    public static function emptyPositionProvider(): \Iterator
    {
        $inside = static fn (string $before, string $after): array => [$before . $after, \strlen($before)];

        yield 'empty group' => $inside('<div class="wp-block-group">', '</div>');
        yield 'legacy group' => $inside('<div class="wp-block-group"><div class="wp-block-group__inner-container">', '</div></div>');
        yield 'empty cover' => $inside(
            '<div class="wp-block-cover"><span aria-hidden="true" class="wp-block-cover__background has-background-dim"></span><div class="wp-block-cover__inner-container">',
            '</div></div>',
        );
        yield 'empty media-text' => $inside(
            '<div class="wp-block-media-text"><figure class="wp-block-media-text__media"></figure><div class="wp-block-media-text__content">',
            '</div></div>',
        );
        yield 'empty media-text with the media on the right' => $inside(
            '<div class="wp-block-media-text has-media-on-the-right"><div class="wp-block-media-text__content">',
            '</div><figure class="wp-block-media-text__media"></figure></div>',
        );
        yield 'media-text with a video on the right' => $inside(
            '<div class="wp-block-media-text has-media-on-the-right"><div class="wp-block-media-text__content">',
            '</div><figure class="wp-block-media-text__media"><video controls src="x.mp4"></video></figure></div>',
        );
        yield 'empty list' => $inside('<ul class="wp-block-list">', '</ul>');
        yield 'details keep the summary before the children' => $inside('<details class="wp-block-details"><summary>Title</summary>', '</details>');
        yield 'empty quote' => $inside('<blockquote class="wp-block-quote">', '</blockquote>');
        yield 'whitespace inside still counts as empty' => $inside('<div class="wp-block-group">', "\n</div>");
        yield 'a filled content element falls back to the last closer, not to an empty figure' => $inside(
            '<div class="wp-block-media-text"><figure class="wp-block-media-text__media"></figure><div class="wp-block-media-text__content"><p>raw</p></div>',
            '</div>',
        );
        yield 'paragraph with text' => $inside('<p>x', '</p>');
        yield 'a div holding only a void element is not empty' => $inside("<div><br>\n", '</div>');
        yield 'closer inside a comment does not count' => $inside('<!-- </div> --><div>', '</div>');
        yield 'self-closing flag on a div is ignored, so the div is the empty one' => $inside('<div class="o"><div class="i"/>', '</div></div>');
        yield 'self-closing flag inside svg closes the tag' => $inside('<div><svg><g/></svg>', '</div>');
        yield 'self-closing svg does not open foreign content' => $inside('<div><svg/><div class="i"/>', '</div></div>');
        yield 'a div after a closed svg is an HTML element again' => $inside('<div><svg><g/></svg><div class="i"/>', '</div></div>');
        yield 'a self-closed div inside svg opens nothing' => $inside('<div><svg><div/></div></svg>', '</div>');
        yield 'a self-closed div inside math opens nothing' => $inside('<div><math><div/></div></math>', '</div>');
        yield 'a closed svg inside another still leaves foreign content' => $inside('<div><svg><svg></svg><div/></div></svg>', '</div>');
        yield 'a stray svg closer does not count below none' => $inside('<div></svg><svg><div/></div></svg>', '</div>');
        yield 'void element' => ['<br>', null];
        yield 'no tag' => ['text', null];
    }
}
