<?php

declare(strict_types=1);

namespace n5s\BlockVisitor\Tests\Integration;

use Generator;
use n5s\BlockVisitor\BlockNode;
use n5s\BlockVisitor\BlockTraverser;
use n5s\BlockVisitor\Exception\RuntimeException;
use n5s\BlockVisitor\Tests\Support\RecordingVisitor;
use n5s\BlockVisitor\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Random\Engine\Mt19937;
use Random\Randomizer;

/**
 * A traversal that changes nothing must serialize exactly like WordPress does.
 */
final class RoundTripTest extends TestCase
{
    private const array NAMES = ['paragraph', 'core/group', 'columns', 'core/list-item', 'acme/card', 'my-plugin/hero_banner'];

    /**
     * Attributes as a delimiter may hold them: characters the serializer escapes, nesting,
     * a numeric key, and one the parser matches but cannot decode.
     *
     * Not among them: keys that are all numeric and in order, such as `{"0":"a","1":"b"}`.
     * WordPress writes those back as a list its parser no longer reads; the node keeps the
     * object, which the unit tests cover. Nor a value JSON cannot encode, the other documented
     * difference, see `testAttributesJsonCannotEncodeAreDroppedByWordPressAndRefusedHere()`.
     */
    private const array ATTRS = [
        '',
        '',
        ' {}',
        ' {"align":"wide"}',
        ' {"className":"is-style-a  b"}',
        ' {"content":"a -- b <b> & "q""}',
        ' {"url":"https://example.com/?a=1&b=2","label":"<em>raw</em>"}',
        ' {"nested":{"list":[1,2.5,{"deep":null}],"flag":true}}',
        ' {"text":"é ü 日本 🙂"}',
        ' {"0":"zero","label":"one"}',
        ' {"undecodable":}',
    ];

    /**
     * What a block holds around its inner blocks.
     */
    private const array CHUNKS = ['', '', "\n", "\n\n", '<p>text</p>', "\n<div class=\"wp-block-group\">", "</div>\n", '<!-- a comment -->', 'plain text'];

    /**
     * What sits between two top-level blocks.
     */
    private const array GAPS = ['', "\n\n", "\n\n", "\n", '  ', '<p>loose html</p>'];

    /**
     * Markup the parser has to recover from.
     */
    private const array BROKEN = [
        '<!-- wp:group --><div>never closed',
        '<!-- /wp:paragraph -->',
        '<!-- wp:paragraph {"cut": -->',
        '<!-- wp:Not-A-Name -->x<!-- /wp:Not-A-Name -->',
        '<!-- wp:quote --><!-- wp:paragraph -->mismatch<!-- /wp:quote -->',
    ];

    /**
     * @return Generator<string, array{string}>
     */
    public static function documentProvider(): Generator
    {
        foreach (['demo.html', 'demo-simple.html'] as $fixture) {
            yield $fixture => [self::fixture($fixture)];
        }

        yield 'inline markup' => ['<!-- wp:group --><div class="wp-block-group"><!-- wp:paragraph --><p>A</p><!-- /wp:paragraph --></div><!-- /wp:group -->'];
        yield 'freeform only' => ["<p>Not a block</p>\n"];
        yield 'self-closing block' => ['<!-- wp:separator /-->'];
        yield 'empty' => [''];
    }

    #[DataProvider('documentProvider')]
    public function testNoOpTraversalMatchesWordPressSerialization(string $document): void
    {
        $expected = \serialize_blocks(\parse_blocks($document));

        $this->assertSame($expected, (string) (new BlockTraverser())->traverse($document));
        $this->assertSame($expected, (string) (new BlockTraverser(new RecordingVisitor()))->traverse($document));
        $this->assertSame($expected, (string) BlockNode::createRoot($document));
    }

    #[DataProvider('documentProvider')]
    public function testToArrayMatchesParseBlocks(string $document): void
    {
        $this->assertSame(
            \parse_blocks($document),
            \array_map(static fn (BlockNode $block): array => $block->toArray(), BlockNode::createRoot($document)->getInnerBlocks()),
        );
    }

    /**
     * The fixtures are well-formed editor output. Generated documents add what they lack: deep
     * and uneven nesting, attributes of every shape, and broken delimiters. A failure names its
     * seed, which is all it takes to get the document back.
     *
     * A document without broken delimiters is also changed by a traversal: what comes out must
     * read back as the same document, which no comparison with WordPress checks.
     */
    public function testGeneratedDocumentsRoundTripLikeWordPress(): void
    {
        $wellFormed = 0;
        for ($seed = 1; $seed <= 300; $seed++) {
            $broken = false;
            $document = $this->generatedDocument($seed, $broken);
            $parsed = \parse_blocks($document);
            $expected = \serialize_blocks($parsed);
            $root = BlockNode::createRoot($document);

            $this->assertSame($expected, (string) $root, "seed {$seed}, as built");
            $this->assertSame(
                self::withReadableAttrs($parsed),
                \array_map(static fn (BlockNode $block): array => $block->toArray(), $root->getInnerBlocks()),
                "seed {$seed}, as arrays",
            );
            $this->assertSame($expected, (string) (new BlockTraverser(new RecordingVisitor()))->traverse($root), "seed {$seed}, after a traversal");
            $this->assertSame($expected, (string) \unserialize(\serialize($root)), "seed {$seed}, after serialize()");
            $this->assertSame($expected, (string) clone $root, "seed {$seed}, as a clone");

            if ($broken) {
                continue;
            }
            $wellFormed++;
            $changed = (string) (new BlockTraverser(new RecordingVisitor(null, $this->addClass(...))))->traverse($document);
            $this->assertNotSame($expected, $changed, "seed {$seed}, changed");
            $this->assertSame($changed, (string) BlockNode::createRoot($changed), "seed {$seed}, changed and parsed again");
        }

        // 82 of the 300 when this was written: enough for the check above to mean something.
        $this->assertGreaterThanOrEqual(80, $wellFormed);
    }

    /**
     * The second documented difference with WordPress. `1e999` decodes to `INF`, which JSON
     * cannot encode: `serialize_blocks()` writes the block without any of its attributes, the
     * node refuses to serialize rather than drop them. A change on either side shows here.
     */
    public function testAttributesJsonCannotEncodeAreDroppedByWordPressAndRefusedHere(): void
    {
        $document = '<!-- wp:paragraph {"x":1e999,"align":"center"} --><p>A</p><!-- /wp:paragraph -->';

        $this->assertSame('<!-- wp:paragraph  --><p>A</p><!-- /wp:paragraph -->', \serialize_blocks(\parse_blocks($document)));

        $root = BlockNode::createRoot($document);
        $this->assertSame(['x' => \INF, 'align' => 'center'], $root->getInnerBlocks()[0]->getAttributes());

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Cannot serialize the attributes of block "core/paragraph": they hold a value JSON cannot encode');

        $root->__toString();
    }

    public function testEveryNodeIsVisitedOnce(): void
    {
        $document = self::fixture('demo.html');
        $visitor = new RecordingVisitor();

        (new BlockTraverser($visitor))->traverse($document);

        $enters = \array_filter($visitor->log, static fn (string $entry): bool => \str_starts_with($entry, 'enter '));
        $leaves = \array_filter($visitor->log, static fn (string $entry): bool => \str_starts_with($entry, 'leave '));

        $this->assertCount(self::countBlocks(\parse_blocks($document)), $enters);
        $this->assertCount(\count($enters), $leaves);
    }

    /**
     * @param bool $broken Set to whether the document holds markup from `BROKEN`.
     */
    private function generatedDocument(int $seed, bool &$broken = false): string
    {
        $random = new Randomizer(new Mt19937($seed));
        $document = '';
        for ($blocks = $random->getInt(1, 5); $blocks > 0; $blocks--) {
            $document .= self::generatedBlock($random, 0, $broken) . self::pick($random, self::GAPS);
        }

        return $document;
    }

    private static function generatedBlock(Randomizer $random, int $depth, bool &$broken): string
    {
        $name = self::pick($random, self::NAMES);
        $attrs = self::pick($random, self::ATTRS);

        $kind = $random->getInt(0, 11);
        if ($kind === 0) {
            $broken = true;

            return self::pick($random, self::BROKEN);
        }
        if ($kind <= 2) {
            return "<!-- wp:{$name}{$attrs} /-->";
        }

        $inner = self::pick($random, self::CHUNKS);
        for ($children = $depth < 4 ? $random->getInt(0, 3) : 0; $children > 0; $children--) {
            $inner .= self::generatedBlock($random, $depth + 1, $broken) . self::pick($random, self::CHUNKS);
        }

        return "<!-- wp:{$name}{$attrs} -->{$inner}<!-- /wp:{$name} -->";
    }

    /**
     * The change made to a well-formed document: a class on every block.
     */
    private function addClass(BlockNode $block): null
    {
        if (!$block->isFreeform()) {
            $block->addClassName('is-changed');
        }

        return null;
    }

    /**
     * @param non-empty-list<string> $choices
     */
    private static function pick(Randomizer $random, array $choices): string
    {
        return $choices[$random->getInt(0, \count($choices) - 1)];
    }

    /**
     * The one documented difference with `parse_blocks()`: attributes it could not decode are
     * `null` there and an empty array in `toArray()`.
     *
     * @param array<array<string, mixed>> $blocks
     * @return array<array<string, mixed>>
     */
    private static function withReadableAttrs(array $blocks): array
    {
        return \array_map(static function (array $block): array {
            $block['attrs'] ??= [];
            $block['innerBlocks'] = self::withReadableAttrs($block['innerBlocks']);

            return $block;
        }, $blocks);
    }

    /**
     * @param list<array<string, mixed>> $blocks
     */
    private static function countBlocks(array $blocks): int
    {
        $count = 0;
        foreach ($blocks as $block) {
            $count += 1 + self::countBlocks($block['innerBlocks']);
        }

        return $count;
    }
}
