<?php

declare(strict_types=1);

namespace n5s\BlockVisitor\Tests\Unit;

use Closure;
use n5s\BlockVisitor\BlockNode;
use n5s\BlockVisitor\Exception\InvalidArgumentException;
use n5s\BlockVisitor\Exception\LogicException;
use n5s\BlockVisitor\Exception\OutOfRangeException;
use n5s\BlockVisitor\Exception\RuntimeException;
use n5s\BlockVisitor\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

final class BlockNodeTest extends TestCase
{
    public function testCanCreateABlockNode(): void
    {
        $node = BlockNode::create([
            'blockName' => 'core/paragraph',
            'innerContent' => ['<p>Hello Block!</p>'],
        ]);

        $this->assertSame('core/paragraph', $node->getBlockName());
        $this->assertSame([], $node->getAttributes());
        $this->assertSame([], $node->getInnerBlocks());
        $this->assertSame('<p>Hello Block!</p>', $node->getInnerHTML());
        $this->assertSame(0, $node->getDepth());
        $this->assertNull($node->getParent());
        $this->assertFalse($node->isRoot());
    }

    public function testCanCreateABlockNodeFromString(): void
    {
        $html = '<p>Hello Block!</p>';
        $node = BlockNode::createFromString('<!-- wp:paragraph -->' . $html . '<!-- /wp:paragraph -->');

        $this->assertSame('core/paragraph', $node->getBlockName());
        $this->assertSame([], $node->getAttributes());
        $this->assertSame([], $node->getInnerBlocks());
        $this->assertSame($html, $node->getInnerHTML());
        $this->assertSame(0, $node->getDepth());
        $this->assertNull($node->getParent());
        $this->assertFalse($node->isRoot());
    }

    public function testCanCreateARootNode(): void
    {
        $node = BlockNode::createRoot('');
        $this->assertTrue($node->isRoot());
    }

    public function testCanCreateANodeWithAttributes(): void
    {
        $node = new BlockNode('core/image', ['id' => 1, 'size' => 'large']);

        $this->assertSame(['id' => 1, 'size' => 'large'], $node->getAttributes());
        $this->assertSame(1, $node->getAttribute('id'));
        $this->assertSame('large', $node->getAttribute('size'));
        $this->assertNull($node->getAttribute('non-existent'));
    }

    public function testCanCreateANodeFromInnerHtmlAlone(): void
    {
        $node = BlockNode::create(['blockName' => 'core/paragraph', 'innerHTML' => '<p>Hello</p>']);

        $this->assertSame(['<p>Hello</p>'], $node->getInnerContent());
        $this->assertSame('<!-- wp:paragraph --><p>Hello</p><!-- /wp:paragraph -->', (string) $node);
    }

    public function testInnerHtmlFollowsTheContent(): void
    {
        $group = $this->group();

        $group->removeInnerBlockAt(0);
        $this->assertSame("\n<div class=\"wp-block-group\"></div>\n", $group->getInnerHTML());

        $group->setInnerContent(['<section>', null, '</section>']);
        $this->assertSame('<section></section>', $group->getInnerHTML());
        $this->assertSame('<section></section>', $group->toArray()['innerHTML']);
    }

    public function testInnerHtmlMatchesTheParserOnEveryBlockOfTheFixture(): void
    {
        $check = function (array $parsedBlock) use (&$check): void {
            $this->assertSame($parsedBlock['innerHTML'], BlockNode::create($parsedBlock)->getInnerHTML());
            \array_map($check, $parsedBlock['innerBlocks']);
        };

        \array_map($check, \parse_blocks(self::fixture('demo.html')));
    }

    public function testCanCreateANodeWithInnerBlocks(): void
    {
        $innerBlock = [
            'blockName' => 'core/heading',
            'attrs' => ['level' => 2],
            'innerBlocks' => [],
            'innerHTML' => 'Sub-heading',
            'innerContent' => [],
        ];
        $node = new BlockNode('core/columns', [], [$innerBlock]);

        $this->assertCount(1, $node->getInnerBlocks());
        $innerBlockNode = $node->getInnerBlocks()[0];
        $this->assertInstanceOf(BlockNode::class, $innerBlockNode);
        $this->assertSame('core/heading', $innerBlockNode->getBlockName());
        $this->assertSame(1, $innerBlockNode->getDepth());
        $this->assertSame($node, $innerBlockNode->getParent());
    }

    public function testSetInnerBlocks(): void
    {
        $node = new BlockNode('core/group');
        $child1 = new BlockNode('core/paragraph');
        $child2 = new BlockNode('core/image');

        $node->setInnerBlocks([$child1, $child2]);

        $this->assertCount(2, $node->getInnerBlocks());
        $this->assertSame($node, $child1->getParent());
        $this->assertSame($node, $child2->getParent());
        $this->assertSame(1, $child1->getDepth());
        $this->assertSame(1, $child2->getDepth());
    }

    public function testToArray(): void
    {
        $innerBlock = [
            'blockName' => 'core/heading',
            'attrs' => ['level' => 2],
            'innerBlocks' => [],
            'innerHTML' => 'Sub-heading',
            'innerContent' => ['<h2 class="wp-block-heading">Sub-heading</h2>', null],
        ];
        $node = new BlockNode(
            'core/columns',
            ['backgroundColor' => 'red'],
            [$innerBlock],
            ['<div class="wp-block-columns has-background" style="background-color:red">', null, '</div>']
        );

        $expected = [
            'blockName' => 'core/columns',
            'attrs' => ['backgroundColor' => 'red'],
            'innerBlocks' => [
                [
                    'blockName' => 'core/heading',
                    'attrs' => ['level' => 2],
                    'innerBlocks' => [],
                    'innerHTML' => '<h2 class="wp-block-heading">Sub-heading</h2>',
                    // The surplus placeholder of a childless block is dropped.
                    'innerContent' => ['<h2 class="wp-block-heading">Sub-heading</h2>'],
                ],
            ],
            'innerHTML' => '<div class="wp-block-columns has-background" style="background-color:red"></div>',
            'innerContent' => ['<div class="wp-block-columns has-background" style="background-color:red">', null, '</div>'],
        ];

        $this->assertSame($expected, $node->toArray());
    }

    public function testRenameBlock(): void
    {
        $node = (new BlockNode('core/paragraph'))->setBlockName('core/text');

        $this->assertSame('core/text', $node->getBlockName());
    }

    public function testAttributeManipulation(): void
    {
        $node = new BlockNode('core/image', ['id' => 5]);

        $this->assertTrue($node->hasAttribute('id'));
        $this->assertFalse($node->hasAttribute('url'));

        $node->renameAttribute('unknown', 'new-name');
        $this->assertFalse($node->hasAttribute('unknown'));

        $node->setAttribute('url', 'http://example.com/img.png');
        $this->assertTrue($node->hasAttribute('url'));
        $this->assertSame('http://example.com/img.png', $node->getAttribute('url'));

        $node->removeAttribute('id');
        $this->assertFalse($node->hasAttribute('id'));

        $node->setAttribute('data-id', 123)->renameAttribute('data-id', 'data-new-id');
        $this->assertFalse($node->hasAttribute('data-id'));
        $this->assertTrue($node->hasAttribute('data-new-id'));
        $this->assertSame(123, $node->getAttribute('data-new-id'));

        $node->removeAttributes(['url', 'data-new-id']);
        $this->assertFalse($node->hasAttribute('url'));
        $this->assertFalse($node->hasAttribute('data-new-id'));

        $node->setAttributes(['id' => 10, 'className' => 'test-class']);
        $this->assertTrue($node->hasAttribute('id'));
        $this->assertTrue($node->hasAttribute('className'));
        $this->assertSame(10, $node->getAttribute('id'));
        $this->assertSame('test-class', $node->getAttribute('className'));
    }

    public function testRenamingAnAttributeToItsOwnNameKeepsIt(): void
    {
        $node = new BlockNode('core/button', ['url' => 'https://example.com']);

        $node->renameAttribute('url', 'url');

        $this->assertSame(['url' => 'https://example.com'], $node->getAttributes());
    }

    public function testClassNameHelpersLeaveTheAttributeAloneWhenNothingChanges(): void
    {
        $node = new BlockNode('core/paragraph', ['className' => 'a  b']);

        $node->addClassName('a')->removeClassName('zzz');

        $this->assertSame('a  b', $node->getAttribute('className'));
    }

    #[DataProvider('invalidChunkProvider')]
    public function testAChunkThatIsNeitherAStringNorAPlaceholderIsRejected(Closure $attempt): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('innerContent');

        $attempt();
    }

    /**
     * @return \Iterator<string, array{Closure(): mixed}>
     */
    public static function invalidChunkProvider(): \Iterator
    {
        yield 'setInnerContent' => [static fn (): BlockNode => (new BlockNode('core/paragraph'))->setInnerContent(['<p>', 5])];
        yield 'constructor' => [static fn (): BlockNode => new BlockNode('core/paragraph', [], [], ['<p>', 5])];
        yield 'create' => [static fn (): BlockNode => BlockNode::create(['blockName' => 'core/paragraph', 'innerContent' => [false]])];
    }

    public function testClearInnerContent(): void
    {
        $node = new BlockNode('core/paragraph', [], [], ['<p>', 'Some content', '</p>']);
        $node->clearInnerContent();

        $this->assertSame('', $node->getInnerHTML());
    }

    public function testStaticCreate(): void
    {
        $blockData = [
            'blockName' => 'core/button',
            'attrs' => ['text' => 'Click me'],
            'innerBlocks' => [],
            'innerContent' => [],
        ];

        $node = BlockNode::create($blockData);

        $this->assertInstanceOf(BlockNode::class, $node);
        $this->assertSame('core/button', $node->getBlockName());
        $this->assertSame('Click me', $node->getAttribute('text'));
    }

    public function testStaticCreateHasNoParentUntilAttached(): void
    {
        $parent = new BlockNode('core/buttons');
        $node = BlockNode::create(['blockName' => 'core/button']);

        $this->assertNull($node->getParent());

        $parent->appendInnerBlock($node);

        $this->assertSame($parent, $node->getParent());
        $this->assertSame(1, $node->getDepth());
    }

    public function testToStringForSingleBlock(): void
    {
        if (!\function_exists('serialize_block')) {
            $this->markTestSkipped('serialize_block function is not available.');
        }

        $node = new BlockNode(blockName: 'core/paragraph', innerContent: ['Hello']);

        $this->assertStringContainsString('wp:paragraph', (string) $node);
        $this->assertStringContainsString('Hello', (string) $node);
    }

    public function testToStringForRootBlock(): void
    {
        if (!\function_exists('serialize_blocks')) {
            $this->markTestSkipped('serialize_blocks function is not available.');
        }

        $innerBlock = [
            'blockName' => 'core/paragraph',
            'attrs' => [],
            'innerBlocks' => [],
            'innerHTML' => '',
            'innerContent' => ['Hello'],
        ];
        $node = BlockNode::createRoot([$innerBlock]);

        $this->assertStringContainsString('wp:paragraph', (string) $node);
        $this->assertStringContainsString('Hello', (string) $node);
    }

    public function testAppendInnerBlockSingle(): void
    {
        $block = BlockNode::create([
            'blockName' => 'core/columns',
        ]);

        $block->appendInnerBlock(BlockNode::create([
            'blockName' => 'mind/column',
        ]));

        $this->assertSame([
            "blockName" => "core/columns",
            "attrs" => [],
            "innerBlocks" => [
                [
                    "blockName" => "mind/column",
                    "attrs" => [],
                    "innerBlocks" => [],
                    "innerHTML" => "",
                    "innerContent" => [],
                ],
            ],
            "innerHTML" => "",
            "innerContent" => [null],
        ], $block->toArray());
    }

    public function testAppendInnerBlock(): void
    {
        $columnsNode = $this->getNestedBlocks();

        $columnsNode->appendInnerBlock(BlockNode::createFromString('<!-- wp:column -->
<div class="wp-block-column"><!-- wp:paragraph -->
<p>Column 4</p>
<!-- /wp:paragraph --></div>
<!-- /wp:column -->'));

        $expected = '<!-- wp:columns -->
<div class="wp-block-columns"><!-- wp:column -->
<div class="wp-block-column"><!-- wp:paragraph -->
<p>Column 1</p>
<!-- /wp:paragraph --></div>
<!-- /wp:column -->

<!-- wp:column -->
<div class="wp-block-column"><!-- wp:paragraph -->
<p>Column 2</p>
<!-- /wp:paragraph --></div>
<!-- /wp:column -->

<!-- wp:column -->
<div class="wp-block-column"><!-- wp:paragraph -->
<p>Column 3</p>
<!-- /wp:paragraph --></div>
<!-- /wp:column -->

<!-- wp:column -->
<div class="wp-block-column"><!-- wp:paragraph -->
<p>Column 4</p>
<!-- /wp:paragraph --></div>
<!-- /wp:column --></div>
<!-- /wp:columns -->';

        $this->assertSame($expected, (string) $columnsNode);
    }

    public function testPrependInnerBlock(): void
    {
        $columnsNode = $this->getNestedBlocks();

        $columnsNode->prependInnerBlock(BlockNode::createFromString('<!-- wp:column -->
<div class="wp-block-column"><!-- wp:paragraph -->
<p>Column 0</p>
<!-- /wp:paragraph --></div>
<!-- /wp:column -->'));
        $columnsNode->prependInnerBlock(BlockNode::createFromString('<!-- wp:column -->
<div class="wp-block-column"><!-- wp:paragraph -->
<p>Column -1</p>
<!-- /wp:paragraph --></div>
<!-- /wp:column -->'));

        $expected = '<!-- wp:columns -->
<div class="wp-block-columns"><!-- wp:column -->
<div class="wp-block-column"><!-- wp:paragraph -->
<p>Column -1</p>
<!-- /wp:paragraph --></div>
<!-- /wp:column -->

<!-- wp:column -->
<div class="wp-block-column"><!-- wp:paragraph -->
<p>Column 0</p>
<!-- /wp:paragraph --></div>
<!-- /wp:column -->

<!-- wp:column -->
<div class="wp-block-column"><!-- wp:paragraph -->
<p>Column 1</p>
<!-- /wp:paragraph --></div>
<!-- /wp:column -->

<!-- wp:column -->
<div class="wp-block-column"><!-- wp:paragraph -->
<p>Column 2</p>
<!-- /wp:paragraph --></div>
<!-- /wp:column -->

<!-- wp:column -->
<div class="wp-block-column"><!-- wp:paragraph -->
<p>Column 3</p>
<!-- /wp:paragraph --></div>
<!-- /wp:column --></div>
<!-- /wp:columns -->';

        $this->assertSame($expected, (string) $columnsNode);
    }

    public function testPrependInnerBlockSingle(): void
    {
        $block = BlockNode::create([
            'blockName' => 'core/columns',
        ]);

        $block->prependInnerBlock(BlockNode::create([
            'blockName' => 'mind/column',
        ]));

        $this->assertSame([
            "blockName" => "core/columns",
            "attrs" => [],
            "innerBlocks" => [
                [
                    "blockName" => "mind/column",
                    "attrs" => [],
                    "innerBlocks" => [],
                    "innerHTML" => "",
                    "innerContent" => [],
                ],
            ],
            "innerHTML" => "",
            "innerContent" => [null],
        ], $block->toArray());
    }

    public function testWrapInnerBlocks(): void
    {
        $node = BlockNode::create([
            'blockName' => 'core/group',
        ]);
        $node->wrapInnerContent('<div class="wp-block-group">', '</div>');

        $this->assertStringContainsString('</div>', (string) $node);

        // Wrap nested
        $node = BlockNode::create([
            'blockName' => 'core/group',
        ]);
        $node->wrapInnerContent('<div class="wp-block-group"><h2>', '</h2></div>');

        $this->assertStringContainsString('</h2></div>', (string) $node);
    }

    private function getNestedBlocks(): BlockNode
    {
        $columns = [];
        for ($index = 1; $index <= 3; $index++) {
            $columns[] = BlockNode::create([
                'blockName' => 'core/column',
                'innerBlocks' => [
                    BlockNode::create([
                        'blockName' => 'core/paragraph',
                        'innerContent' => ["\n<p>Column {$index}</p>\n"],
                    ]),
                ],
                'innerContent' => ["\n<div class=\"wp-block-column\">", null, "</div>\n"],
            ]);
        }

        return BlockNode::create([
            'blockName' => 'core/columns',
            'innerContent' => ["\n<div class=\"wp-block-columns\">", null, "\n\n", null, "\n\n", null, "</div>\n"],
            'innerBlocks' => $columns,
        ]);
    }

    // ------------------------------------------------------------------
    //  Child primitives keep innerContent in sync
    // ------------------------------------------------------------------

    public function testIndexOfUsesIdentity(): void
    {
        $group = $this->group();
        [$a, $b] = $group->getInnerBlocks();

        $this->assertSame(0, $group->indexOf($a));
        $this->assertSame(1, $group->indexOf($b));
        $this->assertNull($group->indexOf(new BlockNode('core/paragraph')));
    }

    public function testReplaceInnerBlockAtWithOneNodeSwapsInPlace(): void
    {
        $group = $this->group();
        $old = $group->getInnerBlocks()[0];
        $new = BlockNode::createFromString("<!-- wp:heading -->\n<h2>H</h2>\n<!-- /wp:heading -->");

        $group->replaceInnerBlockAt(0, $new);

        $this->assertSame([$new, $group->getInnerBlocks()[1]], $group->getInnerBlocks());
        $this->assertSame(["\n<div class=\"wp-block-group\">", null, "\n\n", null, "</div>\n"], $group->getInnerContent());
        $this->assertSame($group, $new->getParent());
        $this->assertNull($old->getParent());
    }

    public function testReplaceInnerBlockAtWithItselfIsANoOp(): void
    {
        $group = $this->group();
        $before = $group->getInnerContent();
        $child = $group->getInnerBlocks()[0];

        $group->replaceInnerBlockAt(0, $child);

        $this->assertSame($before, $group->getInnerContent());
        $this->assertSame($group, $child->getParent());
    }

    public function testReplaceInnerBlockAtWithNothingRemovesTheChildAndItsSeparator(): void
    {
        $group = $this->group();
        $removed = $group->getInnerBlocks()[0];

        $group->replaceInnerBlockAt(0);

        $this->assertCount(1, $group->getInnerBlocks());
        $this->assertSame(["\n<div class=\"wp-block-group\">", null, "</div>\n"], $group->getInnerContent());
        $this->assertNull($removed->getParent());

        $group->removeInnerBlockAt(0);

        $this->assertSame([], $group->getInnerBlocks());
        $this->assertSame(["\n<div class=\"wp-block-group\">", "</div>\n"], $group->getInnerContent());
    }

    public function testReplaceInnerBlockAtWithSeveralNodesExpandsInPlace(): void
    {
        $group = $this->group();
        $x = new BlockNode('core/separator');
        $y = new BlockNode('core/spacer');

        $group->replaceInnerBlockAt(1, $x, $y);

        $this->assertSame(['core/paragraph', 'core/separator', 'core/spacer'], $this->names($group));
        $this->assertSame(["\n<div class=\"wp-block-group\">", null, "\n\n", null, "\n\n", null, "</div>\n"], $group->getInnerContent());
        $this->assertSame($group, $x->getParent());
        $this->assertSame($group, $y->getParent());
    }

    public function testReplaceInnerBlockAtRejectsUnknownIndex(): void
    {
        $this->expectException(OutOfRangeException::class);
        $this->expectExceptionMessage('No inner block at index 2');

        $this->group()->replaceInnerBlockAt(2, new BlockNode('core/paragraph'));
    }

    public function testInsertInnerBlockAtStartMiddleAndEnd(): void
    {
        $group = $this->group();

        $group->insertInnerBlockAt(0, new BlockNode('core/first'));
        $group->insertInnerBlockAt(2, new BlockNode('core/middle'));
        $group->insertInnerBlockAt(4, new BlockNode('core/last'));

        $this->assertSame(['core/first', 'core/paragraph', 'core/middle', 'core/paragraph', 'core/last'], $this->names($group));
        $this->assertSame(
            ["\n<div class=\"wp-block-group\">", null, "\n\n", null, "\n\n", null, "\n\n", null, "\n\n", null, "</div>\n"],
            $group->getInnerContent()
        );
    }

    public function testInsertIntoAnEmptiedContainerGoesBetweenTheWrapperChunks(): void
    {
        $group = $this->group()->setInnerBlocks([]);

        $group->appendInnerBlock(new BlockNode('core/paragraph'));

        $this->assertSame(["\n<div class=\"wp-block-group\">", null, "</div>\n"], $group->getInnerContent());
    }

    public function testInsertIntoAnEmptyNestedContainerLandsInTheInnerElement(): void
    {
        $node = BlockNode::createFromString(
            '<!-- wp:media-text --><div class="wp-block-media-text"><figure class="wp-block-media-text__media"></figure><div class="wp-block-media-text__content"></div></div><!-- /wp:media-text -->'
        );

        $node->appendInnerBlock(new BlockNode('core/paragraph', [], [], ['<p>x</p>']));

        $this->assertSame(
            ['<div class="wp-block-media-text"><figure class="wp-block-media-text__media"></figure><div class="wp-block-media-text__content">', null, '</div></div>'],
            $node->getInnerContent()
        );
    }

    public function testInsertThenRemoveRestoresTheOriginalContent(): void
    {
        $group = $this->group();
        $before = $group->getInnerContent();

        $group->insertInnerBlockAt(1, new BlockNode('core/spacer'));
        $group->removeInnerBlockAt(1);

        $this->assertSame($before, $group->getInnerContent());
    }

    public function testSetInnerBlocksKeepsTheWrapperOnGrowth(): void
    {
        $group = $this->group();
        $children = [...$group->getInnerBlocks(), new BlockNode('core/spacer')];

        $group->setInnerBlocks($children);

        $this->assertSame($children, $group->getInnerBlocks());
        $this->assertSame(["\n<div class=\"wp-block-group\">", null, "\n\n", null, "\n\n", null, "</div>\n"], $group->getInnerContent());
    }

    public function testSetInnerBlocksDetachesDroppedChildrenAndAdoptsNewOnes(): void
    {
        $group = $this->group();
        [$kept, $dropped] = $group->getInnerBlocks();
        $added = new BlockNode('core/spacer');

        $group->setInnerBlocks([$added, $kept]);

        $this->assertSame($group, $kept->getParent());
        $this->assertSame($group, $added->getParent());
        $this->assertNull($dropped->getParent());
    }

    public function testSetInnerBlocksAcceptsParsedArrays(): void
    {
        $group = $this->group();

        $group->setInnerBlocks([['blockName' => 'core/spacer']]);

        $this->assertSame(['core/spacer'], $this->names($group));
        $this->assertSame($group, $group->getInnerBlocks()[0]->getParent());
    }

    public function testEmptyingThenRestoringChildrenIsAnIdentity(): void
    {
        $group = $this->group();
        $before = $group->getInnerContent();
        $children = $group->getInnerBlocks();

        $group->setInnerBlocks([])->setInnerBlocks($children);

        $this->assertSame($before, $group->getInnerContent());
        $this->assertSame($children, $group->getInnerBlocks());
    }

    public function testClearInnerContentKeepsThePlaceholders(): void
    {
        $group = $this->group();

        $group->clearInnerContent();

        $this->assertSame([null, "\n\n", null], $group->getInnerContent());
        $this->assertSame("\n\n", $group->getInnerHTML(), 'only the separator is left');
    }

    public function testSetInnerContentWithAStringAppendsPlaceholders(): void
    {
        $group = $this->group();

        $group->setInnerContent('<div>');

        $this->assertSame(['<div>', null, "\n\n", null], $group->getInnerContent());
    }

    public function testSetInnerContentWithAListReconcilesPlaceholders(): void
    {
        $group = $this->group();

        $group->setInnerContent(['<ul>', null, '</ul>']);

        $this->assertSame(['<ul>', null, "\n\n", null, '</ul>'], $group->getInnerContent());

        $group->setInnerContent(['<ul>', null, null, null, '</ul>']);

        $this->assertSame(['<ul>', null, null, '</ul>'], $group->getInnerContent());
    }

    public function testConstructorAddsMissingPlaceholdersBetweenWrapperChunks(): void
    {
        $node = new BlockNode('core/group', [], [['blockName' => 'core/paragraph']], ['<div>', '</div>']);

        $this->assertSame(['<div>', null, '</div>'], $node->getInnerContent());
    }

    public function testWrapTakesTheChildsPlaceInItsParent(): void
    {
        $group = $this->group();
        $child = $group->getInnerBlocks()[0];

        $wrapper = BlockNode::wrap($child, 'core/cover', ['dimRatio' => 50], '<div class="cover">', '</div>');

        $this->assertSame('core/cover', $wrapper->getBlockName());
        $this->assertSame(['dimRatio' => 50], $wrapper->getAttributes());
        $this->assertSame(['<div class="cover">', null, '</div>'], $wrapper->getInnerContent());
        $this->assertSame([$child], $wrapper->getInnerBlocks());
        $this->assertSame($wrapper, $child->getParent());
        $this->assertSame($wrapper, $group->getInnerBlocks()[0]);
        $this->assertSame($group, $wrapper->getParent());
        $this->assertCount(2, $group->getInnerBlocks());
        $this->assertSame(2, $child->getDepth());
        $this->assertSame(1, \substr_count((string) $group, '<p>A</p>'));
    }

    public function testWrapLeavesTheChildListedWhileItsParentIsLocked(): void
    {
        $group = $this->group();
        $child = $group->getInnerBlocks()[0];
        $group->lockChildren();

        $wrapper = BlockNode::wrap($child, 'core/cover');

        $this->assertSame([$child], $wrapper->getInnerBlocks());
        $this->assertSame($group, $child->getParent(), 'the child keeps its parent until the traverser swaps the wrapper in');
        $this->assertSame(0, $group->indexOf($child), 'the child is still listed by its parent until the traverser swaps the wrapper in');

        $group->unlockChildren();
        $group->replaceInnerBlockAt(0, $wrapper);

        $this->assertSame($group, $wrapper->getParent());
        $this->assertSame($wrapper, $child->getParent(), 'replacing the child by its wrapper hands it over to the wrapper');
    }

    public function testAWrapperCanBeMovedToAnotherParentWithoutDuplicatingTheChild(): void
    {
        $group = $this->group();
        $child = $group->getInnerBlocks()[0];
        $other = new BlockNode('core/column', [], [], ['<div></div>']);

        $other->appendInnerBlock(BlockNode::wrap($child, 'core/cover'));

        $this->assertCount(1, $group->getInnerBlocks());
        $this->assertCount(1, $other->getInnerBlocks());
        $this->assertSame(0, \substr_count((string) $group, '<p>A</p>'));
        $this->assertSame(1, \substr_count((string) $other, '<p>A</p>'));
    }

    public function testWrapWithoutMarkupOnlyHoldsThePlaceholder(): void
    {
        $wrapper = BlockNode::wrap(new BlockNode('core/paragraph'), 'core/group');

        $this->assertSame([null], $wrapper->getInnerContent());
    }

    public function testDepthFollowsReparenting(): void
    {
        $root = BlockNode::createRoot('<!-- wp:group --><div><!-- wp:paragraph /--></div><!-- /wp:group -->');
        $group = $root->getInnerBlocks()[0];
        $paragraph = $group->getInnerBlocks()[0];

        $this->assertSame(0, $group->getDepth());
        $this->assertSame(1, $paragraph->getDepth());

        $root->replaceInnerBlockAt(0, $paragraph);

        $this->assertSame(0, $paragraph->getDepth());
        $this->assertNull($group->getParent());
    }

    public function testToArrayHasNoSideEffect(): void
    {
        $node = new BlockNode('core/paragraph', [], [], ['Hello']);

        $node->toArray();

        $this->assertSame(['Hello'], $node->getInnerContent());
    }

    public function testClassNamesAreDeduplicatedAndRemovedCleanly(): void
    {
        $node = new BlockNode('core/paragraph', ['className' => 'a  b']);

        $this->assertSame('a b c', $node->addClassName('c')->addClassName('a')->getAttribute('className'));
        $this->assertSame('b', $node->removeClassName('a')->removeClassName('c')->getAttribute('className'));
        $this->assertFalse($node->removeClassName('b')->hasAttribute('className'));
    }

    public function testInsertedNodesAreAdopted(): void
    {
        $group = $this->group();
        $first = new BlockNode('core/first');
        $last = new BlockNode('core/last');

        $group->insertInnerBlockAt(0, $first)->appendInnerBlock($last);

        $this->assertSame($group, $first->getParent());
        $this->assertSame($group, $last->getParent());
    }

    public function testInsertRejectsIndexesOutOfBounds(): void
    {
        $group = $this->group();

        try {
            $group->insertInnerBlockAt(-1, new BlockNode('core/spacer'));
            $this->fail('Negative index accepted');
        } catch (OutOfRangeException) {
        }

        $this->expectException(OutOfRangeException::class);
        $this->expectExceptionMessage('Cannot insert at index 3');
        $group->insertInnerBlockAt(3, new BlockNode('core/spacer'));
    }

    public function testAppendAfterChildrenSeparatedByMarkupKeepsThatMarkup(): void
    {
        $node = new BlockNode('core/group', [], [new BlockNode('core/a'), new BlockNode('core/b')], ['<div>', null, '<hr>', null, '</div>']);

        $node->appendInnerBlock(new BlockNode('core/c'));

        $this->assertSame(['<div>', null, '<hr>', null, "\n\n", null, '</div>'], $node->getInnerContent());
        $this->assertSame(['core/a', 'core/b', 'core/c'], $this->names($node));
    }

    public function testRemovingAChildKeepsNonWhitespaceMarkupAroundIt(): void
    {
        $node = new BlockNode('core/group', [], [new BlockNode('core/a'), new BlockNode('core/b')], ['<div>', null, '<hr>', null, '</div>']);

        $node->removeInnerBlockAt(0);

        $this->assertSame(['<div>', '<hr>', null, '</div>'], $node->getInnerContent());
    }

    public function testRemovingTheLastChildDropsTheSeparatorBeforeIt(): void
    {
        $node = new BlockNode('core/group', [], [new BlockNode('core/a'), new BlockNode('core/b')], ['<div>', null, "\n\n", null, '</div>']);

        $node->removeInnerBlockAt(1);

        $this->assertSame(['<div>', null, '</div>'], $node->getInnerContent());
    }

    public function testRemovingAChildWithoutWrapperMarkup(): void
    {
        $node = new BlockNode('core/group', [], [new BlockNode('core/a'), new BlockNode('core/b')]);

        $this->assertSame([null, "\n\n", null], $node->getInnerContent());

        $node->removeInnerBlockAt(1);

        $this->assertSame([null], $node->getInnerContent());

        $node->removeInnerBlockAt(0);

        $this->assertSame([], $node->getInnerContent());
    }

    public function testConstructorLeavesConsistentContentUntouched(): void
    {
        $node = new BlockNode('core/group', [], [new BlockNode('core/a')], ['<div>', null, '</div>']);

        $this->assertSame(['<div>', null, '</div>'], $node->getInnerContent());
    }

    public function testListsAreNormalizedFromKeyedArrays(): void
    {
        $a = new BlockNode('core/a');
        $b = new BlockNode('core/b');
        $node = new BlockNode('core/group', [], [3 => $a], [7 => '<div>', 9 => null, 11 => '</div>']);

        $this->assertSame([$a], $node->getInnerBlocks());
        $this->assertSame(['<div>', null, '</div>'], $node->getInnerContent());

        $node->setInnerBlocks([5 => $b, 2 => $a]);

        $this->assertSame([$b, $a], $node->getInnerBlocks());

        $node->setInnerContent([4 => '<section>', 8 => null, 9 => null, 10 => '</section>']);

        $this->assertSame(['<section>', null, null, '</section>'], $node->getInnerContent());
    }

    /**
     * Named arguments make every parameter name part of the API: a rename fails here first.
     */
    public function testEveryPublicParameterGoesByTheNameNamedArgumentsUse(): void
    {
        $a = BlockNode::create(parsedBlock: ['blockName' => 'core/a']);
        $b = BlockNode::createFromString(html: '<!-- wp:b /-->');
        $c = new BlockNode(blockName: 'core/c', attrs: ['id' => 'c'], innerBlocks: [], innerContent: []);
        $d = new BlockNode('core/d');
        $root = BlockNode::createRoot(blocks: [$a]);
        $group = BlockNode::wrap(child: $a, blockName: 'core/group', attrs: ['id' => 'g'], before: '<div>', after: '</div>');

        $group
            ->appendInnerBlock(block: $b)
            ->appendInnerBlocks(blocks: [$c])
            ->prependInnerBlock(block: $d)
            ->prependInnerBlocks(blocks: [['blockName' => 'core/e']])
            ->removeInnerBlock(child: $d)
            ->removeInnerBlockAt(index: 0)
            ->insertInnerBlockAt(index: 1)
            ->replaceInnerBlockAt(index: 0)
            ->setInnerBlocks(innerBlocks: [$b, $c])
            ->setInnerContent(innerContent: ['<div>', null, null, '</div>'])
            ->wrapInnerContent(before: '<section>', after: '</section>')
            ->setBlockName(blockName: 'core/column')
            ->setAttributes(attributes: ['id' => 'x', 'width' => '50%'])
            ->setAttribute(name: 'level', value: 2)
            ->renameAttribute(from: 'id', to: 'anchor')
            ->removeAttribute(name: 'level')
            ->removeAttributes(names: ['width'])
            ->addClassName(className: 'one two')
            ->removeClassName(className: 'two');

        $this->assertSame(0, $group->indexOf(child: $b));
        $this->assertTrue($group->hasAttribute(name: 'anchor'));
        $this->assertSame('x', $group->getAttribute(name: 'anchor'));
        $this->assertTrue($group->hasClassName(className: 'one'));
        $this->assertSame(
            '<!-- wp:column {"anchor":"x","className":"one"} --><section><div><!-- wp:b /--><!-- wp:c {"id":"c"} /--></div></section><!-- /wp:column -->',
            (string) $root,
        );
    }

    public function testVariadicNodesPassedWithStringKeysAreTakenInOrder(): void
    {
        $node = new BlockNode('core/group', [], [new BlockNode('core/a')], ['<div>', null, '</div>']);
        $b = new BlockNode('core/b');
        $c = new BlockNode('core/c');

        $node->replaceInnerBlockAt(0, ...['first' => $b]);
        $node->insertInnerBlockAt(0, ...['first' => $c]);

        $this->assertSame([$c, $b], $node->getInnerBlocks());
        $this->assertSame(['<div>', null, "\n\n", null, '</div>'], $node->getInnerContent());
    }

    public function testArraysBuiltAsChildrenGetTheContentTheConstructorWouldGiveThem(): void
    {
        $node = new BlockNode('core/columns', [], [
            ['blockName' => 'core/paragraph', 'innerHTML' => '<p>x</p>'],
            ['blockName' => 'core/paragraph', 'innerContent' => [3 => '<p>y</p>']],
            [
                'blockName' => 'core/group',
                'innerBlocks' => [['blockName' => 'core/a'], ['blockName' => 'core/b']],
                'innerContent' => ['<div>', '</div>'],
            ],
        ]);
        [$innerHtmlOnly, $keyed, $group] = $node->getInnerBlocks();

        $this->assertSame(['<p>x</p>'], $innerHtmlOnly->getInnerContent());
        $this->assertSame(['<p>y</p>'], $keyed->getInnerContent());
        $this->assertSame(['<div>', null, "\n\n", null, '</div>'], $group->getInnerContent());
        $this->assertSame(
            '<!-- wp:group --><div><!-- wp:a /-->' . "\n\n" . '<!-- wp:b /--></div><!-- /wp:group -->',
            (string) $group,
        );
    }

    public function testAnArrayBuiltAsAChildCannotHoldAChunkOfAnotherType(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('innerContent must hold HTML strings and null placeholders, found int at position 0');

        new BlockNode('core/group', [], [['blockName' => 'core/paragraph', 'innerContent' => [5]]]);
    }

    public function testWrapInnerContentWritesTheMarkupOnEachSide(): void
    {
        $node = new BlockNode('core/group', [], [new BlockNode('core/a')]);

        $node->wrapInnerContent('<div class="wp-block-group"><section>', '</section></div>');

        $this->assertSame(['<div class="wp-block-group"><section>', null, '</section></div>'], $node->getInnerContent());
    }

    public function testRenameAttributeIsFluentWhenTheAttributeIsMissing(): void
    {
        $node = new BlockNode('core/paragraph');

        $this->assertSame($node, $node->renameAttribute('missing', 'other'));
        $this->assertSame([], $node->getAttributes());
    }

    public function testInsertingNothingIsANoOp(): void
    {
        $group = $this->group();
        $before = $group->getInnerContent();

        $group->insertInnerBlockAt(1);

        $this->assertSame($before, $group->getInnerContent());
    }

    public function testAppendInnerBlocksAcceptsNodesAndParsedArrays(): void
    {
        $group = $this->group();
        $node = new BlockNode('core/spacer');

        $group->appendInnerBlocks([$node, ['blockName' => 'core/separator']]);

        $this->assertSame(['core/paragraph', 'core/paragraph', 'core/spacer', 'core/separator'], $this->names($group));
        $this->assertSame($group, $node->getParent());
        $this->assertSame($group, $group->getInnerBlocks()[3]->getParent());
    }

    public function testWrapInnerContentWritesWhatItIsGivenAsItIs(): void
    {
        $node = new BlockNode('core/paragraph', [], [], ['<p>Hi</p>']);

        // Nothing is read from the markup: text, an unclosed tag and a stray closer are all written.
        $node->wrapInnerContent('Intro: <div class="x', '</section>');

        $this->assertSame(['Intro: <div class="x<p>Hi</p></section>'], $node->getInnerContent());
    }

    public function testClearAttributes(): void
    {
        $node = new BlockNode('core/paragraph', ['id' => 1, 'className' => 'x']);

        $this->assertSame($node, $node->clearAttributes());
        $this->assertSame([], $node->getAttributes());
    }

    // ------------------------------------------------------------------
    //  Review fixes
    // ------------------------------------------------------------------

    public function testAddingANodeToItselfIsRejected(): void
    {
        $node = new BlockNode('core/group');

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('that would close a cycle');

        $node->setInnerBlocks([$node]);
    }

    public function testAddingAnAncestorAsChildIsRejected(): void
    {
        $root = BlockNode::createRoot('<!-- wp:outer --><div><!-- wp:mid --><div><!-- wp:inner /--></div><!-- /wp:mid --></div><!-- /wp:outer -->');
        $outer = $root->getInnerBlocks()[0];
        $inner = $outer->getInnerBlocks()[0]->getInnerBlocks()[0];

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Cannot add block "core/outer" to "core/inner": that would close a cycle');

        $inner->appendInnerBlock($outer);
    }

    public function testACycleThroughAnyChildOfTheAddedBlockIsRejected(): void
    {
        $receiver = new BlockNode('core/r');
        $added = new BlockNode('core/x', [], [new BlockNode('core/a'), new BlockNode('core/b', [], [$receiver])]);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Cannot add block "core/x" to "core/r": that would close a cycle');

        $receiver->appendInnerBlock($added);
    }

    public function testTheSameChildCannotBeListedTwice(): void
    {
        $twice = new BlockNode('core/paragraph');

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('twice');

        new BlockNode('core/group', [], [$twice, $twice], ['<div>', null, null, '</div>']);
    }

    public function testSetInnerBlocksWithTheSameCountKeepsTheContentBetweenChildren(): void
    {
        $a = new BlockNode('core/a');
        $b = new BlockNode('core/b');
        $c = new BlockNode('core/c');
        $node = new BlockNode('core/group', [], [$a, $b], ['<div>', null, '<hr>', null, '</div>']);

        $node->setInnerBlocks([$a, $b]);
        $this->assertSame(['<div>', null, '<hr>', null, '</div>'], $node->getInnerContent());

        $node->setInnerBlocks([$c, $a]);
        $this->assertSame(['<div>', null, '<hr>', null, '</div>'], $node->getInnerContent());
        $this->assertSame([$c, $a], $node->getInnerBlocks());
        $this->assertSame($node, $c->getParent());
        $this->assertNull($b->getParent());

        $node->setInnerBlocks([$a]);
        $this->assertSame(['<div>', null, '</div>'], $node->getInnerContent());
    }

    public function testCreateFromStringIgnoresTheWhitespaceAroundTheBlock(): void
    {
        $node = BlockNode::createFromString("\n\n<!-- wp:paragraph -->\n<p>x</p>\n<!-- /wp:paragraph -->\n");

        $this->assertSame('core/paragraph', $node->getBlockName());
        $this->assertSame("<!-- wp:paragraph -->\n<p>x</p>\n<!-- /wp:paragraph -->", (string) $node);
    }

    #[DataProvider('severalBlocksProvider')]
    public function testCreateFromStringRejectsMarkupHoldingMoreThanOneBlock(string $markup, int $count): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(\sprintf('Expected one block in the given markup, found %d. Use BlockNode::createRoot() for a document.', $count));

        BlockNode::createFromString($markup);
    }

    /**
     * @return \Iterator<string, array{string, int}>
     */
    public static function severalBlocksProvider(): \Iterator
    {
        yield 'two blocks' => ['<!-- wp:a /--><!-- wp:b /-->', 2];
        yield 'two blocks apart' => ["<!-- wp:a /-->\n\n<!-- wp:b /-->", 2];
        yield 'text before the block' => ["Intro text\n<!-- wp:paragraph -->\n<p>x</p>\n<!-- /wp:paragraph -->", 2];
        yield 'text after the block' => ['<!-- wp:a /--> and more', 2];
        yield 'three blocks' => ['<!-- wp:a /--><p>text</p><!-- wp:b /-->', 3];
    }

    public function testCreateFromStringWithoutBlockCommentYieldsAFreeformNode(): void
    {
        $node = BlockNode::createFromString('<p>plain</p>');

        $this->assertNull($node->getBlockName());
        $this->assertSame('<p>plain</p>', $node->getInnerHTML());
    }

    public function testCreateFromStringRejectsEmptyMarkup(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('No block found in the given markup.');

        BlockNode::createFromString('');
    }

    public function testPrependInnerBlocksAcceptsNodesAndParsedArrays(): void
    {
        $group = $this->group();
        $node = new BlockNode('core/spacer');

        $group->prependInnerBlocks([$node, ['blockName' => 'core/separator']]);

        $this->assertSame(['core/spacer', 'core/separator', 'core/paragraph', 'core/paragraph'], $this->names($group));
        $this->assertSame($group, $node->getParent());
        $this->assertSame($group, $group->getInnerBlocks()[1]->getParent());
        $this->assertSame(["\n<div class=\"wp-block-group\">", null, "\n\n", null, "\n\n", null, "\n\n", null, "</div>\n"], $group->getInnerContent());
    }

    public function testAnEmptyClassNameAddsNothing(): void
    {
        $bare = new BlockNode('core/group');
        $bare->addClassName('')->addClassName("  \t");

        $this->assertFalse($bare->hasAttribute('className'));

        $node = new BlockNode('core/group', ['className' => 'a']);
        $node->addClassName('')->removeClassName('');

        $this->assertSame('a', $node->getAttribute('className'));
        $this->assertFalse($node->hasClassName(''));
        $this->assertFalse($node->hasClassName(' '));
    }

    public function testClassNamesAreSplitOnAnyHtmlWhitespace(): void
    {
        $node = new BlockNode('core/group', ['className' => "a\tb\nc  d\r\ne\ff"]);

        $this->assertSame(['a', 'b', 'c', 'd', 'e', 'f'], $node->getClassNames());
        $this->assertTrue($node->hasClassName('b'));

        $node->removeClassName('c');

        $this->assertSame('a b d e f', $node->getAttribute('className'));
    }

    public function testAClassNameHoldingWhitespaceIsThatManyClasses(): void
    {
        $node = new BlockNode('core/group', ['className' => 'a']);

        $node->addClassName('x y  a x');

        $this->assertSame(['a', 'x', 'y'], $node->getClassNames());
        $this->assertTrue($node->hasClassName('x'));
        $this->assertTrue($node->hasClassName('y a'));
        $this->assertFalse($node->hasClassName('y z'));

        $node->removeClassName("x\ty");

        $this->assertSame('a', $node->getAttribute('className'));

        $node->removeClassName('z a');

        $this->assertFalse($node->hasAttribute('className'));
    }

    public function testClassNamesCanBeQueried(): void
    {
        $node = new BlockNode('core/paragraph', ['className' => 'a  b']);

        $this->assertSame(['a', 'b'], $node->getClassNames());
        $this->assertTrue($node->hasClassName('a'));
        $this->assertFalse($node->hasClassName('c'));
        $this->assertSame([], (new BlockNode('core/paragraph'))->getClassNames());
        $this->assertFalse((new BlockNode('core/paragraph'))->hasClassName('a'));
    }

    public function testOutOfRangeMessagesGiveTheValidRange(): void
    {
        $group = $this->group();

        try {
            $group->replaceInnerBlockAt(5, new BlockNode('core/spacer'));
            $this->fail('Expected OutOfRangeException');
        } catch (OutOfRangeException $exception) {
            $this->assertSame('No inner block at index 5, valid indexes are 0 to 1.', $exception->getMessage());
        }

        try {
            $group->insertInnerBlockAt(5, new BlockNode('core/spacer'));
            $this->fail('Expected OutOfRangeException');
        } catch (OutOfRangeException $exception) {
            $this->assertSame('Cannot insert at index 5, valid indexes are 0 to 2.', $exception->getMessage());
        }
    }

    public function testOutOfRangeMessagesSayWhenThereAreNoInnerBlocks(): void
    {
        $group = new BlockNode('core/group');

        try {
            $group->removeInnerBlockAt(0);
            $this->fail('Expected OutOfRangeException');
        } catch (OutOfRangeException $exception) {
            $this->assertSame('No inner block at index 0: "core/group" has no inner blocks.', $exception->getMessage());
        }

        $this->expectException(OutOfRangeException::class);
        $this->expectExceptionMessage('No inner block at index 0: "core/group" has no inner blocks.');

        $group->applyReplacements([0 => []]);
    }

    // ------------------------------------------------------------------
    //  Guards against content corruption
    // ------------------------------------------------------------------

    public function testWrapInnerContentAddsNoChunkForAnEmptySide(): void
    {
        $node = new BlockNode('core/separator', [], [], ['<p>x</p>']);

        $node->wrapInnerContent('', '');
        $this->assertSame(['<p>x</p>'], $node->getInnerContent());

        $node->wrapInnerContent('<br>', '');
        $this->assertSame(['<br><p>x</p>'], $node->getInnerContent());

        $node = new BlockNode('core/group', [], [new BlockNode('core/a')]);
        $node->wrapInnerContent('', '<hr>');
        $this->assertSame([null, '<hr>'], $node->getInnerContent());

        $node = new BlockNode('core/group');
        $node->wrapInnerContent('<div>', '');
        $this->assertSame(['<div>'], $node->getInnerContent());
    }

    #[DataProvider('wrappedChildlessNodeProvider')]
    public function testWrappingTheContentOfANodeWithoutChildrenKeepsWhereItsFirstOnesGo(string $markup, string $before, string $after, string $expected, bool $asIfAppendedFirst): void
    {
        $paragraph = static fn (): BlockNode => new BlockNode('core/paragraph', [], [], ['<p>x</p>']);

        $node = BlockNode::createFromString($markup);
        $node->wrapInnerContent($before, $after);
        $node->appendInnerBlock($paragraph());

        $this->assertSame($expected, (string) $node);

        $appendedFirst = BlockNode::createFromString($markup);
        $appendedFirst->appendInnerBlock($paragraph());
        $appendedFirst->wrapInnerContent($before, $after);

        $this->assertSame($asIfAppendedFirst, (string) $appendedFirst === $expected);
    }

    /**
     * @return \Iterator<string, array{string, string, string, string, bool}>
     */
    public static function wrappedChildlessNodeProvider(): \Iterator
    {
        $p = '<!-- wp:paragraph --><p>x</p><!-- /wp:paragraph -->';

        yield 'empty group' => [
            '<!-- wp:group --><div class="wp-block-group"></div><!-- /wp:group -->',
            '<section>',
            '</section>',
            '<!-- wp:group --><section><div class="wp-block-group">' . $p . '</div></section><!-- /wp:group -->',
            true,
        ];
        yield 'list item, markup before only' => [
            '<!-- wp:list-item --><li>Item</li><!-- /wp:list-item -->',
            '<!--note-->',
            '',
            '<!-- wp:list-item --><!--note--><li>Item' . $p . '</li><!-- /wp:list-item -->',
            true,
        ];
        // The rules read the element holding text as a container, but the new markup still wraps it.
        yield 'text' => [
            '<!-- wp:group --><p>Intro</p><!-- /wp:group -->',
            '<div>',
            '</div>',
            '<!-- wp:group --><div><p>Intro</p>' . $p . '</div><!-- /wp:group -->',
            false,
        ];
        yield 'empty cover' => [
            '<!-- wp:cover --><div class="wp-block-cover"><div class="wp-block-cover__inner-container"></div></div><!-- /wp:cover -->',
            '<section>',
            '</section>',
            '<!-- wp:cover --><section><div class="wp-block-cover"><div class="wp-block-cover__inner-container">' . $p . '</div></div></section><!-- /wp:cover -->',
            true,
        ];
    }

    #[DataProvider('rootAsChildProvider')]
    public function testARootCannotBecomeAChild(Closure $attempt): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('use its inner blocks instead');

        $attempt(BlockNode::createRoot('<!-- wp:paragraph /-->'));
    }

    /**
     * @return \Iterator<string, array{Closure(BlockNode): mixed}>
     */
    public static function rootAsChildProvider(): \Iterator
    {
        yield 'append' => [static fn (BlockNode $root): BlockNode => (new BlockNode('core/group'))->appendInnerBlock($root)];
        yield 'constructor' => [static fn (BlockNode $root): BlockNode => new BlockNode('core/group', [], [$root])];
        yield 'wrap' => [static fn (BlockNode $root): BlockNode => BlockNode::wrap($root, 'core/group')];
    }

    public function testAChildCanBeRemovedByIdentity(): void
    {
        $group = BlockNode::createFromString('<!-- wp:group --><div><!-- wp:paragraph --><p>a</p><!-- /wp:paragraph -->' . "\n\n" . '<!-- wp:paragraph --><p>b</p><!-- /wp:paragraph --></div><!-- /wp:group -->');
        [$a, $b] = $group->getInnerBlocks();

        $this->assertSame($group, $group->removeInnerBlock($a));

        $this->assertSame([$b], $group->getInnerBlocks());
        $this->assertNull($a->getParent());
        $this->assertSame(['<div>', null, '</div>'], $group->getInnerContent());
    }

    public function testRemovingANodeThatIsNotAChildIsRefused(): void
    {
        $group = BlockNode::createFromString('<!-- wp:group --><div><!-- wp:columns --><!-- wp:column /--><!-- /wp:columns --></div><!-- /wp:group -->');
        $grandchild = $group->getInnerBlocks()[0]->getInnerBlocks()[0];

        try {
            $group->removeInnerBlock($grandchild);
            $this->fail('A grandchild was removed.');
        } catch (InvalidArgumentException $exception) {
            $this->assertSame('Cannot remove block "core/column" from "core/group": it is not one of its inner blocks.', $exception->getMessage());
        }

        $this->assertCount(1, $group->getInnerBlocks());
        $this->assertSame($group->getInnerBlocks()[0], $grandchild->getParent());
    }

    public function testAFreeformNodeIsOneWithoutAName(): void
    {
        $root = BlockNode::createRoot("<!-- wp:paragraph /-->\n\n<!-- wp:paragraph /-->");

        $this->assertSame([false, true, false], \array_map(static fn (BlockNode $block): bool => $block->isFreeform(), $root->getInnerBlocks()));
        $this->assertFalse($root->isFreeform());
        $this->assertTrue((new BlockNode())->isFreeform());
        $this->assertFalse((new BlockNode())->setBlockName('paragraph')->isFreeform());
    }

    public function testARootCannotBeRenamed(): void
    {
        $root = BlockNode::createRoot('<!-- wp:paragraph /-->');

        try {
            $root->setBlockName('core/group');
            $this->fail('The root was renamed.');
        } catch (LogicException $exception) {
            $this->assertStringContainsString('Cannot rename a document root', $exception->getMessage());
        }

        $this->assertTrue($root->isRoot());
        $this->assertSame('<!-- wp:paragraph /-->', (string) $root);
    }

    /**
     * @param Closure(): mixed $attempt
     */
    #[DataProvider('rootNameProvider')]
    public function testTheRootNameIsNotABlockName(Closure $attempt): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('"@root" is not a block name');

        $attempt();
    }

    /**
     * @return \Iterator<string, array{Closure(): mixed}>
     */
    public static function rootNameProvider(): \Iterator
    {
        yield 'constructor' => [static fn (): BlockNode => new BlockNode('@root')];
        yield 'constructor with children' => [static fn (): BlockNode => new BlockNode(BlockNode::ROOT_BLOCK_NAME, [], [new BlockNode('core/a')])];
        yield 'parsed array' => [static fn (): BlockNode => BlockNode::create(['blockName' => '@root'])];
        yield 'nested parsed array' => [static fn (): BlockNode => BlockNode::create(['blockName' => 'core/group', 'innerBlocks' => [['blockName' => '@root']]])];
        yield 'wrap' => [static fn (): BlockNode => BlockNode::wrap(new BlockNode('core/a'), '@root')];
        yield 'rename' => [static fn (): BlockNode => (new BlockNode('core/a'))->setBlockName('@root')];
        yield 'appended array' => [static fn (): BlockNode => (new BlockNode('core/group'))->appendInnerBlocks([['blockName' => '@root']])];
    }

    public function testARootIsNotABlockAndHasNoArray(): void
    {
        $root = BlockNode::createRoot('<!-- wp:paragraph /-->');

        $this->assertSame([\parse_blocks('<!-- wp:paragraph /-->')[0]], \array_map(static fn (BlockNode $block): array => $block->toArray(), $root->getInnerBlocks()));

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('A document root is not a block');

        $root->toArray();
    }

    public function testARootCanBeMadeOfNodesAndParsedArrays(): void
    {
        $paragraph = new BlockNode('core/paragraph', [], [], ['<p>a</p>']);
        $home = new BlockNode('core/group', [], [$paragraph]);

        $root = BlockNode::createRoot([$paragraph, ['blockName' => 'core/separator', 'innerContent' => ['<hr/>']]]);

        $this->assertTrue($root->isRoot());
        $this->assertSame($root, $paragraph->getParent());
        $this->assertSame([], $home->getInnerBlocks());
        $this->assertSame([null, null], $root->getInnerContent());
        $this->assertSame('<!-- wp:paragraph --><p>a</p><!-- /wp:paragraph --><!-- wp:separator --><hr/><!-- /wp:separator -->', (string) $root);
        $this->assertSame((string) $root, (string) BlockNode::createRoot((string) $root));
    }

    public function testARootMadeOfNothingIsEmpty(): void
    {
        $this->assertSame('', (string) BlockNode::createRoot([]));
        $this->assertSame([], BlockNode::createRoot('')->getInnerBlocks());
    }

    public function testARootRefusesAnotherRootAmongItsBlocks(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Cannot add a root node to "@root"');

        BlockNode::createRoot([BlockNode::createRoot('<!-- wp:paragraph /-->')]);
    }

    #[DataProvider('blankMarkupProvider')]
    public function testCreateFromStringRejectsBlankMarkup(string $markup): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('No block found in the given markup.');

        BlockNode::createFromString($markup);
    }

    /**
     * @return \Iterator<int<0, max>, array{string}>
     */
    public static function blankMarkupProvider(): \Iterator
    {
        yield [''];
        yield ['   '];
        yield ["\n\n"];
        yield ["\t"];
    }

    public function testListShapedAttributesSerializeAsAJsonObject(): void
    {
        $node = new BlockNode('core/paragraph', ['a', 'b']);

        $this->assertSame('<!-- wp:paragraph {"0":"a","1":"b"} /-->', (string) $node);
        $this->assertSame(['a', 'b'], \parse_blocks((string) $node)[0]['attrs']);
    }

    public function testRemovingAnAttributeThatLeavesOnlyNumericKeysStillRoundTrips(): void
    {
        $node = BlockNode::createFromString('<!-- wp:paragraph {"0":"a","b":1} /-->');

        $node->removeAttribute('b');

        $this->assertSame('<!-- wp:paragraph {"0":"a"} /-->', (string) $node);
    }

    public function testADocumentWithNumericAttributeKeysIsAccepted(): void
    {
        $root = BlockNode::createRoot('<!-- wp:paragraph {"0":"a"} /-->');

        $this->assertSame([0 => 'a'], $root->getInnerBlocks()[0]->getAttributes());
    }

    public function testNumericAttributeNamesAreTakenAsTheIntegerKeysTheyAre(): void
    {
        $node = BlockNode::createFromString('<!-- wp:paragraph {"0":"a","1":"b"} /-->');

        foreach ($node->getAttributes() as $name => $value) {
            $node->setAttribute($name, \strtoupper((string) $value));
        }
        $this->assertSame([0 => 'A', 1 => 'B'], $node->getAttributes());

        $this->assertTrue($node->hasAttribute(1));
        $this->assertSame('B', $node->getAttribute(1));
        $node->renameAttribute(1, 2);
        $this->assertSame([0 => 'A', 2 => 'B'], $node->getAttributes());
        $node->renameAttribute(2, 'b');
        $this->assertSame([0 => 'A', 'b' => 'B'], $node->getAttributes());

        $node->removeAttributes(\array_keys($node->getAttributes()));
        $this->assertSame([], $node->getAttributes());
        $this->assertSame('<!-- wp:paragraph /-->', (string) $node);
    }

    public function testRenamingAnAttributeToTheSameNumericNameKeepsIt(): void
    {
        $node = new BlockNode('core/paragraph', ['a', 'b']);

        // 0 and '0' are one key for PHP: a rename to the same name, not a removal.
        $node->renameAttribute(0, '0')->renameAttribute('1', 1);

        $this->assertSame(['a', 'b'], $node->getAttributes());
    }

    public function testAttributesStayAMapWhenAnotherKeyIsPresent(): void
    {
        $node = new BlockNode('core/paragraph', ['className' => 'x']);

        $node->setAttribute('0', 'a');

        $this->assertSame(['className' => 'x', 0 => 'a'], $node->getAttributes());
        $this->assertSame('<!-- wp:paragraph {"className":"x","0":"a"} /-->', (string) $node);
    }

    #[DataProvider('invalidBlockNameProvider')]
    public function testABlockNameThatWouldBreakTheDelimiterIsRejected(string $blockName, string $message): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($message);

        (new BlockNode('core/paragraph'))->setBlockName($blockName);
    }

    /**
     * @return \Iterator<int<0, max>, array{string, string}>
     */
    public static function invalidBlockNameProvider(): \Iterator
    {
        yield ['paragraph --><script>alert(1)</script><!-- wp:x', 'Invalid block name'];
        yield ['core/Paragraph', 'Invalid block name'];
        yield ['core paragraph', 'Invalid block name'];
        yield ['<script>', 'Invalid block name'];
        yield ['', 'Invalid block name'];
        yield ['core/paragraph/extra', 'Invalid block name'];
        yield ["core/paragraph\n", 'Invalid block name'];
        yield ['@root', '"@root" is not a block name'];
    }

    public function testARefusedBlockNameIsQuotedShortAndPrintable(): void
    {
        $blockName = \str_repeat("a\r\n\e", 50000);

        try {
            (new BlockNode('core/paragraph'))->setBlockName($blockName);
            $this->fail('The block name was accepted.');
        } catch (InvalidArgumentException $exception) {
            $message = $exception->getMessage();
        }

        $this->assertLessThan(300, \strlen($message));
        $this->assertMatchesRegularExpression('/^[\x20-\x7E]+$/', $message);
        $this->assertStringContainsString('Invalid block name "a\r\n\033a\r\n\033', $message);
        $this->assertStringContainsString('"... (200000 bytes)', $message);

        $this->expectExceptionMessage('Invalid block name "caf\303\251\\\\\"": expected');

        (new BlockNode('core/paragraph'))->setBlockName('café\\"');
    }

    public function testARefusedBlockNameIsQuotedUpToSixtyFourBytes(): void
    {
        try {
            new BlockNode(\str_repeat('A', 64));
            $this->fail('The block name was accepted.');
        } catch (InvalidArgumentException $exception) {
            $this->assertStringStartsWith('Invalid block name "' . \str_repeat('A', 64) . '": expected', $exception->getMessage());
        }

        $this->expectExceptionMessage('Invalid block name "' . \str_repeat('A', 64) . '"... (65 bytes): expected');

        new BlockNode(\str_repeat('A', 65));
    }

    #[DataProvider('validBlockNameProvider')]
    public function testOrdinaryBlockNamesAreAccepted(string $blockName, string $stored): void
    {
        $this->assertSame($stored, (new BlockNode('core/paragraph'))->setBlockName($blockName)->getBlockName());
        $this->assertSame($stored, (new BlockNode($blockName))->getBlockName());
        $this->assertSame($stored, BlockNode::create(['blockName' => $blockName])->getBlockName());
    }

    /**
     * @return \Iterator<int<0, max>, array{string, string}>
     */
    public static function validBlockNameProvider(): \Iterator
    {
        yield ['paragraph', 'core/paragraph'];
        yield ['core/paragraph', 'core/paragraph'];
        yield ['vendor/my-block', 'vendor/my-block'];
        yield ['para--graph', 'core/para--graph'];
        yield ['a/b', 'a/b'];
        yield ['my_plugin/my_block', 'my_plugin/my_block'];
    }

    public function testANameWithoutNamespaceIsStoredAsAReparseReadsIt(): void
    {
        $node = new BlockNode('paragraph', [], [], ['<p>x</p>']);

        $reparsed = BlockNode::createFromString((string) $node);

        $this->assertSame('<!-- wp:paragraph --><p>x</p><!-- /wp:paragraph -->', (string) $node);
        $this->assertSame($reparsed->getBlockName(), $node->getBlockName());
    }

    public function testAFreeformNodeKeepsItsNullName(): void
    {
        $this->assertNull((new BlockNode())->getBlockName());
        $this->assertTrue(BlockNode::createRoot('')->isRoot());
    }

    public function testAttributesThatCannotBeEncodedAreReportedInsteadOfDropped(): void
    {
        $node = new BlockNode('core/paragraph', ['className' => 'keep-me'], [], ['<p>hi</p>']);
        $node->setAttribute('bad', \INF);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('JSON cannot encode');

        $node->__toString();
    }

    public function testAttributesThatEncodeToSomethingOtherThanAJsonObjectAreReported(): void
    {
        // WordPress encodes invalid UTF-8 again after dropping it, so the name "\xFF0" becomes
        // "0", and the attributes a list.
        $node = new BlockNode('core/group', ["\xFF0" => 'x'], [], ['<div></div>']);
        $substitute = \ini_get('mbstring.substitute_character');
        \ini_set('mbstring.substitute_character', 'none'); // phpcs:ignore WordPress.PHP.IniSet.Risky -- The only way to this refusal, restored below.

        try {
            $node->__toString();
            $this->fail('The attributes were written into the delimiter.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('Cannot serialize the attributes of block "core/group"', $exception->getMessage());
        } finally {
            \ini_set('mbstring.substitute_character', (string) $substitute); // phpcs:ignore WordPress.PHP.IniSet.Risky
        }
    }

    // ------------------------------------------------------------------
    //  One parent per block, no cycles
    // ------------------------------------------------------------------

    public function testAttachingABlockTakesItAwayFromItsFormerParent(): void
    {
        $a = BlockNode::createFromString('<!-- wp:group --><div><!-- wp:paragraph /--></div><!-- /wp:group -->');
        $b = BlockNode::createFromString('<!-- wp:columns --><div></div><!-- /wp:columns -->');
        $moved = $a->getInnerBlocks()[0];

        $b->appendInnerBlock($moved);

        $this->assertNull($a->indexOf($moved), 'the former parent must not keep listing it');
        $this->assertSame([], $a->getInnerBlocks());
        $this->assertSame($b, $moved->getParent());
        $this->assertSame([$moved], $b->getInnerBlocks());
    }

    public function testABlockCannotBeAddedUnderOneOfItsOwnDescendants(): void
    {
        $outer = BlockNode::createFromString('<!-- wp:outer --><div><!-- wp:mid --><div><!-- wp:inner /--></div><!-- /wp:mid --></div><!-- /wp:outer -->');
        $inner = $outer->getInnerBlocks()[0]->getInnerBlocks()[0];

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('that would close a cycle');

        $inner->appendInnerBlock($outer);
    }

    public function testARefusedChildLeavesTheTreeUntouched(): void
    {
        $outer = BlockNode::createFromString('<!-- wp:outer --><div><!-- wp:inner /--></div><!-- /wp:outer -->');
        $inner = $outer->getInnerBlocks()[0];
        $content = $inner->getInnerContent();

        try {
            $inner->appendInnerBlock($outer);
            $this->fail('Expected a LogicException');
        } catch (LogicException) {
        }

        $this->assertSame([], $inner->getInnerBlocks());
        $this->assertSame($content, $inner->getInnerContent());
        $this->assertSame([$inner], $outer->getInnerBlocks());
    }

    /**
     * The refused block comes second, after one the receiver accepts: a mutator that moved the
     * blocks as it checked them would have taken the first one from its parent by then.
     *
     * @param Closure(BlockNode, BlockNode, BlockNode): BlockNode $attempt Given the receiver, a block it accepts and one it refuses.
     */
    #[DataProvider('refusedSecondBlockProvider')]
    public function testARefusedMutationLeavesTheReceiverAndTheDonorAsTheyWere(Closure $attempt): void
    {
        $donor = BlockNode::createFromString('<!-- wp:group --><div><!-- wp:paragraph --><p>a</p><!-- /wp:paragraph --><!-- wp:paragraph --><p>b</p><!-- /wp:paragraph --></div><!-- /wp:group -->');
        $top = BlockNode::createFromString('<!-- wp:columns --><div><!-- wp:column --><div><!-- wp:heading --><h2>x</h2><!-- /wp:heading --><!-- wp:quote --><blockquote>q</blockquote><!-- /wp:quote --></div><!-- /wp:column --></div><!-- /wp:columns -->');
        $receiver = $top->getInnerBlocks()[0];
        $accepted = $donor->getInnerBlocks()[0];
        $donorMarkup = (string) $donor;
        $topMarkup = (string) $top;
        $donorChildren = $donor->getInnerBlocks();
        $receiverChildren = $receiver->getInnerBlocks();
        $receiverContent = $receiver->getInnerContent();

        try {
            // The top block holds the receiver: taking it in would close a cycle.
            $attempt($receiver, $accepted, $top);
            $this->fail('An ancestor of the receiver should be refused');
        } catch (LogicException $exception) {
            $this->assertStringContainsString('that would close a cycle', $exception->getMessage());
        }

        $this->assertSame($donorChildren, $donor->getInnerBlocks());
        $this->assertSame($donor, $accepted->getParent());
        $this->assertSame($donorMarkup, (string) $donor);
        $this->assertSame($receiverChildren, $receiver->getInnerBlocks());
        $this->assertSame($receiverContent, $receiver->getInnerContent());
        $this->assertSame($top, $receiver->getParent());
        $this->assertNull($top->getParent());
        $this->assertSame($topMarkup, (string) $top);
    }

    /**
     * @return \Iterator<string, array{Closure(BlockNode, BlockNode, BlockNode): BlockNode}>
     */
    public static function refusedSecondBlockProvider(): \Iterator
    {
        yield 'insertInnerBlockAt()' => [static fn (BlockNode $receiver, BlockNode $accepted, BlockNode $refused): BlockNode => $receiver->insertInnerBlockAt(1, $accepted, $refused)];
        yield 'replaceInnerBlockAt()' => [static fn (BlockNode $receiver, BlockNode $accepted, BlockNode $refused): BlockNode => $receiver->replaceInnerBlockAt(0, $accepted, $refused)];
        yield 'prependInnerBlocks()' => [static fn (BlockNode $receiver, BlockNode $accepted, BlockNode $refused): BlockNode => $receiver->prependInnerBlocks([$accepted, $refused])];
        yield 'appendInnerBlocks()' => [static fn (BlockNode $receiver, BlockNode $accepted, BlockNode $refused): BlockNode => $receiver->appendInnerBlocks([$accepted, $refused])];
        yield 'setInnerBlocks()' => [static fn (BlockNode $receiver, BlockNode $accepted, BlockNode $refused): BlockNode => $receiver->setInnerBlocks([$accepted, $refused])];
        yield 'setInnerBlocks(), refused inside a parsed array' => [
            static fn (BlockNode $receiver, BlockNode $accepted, BlockNode $refused): BlockNode => $receiver->setInnerBlocks([
                $accepted,
                ['blockName' => 'core/quote', 'innerBlocks' => [$refused]],
            ]),
        ];
        yield 'prependInnerBlocks(), accepted inside a parsed array' => [
            static fn (BlockNode $receiver, BlockNode $accepted, BlockNode $refused): BlockNode => $receiver->prependInnerBlocks([
                ['blockName' => 'core/quote', 'innerBlocks' => [$accepted]],
                $refused,
            ]),
        ];
        foreach (['appendInnerBlocks', 'prependInnerBlocks'] as $method) {
            yield $method . '(), holding every child of the receiver' => [
                static fn (BlockNode $receiver, BlockNode $accepted, BlockNode $refused): BlockNode => $receiver->{$method}([
                    ['blockName' => 'core/group', 'innerBlocks' => $receiver->getInnerBlocks()],
                    $accepted,
                    $refused,
                ]),
            ];
        }
        yield 'applyReplacements()' => [static fn (BlockNode $receiver, BlockNode $accepted, BlockNode $refused): BlockNode => $receiver->applyReplacements([0 => [$accepted], 1 => [$refused]])];
        yield 'applyReplacements(), both for one child' => [static fn (BlockNode $receiver, BlockNode $accepted, BlockNode $refused): BlockNode => $receiver->applyReplacements([1 => [$accepted, $refused]])];
    }

    public function testPlaceholdersAreFoundFromEitherEndOfTheContent(): void
    {
        $children = \array_map(static fn (int $i): BlockNode => new BlockNode("core/n{$i}"), \range(0, 9));
        $node = new BlockNode('core/group', [], $children, ['<div>', '</div>']);

        // Exercises both scan directions: low indexes scan forward, high indexes scan backward.
        foreach ([0, 1, 4, 5, 8, 9] as $index) {
            $node->replaceInnerBlockAt($index, new BlockNode("core/r{$index}"));
        }

        $this->assertSame(
            ['core/r0', 'core/r1', 'core/n2', 'core/n3', 'core/r4', 'core/r5', 'core/n6', 'core/n7', 'core/r8', 'core/r9'],
            $this->names($node)
        );
        $this->assertCount(10, \array_filter($node->getInnerContent(), static fn (?string $chunk): bool => $chunk === null));
        $this->assertSame('<div>', $node->getInnerContent()[0]);
        $content = $node->getInnerContent();
        $this->assertSame('</div>', \end($content));
    }

    public function testInsertingIntoAContainerTheParserLeftEmptyStaysInsideTheWrapper(): void
    {
        $group = BlockNode::createFromString("<!-- wp:group -->\n<div class=\"wp-block-group\"></div>\n<!-- /wp:group -->");

        $this->assertSame(["\n<div class=\"wp-block-group\"></div>\n"], $group->getInnerContent(), 'the parser keeps both tags in one chunk');

        $group->appendInnerBlock(BlockNode::createFromString('<!-- wp:paragraph --><p>in</p><!-- /wp:paragraph -->'));

        $this->assertSame(["\n<div class=\"wp-block-group\">", null, "</div>\n"], $group->getInnerContent());
        $this->assertStringContainsString('<div class="wp-block-group"><!-- wp:paragraph --><p>in</p><!-- /wp:paragraph --></div>', (string) $group);
    }

    public function testSettingTheChildrenOfAContainerTheParserLeftEmptyStaysInsideTheWrapper(): void
    {
        $group = BlockNode::createFromString("<!-- wp:group -->\n<div class=\"wp-block-group\"></div>\n<!-- /wp:group -->");

        $group->setInnerBlocks([new BlockNode('core/a'), new BlockNode('core/b')]);

        $this->assertSame(["\n<div class=\"wp-block-group\">", null, "\n\n", null, "</div>\n"], $group->getInnerContent());
        $this->assertSame("<!-- wp:group -->\n<div class=\"wp-block-group\"><!-- wp:a /-->\n\n<!-- wp:b /--></div>\n<!-- /wp:group -->", (string) $group);
    }

    public function testMovingSeveralChildrenOutInOneCallTakesTheirPlaceholdersAlong(): void
    {
        [$a, $b, $c] = [new BlockNode('core/a'), new BlockNode('core/b'), new BlockNode('core/c')];
        $donor = new BlockNode('core/group', [], [$a, $b, $c], ['<div>', null, "\n\n", null, "\n\n", null, '</div>']);
        $receiver = new BlockNode('core/column', [], [], ['<div>', '</div>']);

        $receiver->appendInnerBlocks([$a, $c]);

        $this->assertSame([$b], $donor->getInnerBlocks());
        $this->assertSame(['<div>', null, '</div>'], $donor->getInnerContent());
        $this->assertSame('<!-- wp:group --><div><!-- wp:b /--></div><!-- /wp:group -->', (string) $donor);
        $this->assertSame([$a, $c], $receiver->getInnerBlocks());
        $this->assertSame(['<div>', null, "\n\n", null, '</div>'], $receiver->getInnerContent());
    }

    public function testMovingSeveralOwnChildrenInOneCallTakesTheirPlaceholdersAlong(): void
    {
        [$a, $b, $c] = [new BlockNode('core/a'), new BlockNode('core/b'), new BlockNode('core/c')];
        $group = new BlockNode('core/group', [], [$a, $b, $c], ['<div>', null, "\n\n", null, "\n\n", null, '</div>']);

        $group->appendInnerBlocks([$a, $c]);

        $this->assertSame([$b, $a, $c], $group->getInnerBlocks());
        $this->assertSame(['<div>', null, "\n\n", null, "\n\n", null, '</div>'], $group->getInnerContent());
    }

    public function testChangingTheChildrenOfALockedNodeIsRefusedAsSuchWithAnOwnChildNestedInAnArray(): void
    {
        $group = $this->group();
        $a = $group->getInnerBlocks()[0];
        $markup = (string) $group;

        foreach (['appendInnerBlocks', 'prependInnerBlocks'] as $method) {
            $group->lockChildren();
            try {
                $group->{$method}([['blockName' => 'core/quote', 'innerBlocks' => [$a]]]);
                $this->fail($method . '() changed a locked list.');
            } catch (LogicException $exception) {
                $this->assertStringStartsWith('Cannot change the children of "core/group" while a visitor is visiting them.', $exception->getMessage());
            } finally {
                $group->unlockChildren();
            }

            $this->assertSame($group, $a->getParent());
            $this->assertSame($markup, (string) $group);
        }
    }

    public function testInsertingIntoAContainerWithoutAnyClosingTagAppendsAtTheEnd(): void
    {
        $node = new BlockNode('core/group', [], [], ['<div>']);

        $node->appendInnerBlock(new BlockNode('core/paragraph'));

        $this->assertSame(['<div>', null], $node->getInnerContent());
    }

    public function testInsertingIntoAContainerWithNoContentAtAll(): void
    {
        $node = new BlockNode('core/group');

        $node->appendInnerBlock(new BlockNode('core/paragraph'));

        $this->assertSame([null], $node->getInnerContent());
    }

    public function testAChunkThatIsOnlyAClosingTagIsNotSplit(): void
    {
        $node = new BlockNode('core/group', [], [], ['</div>']);

        $node->appendInnerBlock(new BlockNode('core/paragraph'));

        $this->assertSame(['</div>', null], $node->getInnerContent());
    }

    public function testABlockNameWithAnUnderscoreLoadsAsTheParserReadsIt(): void
    {
        $root = BlockNode::createRoot('<!-- wp:my_plugin/my_block /-->');

        $this->assertSame('my_plugin/my_block', $root->getInnerBlocks()[0]->getBlockName());
        $this->assertSame('<!-- wp:my_plugin/my_block /-->', (string) $root);
    }

    public function testInsertingAChildIntoItsOwnParentMovesIt(): void
    {
        $node = new BlockNode('core/group', [], [new BlockNode('core/a'), new BlockNode('core/b'), new BlockNode('core/c')]);
        [$a, $b, $c] = $node->getInnerBlocks();

        $node->insertInnerBlockAt(0, $c);

        $this->assertSame([$c, $a, $b], $node->getInnerBlocks());
        $this->assertSame($node, $c->getParent());
        $this->assertSame([null, "\n\n", null, "\n\n", null], $node->getInnerContent());
    }

    public function testInsertingAChildBackAtItsOwnPlaceKeepsTheContent(): void
    {
        $group = $this->group();
        $before = $group->getInnerContent();
        [$a, $b] = $group->getInnerBlocks();

        $group->insertInnerBlockAt(1, $b);

        $this->assertSame([$a, $b], $group->getInnerBlocks());
        $this->assertSame($before, $group->getInnerContent());
    }

    public function testReplacingAChildBySiblingMovesTheSibling(): void
    {
        $node = new BlockNode('core/group', [], [new BlockNode('core/a'), new BlockNode('core/b'), new BlockNode('core/c')]);
        [$a, $b, $c] = $node->getInnerBlocks();

        $node->replaceInnerBlockAt(2, $a);

        $this->assertSame([$b, $a], $node->getInnerBlocks());
        $this->assertNull($c->getParent());
        $this->assertSame($node, $a->getParent());
    }

    public function testTheSameNodeCannotBeInsertedTwiceAtOnce(): void
    {
        $node = new BlockNode('core/group');
        $child = new BlockNode('core/a');

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Cannot add block "core/a" to "core/group" twice');

        $node->insertInnerBlockAt(0, $child, $child);
    }

    public function testTheSameNodeCannotReplaceAChildTwice(): void
    {
        $group = $this->group();
        $children = $group->getInnerBlocks();
        $markup = (string) $group;
        $child = new BlockNode('core/a');

        try {
            $group->replaceInnerBlockAt(0, $child, $child);
            $this->fail('The node was listed twice.');
        } catch (LogicException $exception) {
            $this->assertStringContainsString('Cannot add block "core/a" to "core/group" twice', $exception->getMessage());
        }

        $this->assertSame($children, $group->getInnerBlocks());
        $this->assertSame($markup, (string) $group);
        $this->assertNull($child->getParent());
    }

    public function testABatchCannotGiveTheSameNodeToTwoChildren(): void
    {
        $group = $this->group();
        $children = $group->getInnerBlocks();
        $markup = (string) $group;
        $child = new BlockNode('core/a');

        try {
            $group->applyReplacements([0 => [$child], 1 => [$child]]);
            $this->fail('The node was listed twice.');
        } catch (LogicException $exception) {
            $this->assertStringContainsString('Cannot add block "core/a" to "core/group" twice', $exception->getMessage());
        }

        $this->assertSame($children, $group->getInnerBlocks());
        $this->assertSame($markup, (string) $group);
        $this->assertNull($child->getParent());
    }

    public function testSetInnerContentWithAStringPutsTheChildrenAfterIt(): void
    {
        $group = $this->group();

        $group->setInnerContent('<p class="intro">Intro</p>');

        $this->assertSame(['<p class="intro">Intro</p>', null, "\n\n", null], $group->getInnerContent());
    }

    public function testTheConstructorDoesNotSplitHandWrittenContent(): void
    {
        $node = new BlockNode('core/group', [], [new BlockNode('core/a')], ['<div>Hello</div>']);

        $this->assertSame(['<div>Hello</div>', null], $node->getInnerContent());
    }

    public function testInsertingIntoAnEmptyContainerIgnoresAClosingTagInsideAComment(): void
    {
        $group = BlockNode::createFromString('<!-- wp:group --><div class="wp-block-group"></div><!-- </div> --><!-- /wp:group -->');

        $group->appendInnerBlock(new BlockNode('core/paragraph'));

        $this->assertSame(['<div class="wp-block-group">', null, '</div><!-- </div> -->'], $group->getInnerContent());
    }

    public function testExpandingATopLevelBlockWritesTheSiblingsAdjacent(): void
    {
        $root = BlockNode::createRoot('<!-- wp:paragraph --><p>A</p><!-- /wp:paragraph -->');
        $a = $root->getInnerBlocks()[0];

        $root->replaceInnerBlockAt(0, $a, BlockNode::createFromString('<!-- wp:paragraph --><p>B</p><!-- /wp:paragraph -->'));

        $this->assertSame('<!-- wp:paragraph --><p>A</p><!-- /wp:paragraph --><!-- wp:paragraph --><p>B</p><!-- /wp:paragraph -->', (string) $root);
        $this->assertCount(2, \parse_blocks((string) $root));
    }

    public function testClearInnerContentOnAParsedRootChangesNothing(): void
    {
        $html = "<!-- wp:a /-->\n\n<!-- wp:b /-->";
        $root = BlockNode::createRoot($html);

        $root->clearInnerContent();

        $this->assertSame([null, null, null], $root->getInnerContent());
        $this->assertSame($html, (string) $root);
    }

    public function testARootRebuiltFromParsedBlocksSerializesBackByteForByte(): void
    {
        $html = "<!-- wp:a /-->\n\n<!-- wp:b /-->\n";

        $root = BlockNode::createRoot('')->setInnerBlocks(\parse_blocks($html));

        $this->assertSame($html, (string) $root);
    }

    public function testARootSerializesBackByteForByte(): void
    {
        $html = "<!-- wp:paragraph --><p>A</p><!-- /wp:paragraph -->\n\n<!-- wp:paragraph --><p>B</p><!-- /wp:paragraph -->\n";

        $this->assertSame($html, (string) BlockNode::createRoot($html));
    }

    public function testALockedNodeRejectsEveryChildChangeButNotItsContent(): void
    {
        $node = new BlockNode('core/group', [], [new BlockNode('core/a')], ['<div>', null, '</div>']);
        $node->lockChildren();

        $attempts = [
            'append' => static fn (): BlockNode => $node->appendInnerBlock(new BlockNode('core/b')),
            'replace' => static fn (): BlockNode => $node->replaceInnerBlockAt(0, new BlockNode('core/b')),
            'remove' => static fn (): BlockNode => $node->removeInnerBlockAt(0),
            'set' => static fn (): BlockNode => $node->setInnerBlocks([]),
            'apply' => static fn (): BlockNode => $node->applyReplacements([0 => []]),
            'steal' => static fn (): BlockNode => new BlockNode('core/x', [], [$node->getInnerBlocks()[0]]),
        ];
        foreach ($attempts as $name => $attempt) {
            try {
                $attempt();
                $this->fail($name . ' should be rejected');
            } catch (LogicException $exception) {
                $this->assertStringContainsString('"core/group" while a visitor is visiting', $exception->getMessage(), $name);
            }
        }

        $node->setAttribute('x', 1)->wrapInnerContent('<section>', '</section>')->setInnerContent(['<p>', null, '</p>']);
        $this->assertCount(1, $node->getInnerBlocks());

        $node->unlockChildren();
        $node->removeInnerBlockAt(0);
        $this->assertSame([], $node->getInnerBlocks());
    }

    public function testLocksNest(): void
    {
        $node = new BlockNode('core/group', [], [new BlockNode('core/a')]);
        $node->lockChildren();
        $node->lockChildren();
        $node->unlockChildren();

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Cannot change the children of "core/group" while a visitor is visiting them');

        $node->removeInnerBlockAt(0);
    }

    public function testALockedNodeAcceptsAnEmptyBatch(): void
    {
        $node = new BlockNode('core/group', [], [new BlockNode('core/a')]);
        $node->lockChildren();

        $node->applyReplacements([])->appendInnerBlocks([])->prependInnerBlocks([]);

        $this->assertCount(1, $node->getInnerBlocks());
    }

    public function testANodeSerializedWhileLockedComesBackUnlocked(): void
    {
        $node = new BlockNode('core/group', [], [new BlockNode('core/a')]);
        $node->lockChildren();

        $copy = \unserialize(\serialize($node));

        $this->assertInstanceOf(BlockNode::class, $copy);
        $copy->removeInnerBlockAt(0);
        $this->assertSame([], $copy->getInnerBlocks());
    }

    public function testTheTraversalInternalsAreMarkedInternal(): void
    {
        foreach (['lockChildren', 'unlockChildren', 'applyReplacements'] as $method) {
            $this->assertStringContainsString('@internal', (string) (new \ReflectionMethod(BlockNode::class, $method))->getDocComment(), $method);
        }
    }

    public function testUnlockingChildrenThatAreNotLockedIsRejected(): void
    {
        $node = new BlockNode('core/group');

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('are not locked');

        $node->unlockChildren();
    }

    public function testARefusedCycleThroughAParsedArrayLeavesTheTreeUntouched(): void
    {
        $root = BlockNode::createRoot('<!-- wp:group --><div><!-- wp:paragraph /--></div><!-- /wp:group -->');
        $group = $root->getInnerBlocks()[0];
        $paragraph = $group->getInnerBlocks()[0];

        try {
            $paragraph->setInnerBlocks([['blockName' => 'core/cover', 'innerBlocks' => [$group]]]);
            $this->fail('A cycle through a parsed array should be rejected');
        } catch (LogicException $exception) {
            $this->assertStringContainsString('that would close a cycle', $exception->getMessage());
        }

        $this->assertSame([$group], $root->getInnerBlocks());
        $this->assertSame($root, $group->getParent());
        $this->assertSame([], $paragraph->getInnerBlocks());
    }

    public function testTheConstructorTakesNoChildBeforeEveryGivenNodeIsChecked(): void
    {
        $free = new BlockNode('core/group', [], [new BlockNode('core/a')]);
        $locked = new BlockNode('core/group', [], [new BlockNode('core/b')]);
        $locked->lockChildren();

        try {
            new BlockNode('core/cover', [], [$free->getInnerBlocks()[0], $locked->getInnerBlocks()[0]]);
            $this->fail('Taking a child from a locked node should be rejected');
        } catch (LogicException) {
        }

        $this->assertCount(1, $free->getInnerBlocks());
        $this->assertSame($free, $free->getInnerBlocks()[0]->getParent());
    }

    public function testNodesHiddenInParsedArraysAreAllCheckedBeforeAnyIsMoved(): void
    {
        $target = new BlockNode('core/group', [], [], ['<div></div>']);
        $free = new BlockNode('core/group', [], [new BlockNode('core/a')]);
        $locked = new BlockNode('core/group', [], [new BlockNode('core/b')]);
        $locked->lockChildren();

        try {
            $target->appendInnerBlocks([
                ['blockName' => 'core/cover', 'innerBlocks' => [$free->getInnerBlocks()[0]]],
                ['blockName' => 'core/cover', 'innerBlocks' => [$locked->getInnerBlocks()[0]]],
            ]);
            $this->fail('Taking a child from a locked node should be rejected');
        } catch (LogicException) {
        }

        $this->assertCount(1, $free->getInnerBlocks());
        $this->assertSame($free, $free->getInnerBlocks()[0]->getParent());
        $this->assertSame([], $target->getInnerBlocks());
        $this->assertSame(['<div></div>'], $target->getInnerContent());
    }

    /**
     * @param array<int, int> $plan Index of the child => how many nodes replace it.
     * @param list<string|null> $content
     */
    #[DataProvider('batchReplacementProvider')]
    public function testBatchReplacementMatchesOneByOneReplacement(array $content, array $plan): void
    {
        $build = static function () use ($content): BlockNode {
            $children = \array_map(
                static fn (int $i): BlockNode => new BlockNode('core/c' . $i),
                \array_keys(\array_keys($content, null, true))
            );

            return new BlockNode('core/group', [], $children, $content);
        };
        $replacementsFor = static function (BlockNode $node) use ($plan): array {
            $replacements = [];
            foreach ($plan as $index => $count) {
                $replacements[$index] = [];
                for ($i = 0; $i < $count; $i++) {
                    $replacements[$index][] = $i === 0 && $count > 1 ? $node->getInnerBlocks()[$index] : new BlockNode('core/new');
                }
            }

            return $replacements;
        };

        $oneByOne = $build();
        $replacements = $replacementsFor($oneByOne);
        \krsort($replacements);
        foreach ($replacements as $index => $nodes) {
            $oneByOne->replaceInnerBlockAt($index, ...$nodes);
        }

        $batch = $build();
        $batch->applyReplacements($replacementsFor($batch));

        $this->assertSame($oneByOne->getInnerContent(), $batch->getInnerContent());
        $this->assertSame($this->names($oneByOne), $this->names($batch));
    }

    /**
     * @return \Iterator<string, array{list<string|null>, array<int, int>}>
     */
    public static function batchReplacementProvider(): \Iterator
    {
        $separated = ['<div>', null, "\n\n", null, "\n\n", null, "\n\n", null, '</div>'];
        $tight = ['<div>', null, null, '<hr>', null, ' ', null];

        yield 'remove all' => [$separated, [0 => 0, 1 => 0, 2 => 0, 3 => 0]];
        yield 'remove every other' => [$separated, [0 => 0, 2 => 0]];
        yield 'remove the last two' => [$separated, [2 => 0, 3 => 0]];
        yield 'remove next to an expansion' => [$separated, [1 => 0, 2 => 3]];
        yield 'expand then remove' => [$separated, [1 => 2, 2 => 0]];
        yield 'swap and remove' => [$separated, [0 => 1, 3 => 0]];
        yield 'tight remove all' => [$tight, [0 => 0, 1 => 0, 2 => 0, 3 => 0]];
        yield 'tight remove around markup' => [$tight, [1 => 0, 2 => 0]];
        yield 'tight expand' => [$tight, [3 => 2, 0 => 0]];

        $mixed = ['<div>', null, "\n", null, "\n\n", null, ' ', null, '</div>'];
        yield 'expand the first after removing the second' => [$mixed, [0 => 2, 1 => 0]];
        yield 'expand the first after expanding the second' => [$mixed, [0 => 3, 1 => 2]];
        yield 'expand the second after removing the third' => [$mixed, [1 => 2, 2 => 0]];
        yield 'expand the first of a tight list after removing the rest' => [$tight, [0 => 2, 1 => 0, 2 => 0]];
    }

    public function testBatchReplacementRejectsASibling(): void
    {
        $node = new BlockNode('core/group', [], [new BlockNode('core/a'), new BlockNode('core/b')]);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Cannot replace child 0 of "core/group" by one of its siblings');

        $node->applyReplacements([0 => [$node->getInnerBlocks()[1]]]);
    }

    public function testRemovingEveryChildOfAWideParentStaysLinear(): void
    {
        self::assertStaysLinear(static function (int $count): float {
            $node = new BlockNode('core/group', [], \array_map(static fn (): BlockNode => new BlockNode('core/a'), \range(1, $count)));

            $start = self::cpuTime();
            $node->applyReplacements(\array_fill(0, $count, []));
            $elapsed = self::cpuTime() - $start;

            self::assertSame([], $node->getInnerBlocks());

            return $elapsed;
        });
    }

    public function testTheConstructorMovesAChildThatAlreadyHasAParent(): void
    {
        $group = $this->group();
        [$a, $b] = $group->getInnerBlocks();

        $cover = new BlockNode('core/cover', [], [$a]);

        $this->assertSame([$b], $group->getInnerBlocks());
        $this->assertSame($cover, $a->getParent());
        $this->assertStringNotContainsString('<p>A</p>', (string) $group);
    }

    public function testCreateMovesTheChildrenOfAnotherNode(): void
    {
        $group = $this->group();
        $children = $group->getInnerBlocks();

        $copy = BlockNode::create(['blockName' => 'core/columns', 'innerBlocks' => $children]);

        $this->assertSame($children, $copy->getInnerBlocks());
        $this->assertSame([], $group->getInnerBlocks());
    }

    public function testACloneIsADetachedCopyOfTheWholeSubtree(): void
    {
        $root = BlockNode::createRoot('<!-- wp:group --><div><!-- wp:columns --><div><!-- wp:column /--></div><!-- /wp:columns --></div><!-- /wp:group -->');
        $group = $root->getInnerBlocks()[0];
        $before = (string) $group;

        $copy = clone $group;
        $columns = $copy->getInnerBlocks()[0];

        $this->assertNull($copy->getParent());
        $this->assertSame($before, (string) $copy);
        $this->assertNotSame($group->getInnerBlocks()[0], $columns);
        $this->assertSame($copy, $columns->getParent());
        $this->assertNotSame($group->getInnerBlocks()[0]->getInnerBlocks()[0], $columns->getInnerBlocks()[0]);
        $this->assertSame($columns, $columns->getInnerBlocks()[0]->getParent());
    }

    public function testChangingACloneLeavesTheOriginalAlone(): void
    {
        $group = $this->group();
        $before = (string) $group;

        $copy = clone $group;
        $copy->getInnerBlocks()[0]->setAttribute('align', 'wide');
        (new BlockNode('core/column'))->appendInnerBlock($copy->getInnerBlocks()[1]);

        $this->assertSame($before, (string) $group);
        $this->assertCount(1, $copy->getInnerBlocks());
        $this->assertSame($group, $group->getInnerBlocks()[1]->getParent());
    }

    public function testACloneTakenDuringATraversalIsNotLocked(): void
    {
        $group = $this->group();
        $group->lockChildren();

        try {
            $copy = clone $group;
        } finally {
            $group->unlockChildren();
        }

        $copy->appendInnerBlock(new BlockNode('core/separator'));

        $this->assertCount(3, $copy->getInnerBlocks());
    }

    public function testANewSiblingCopiesTheSeparatorOfTheList(): void
    {
        $node = new BlockNode('core/group', [], [new BlockNode('core/a'), new BlockNode('core/b'), new BlockNode('core/c')], ["<div>\n", null, "\n", null, "\n", null, "\n</div>"]);

        $node->insertInnerBlockAt(1, new BlockNode('core/x'));
        $node->appendInnerBlock(new BlockNode('core/y'));
        $node->replaceInnerBlockAt(0, ...[$node->getInnerBlocks()[0], new BlockNode('core/z')]);

        $this->assertSame(["<div>\n", null, "\n", null, "\n", null, "\n", null, "\n", null, "\n", null, "\n</div>"], $node->getInnerContent());
    }

    public function testATightListStaysTight(): void
    {
        $node = new BlockNode('core/buttons', [], [new BlockNode('core/a'), new BlockNode('core/b')], ['<div>', null, null, '</div>']);

        $node->appendInnerBlock(new BlockNode('core/c'));
        $node->insertInnerBlockAt(0, new BlockNode('core/d'));

        $this->assertSame(['<div>', null, null, null, null, '</div>'], $node->getInnerContent());
    }

    public function testSiblingsSeparatedByMarkupGetABlankLine(): void
    {
        $node = new BlockNode('core/group', [], [new BlockNode('core/a'), new BlockNode('core/b')], ['<div>', null, '<hr>', null, '</div>']);

        $node->appendInnerBlock(new BlockNode('core/c'));

        $this->assertSame(['<div>', null, '<hr>', null, "\n\n", null, '</div>'], $node->getInnerContent());
    }

    public function testAnOnlyChildGetsABlankLine(): void
    {
        $node = new BlockNode('core/group', [], [new BlockNode('core/a')], ['<div>', null, '</div>']);

        $node->appendInnerBlock(new BlockNode('core/b'));

        $this->assertSame(['<div>', null, "\n\n", null, '</div>'], $node->getInnerContent());
    }

    public function testATopLevelSiblingIsWrittenAdjacentAsSerializeBlocksDoes(): void
    {
        $root = BlockNode::createRoot("<!-- wp:a /-->\n\n<!-- wp:b /-->");

        $root->appendInnerBlock(new BlockNode('core/c'));

        $this->assertSame("<!-- wp:a /-->\n\n<!-- wp:b /--><!-- wp:c /-->", (string) $root);
        $this->assertCount(\count($root->getInnerBlocks()), \parse_blocks((string) $root), 'a reparse must give the same top-level blocks');
    }

    #[DataProvider('ownChildrenMoveProvider')]
    public function testMovingSeveralOwnChildrenKeepsTheOthersInOrder(Closure $move, string $expected): void
    {
        $list = new BlockNode('core/list', [], [
            new BlockNode('core/list-item', ['n' => 1]),
            new BlockNode('core/list-item', ['n' => 2]),
            new BlockNode('core/list-item', ['n' => 3]),
            new BlockNode('core/list-item', ['n' => 4]),
        ]);

        $move($list, ...$list->getInnerBlocks());

        $this->assertSame($expected, \implode(',', \array_map(static fn (BlockNode $item): string => (string) $item->getAttribute('n'), $list->getInnerBlocks())));
        foreach ($list->getInnerBlocks() as $item) {
            $this->assertSame($list, $item->getParent());
        }
    }

    /**
     * @return \Iterator<string, array{Closure(BlockNode, BlockNode, BlockNode, BlockNode, BlockNode): mixed, string}>
     */
    public static function ownChildrenMoveProvider(): \Iterator
    {
        yield 'moving the last two to the end is a no-op' => [static fn (BlockNode $list, BlockNode $a, BlockNode $b, BlockNode $c, BlockNode $d): BlockNode => $list->insertInnerBlockAt(4, $c, $d), '1,2,3,4'];
        yield 'appending the last two swapped' => [static fn (BlockNode $list, BlockNode $a, BlockNode $b, BlockNode $c, BlockNode $d): BlockNode => $list->appendInnerBlocks([$d, $c]), '1,2,4,3'];
        yield 'inserting two own children before the last' => [static fn (BlockNode $list, BlockNode $a, BlockNode $b, BlockNode $c, BlockNode $d): BlockNode => $list->insertInnerBlockAt(3, $a, $c), '2,1,3,4'];
        yield 'replacing a child by two earlier siblings' => [static fn (BlockNode $list, BlockNode $a, BlockNode $b, BlockNode $c, BlockNode $d): BlockNode => $list->replaceInnerBlockAt(2, $a, $b), '1,2,4'];
    }

    public function testMovingEveryChildOfAHandWrittenContainerKeepsItsMarkup(): void
    {
        $node = new BlockNode('core/group', [], [new BlockNode('core/a'), new BlockNode('core/b')]);
        $node->setInnerContent('<p class="intro">Intro</p>');
        [$a, $b] = $node->getInnerBlocks();
        $content = $node->getInnerContent();

        $node->insertInnerBlockAt(0, $b, $a);

        $this->assertSame([$b, $a], $node->getInnerBlocks());
        $this->assertSame($content, $node->getInnerContent(), 'the markup must not be cut as if the container were empty');
        $this->assertSame('<p class="intro">Intro</p>', $content[0]);
    }

    public function testMovingAChildKeepsTheSeparatorTheListUsed(): void
    {
        $columns = new BlockNode('core/columns', [], [new BlockNode('core/column'), new BlockNode('core/column')], ['<div class="wp-block-columns">', null, null, '</div>']);
        [$first, $second] = $columns->getInnerBlocks();

        $columns->insertInnerBlockAt(0, $second);
        $this->assertSame(['<div class="wp-block-columns">', null, null, '</div>'], $columns->getInnerContent());

        $columns->replaceInnerBlockAt(0, $first, $second);
        $this->assertSame([$first, $second], $columns->getInnerBlocks());
        $this->assertSame(['<div class="wp-block-columns">', null, null, '</div>'], $columns->getInnerContent());
    }

    #[DataProvider('invalidSiblingArrayProvider')]
    public function testAnInvalidParsedArrayIsRejectedBeforeAnyNestedNodeMoves(array $invalid, string $exception): void
    {
        $own = new BlockNode('core/group', [], [new BlockNode('core/paragraph')]);
        $paragraph = $own->getInnerBlocks()[0];
        $target = new BlockNode('core/group', [], [], ['<div></div>']);

        try {
            // A node and an array without inner blocks come first: the check goes on past them.
            $target->appendInnerBlocks([
                new BlockNode('core/spacer'),
                ['blockName' => 'core/separator'],
                ['blockName' => 'core/quote', 'innerBlocks' => [$paragraph]],
                $invalid,
            ]);
            $this->fail('The invalid array should be rejected');
        } catch (\Throwable $caught) {
            $this->assertInstanceOf($exception, $caught);
        }

        $this->assertSame([$paragraph], $own->getInnerBlocks());
        $this->assertSame($own, $paragraph->getParent());
        $this->assertSame([], $target->getInnerBlocks());
    }

    /**
     * @return \Iterator<string, array{array<string, mixed>, class-string<\Throwable>}>
     */
    public static function invalidSiblingArrayProvider(): \Iterator
    {
        yield 'invalid name' => [['blockName' => 'Not Valid'], InvalidArgumentException::class];
        yield 'invalid chunk' => [['blockName' => 'core/paragraph', 'innerContent' => [5]], InvalidArgumentException::class];
        yield 'nested root name' => [['blockName' => 'core/group', 'innerBlocks' => [['blockName' => '@root']]], InvalidArgumentException::class];
        yield 'freeform parent' => [['blockName' => null, 'innerBlocks' => [['blockName' => 'core/paragraph']]], LogicException::class];
    }

    public function testANodeListedTwiceAcrossParsedArraysIsRejectedBeforeAnythingMoves(): void
    {
        $own = new BlockNode('core/group', [], [new BlockNode('core/paragraph')]);
        $paragraph = $own->getInnerBlocks()[0];
        $target = new BlockNode('core/group', [], [], ['<div></div>']);

        try {
            $target->appendInnerBlocks([$paragraph, ['blockName' => 'core/quote', 'innerBlocks' => [$paragraph]]]);
            $this->fail('A node listed twice should be rejected');
        } catch (LogicException $caught) {
            $this->assertStringContainsString('twice', $caught->getMessage());
        }

        $this->assertSame([$paragraph], $own->getInnerBlocks());
        $this->assertSame([], $target->getInnerBlocks());
    }

    public function testAnOwnChildNestedInAParsedArrayCanBeAppended(): void
    {
        $group = BlockNode::createFromString('<!-- wp:group --><div><!-- wp:paragraph --><p>a</p><!-- /wp:paragraph --><!-- wp:paragraph --><p>b</p><!-- /wp:paragraph --></div><!-- /wp:group -->');
        $a = $group->getInnerBlocks()[0];

        $group->appendInnerBlocks([['blockName' => 'core/quote', 'innerContent' => ['<blockquote>', null, '</blockquote>'], 'innerBlocks' => [$a]]]);

        $this->assertCount(2, $group->getInnerBlocks());
        $this->assertSame('core/quote', $group->getInnerBlocks()[1]->getBlockName());
        $this->assertSame([$a], $group->getInnerBlocks()[1]->getInnerBlocks());
        $this->assertSame(1, \substr_count((string) $group, '<p>a</p>'));
    }

    public function testSetInnerBlocksKeepsTheInvariantsWhenAnOwnChildIsNestedInAParsedArray(): void
    {
        $group = new BlockNode('core/group', [], [new BlockNode('core/a'), new BlockNode('core/b')], ['<div>', null, '<hr/>', null, '</div>']);
        [$a, $b] = $group->getInnerBlocks();

        $group->setInnerBlocks([['blockName' => 'core/quote', 'innerBlocks' => [$a]], $b]);

        $this->assertCount(2, $group->getInnerBlocks());
        $this->assertCount(2, \array_keys($group->getInnerContent(), null, true));
        $this->assertSame([$a], $group->getInnerBlocks()[0]->getInnerBlocks());
        $this->assertSame($group, $b->getParent());
    }

    public function testSetInnerBlocksLeavesTheContentUntouchedWhenAnOwnChildIsNestedInAParsedArray(): void
    {
        $content = ['<div>', null, '<hr/>', null, '</div>'];
        $group = new BlockNode('core/group', [], [new BlockNode('core/a'), new BlockNode('core/b')], $content);
        [$a, $b] = $group->getInnerBlocks();

        $group->setInnerBlocks([['blockName' => 'core/quote', 'innerBlocks' => [$a]], $b]);

        // Same number of children: the content is the one a list of plain nodes would leave.
        $this->assertSame($content, $group->getInnerContent());

        $group->setInnerBlocks([['blockName' => 'core/cover', 'innerBlocks' => [$b]], $group->getInnerBlocks()[0]]);

        $this->assertSame($content, $group->getInnerContent());
        $this->assertSame(['core/cover', 'core/quote'], \array_map(static fn (BlockNode $block): ?string => $block->getBlockName(), $group->getInnerBlocks()));
    }

    public function testSetInnerBlocksLaysANewCountOutOnTheContentAsItWasWhenAnOwnChildIsNested(): void
    {
        $build = static fn (): BlockNode => new BlockNode('core/list', [], [new BlockNode('core/a'), new BlockNode('core/b'), new BlockNode('core/c')], ["\n<ul>", null, "\n", null, "\n", null, "</ul>\n"]);

        $plain = $build();
        [$a, , $c] = $plain->getInnerBlocks();
        $plain->setInnerBlocks([$a, $c]);

        $nested = $build();
        [$a, , $c] = $nested->getInnerBlocks();
        $nested->setInnerBlocks([['blockName' => 'core/quote', 'innerBlocks' => [$a]], $c]);

        $this->assertSame(["\n<ul>", null, "\n", null, "</ul>\n"], $plain->getInnerContent());
        $this->assertSame($plain->getInnerContent(), $nested->getInnerContent());
    }

    /**
     * @param 'appendInnerBlocks'|'prependInnerBlocks' $method
     */
    #[DataProvider('nestedOwnChildProvider')]
    public function testAnOwnChildNestedInAParsedArrayKeepsTheSeparatorOfItsSiblings(string $method, int $nested): void
    {
        $build = static fn (): BlockNode => new BlockNode('core/list', [], [new BlockNode('core/a'), new BlockNode('core/b')], ["\n<ul>", null, "\n", null, "</ul>\n"]);

        // Left with one child, the list has no separator to read: it is the one the two used.
        $plain = $build();
        $plain->{$method}([$plain->getInnerBlocks()[$nested]]);

        $wrapped = $build();
        $wrapped->{$method}([['blockName' => 'core/quote', 'innerBlocks' => [$wrapped->getInnerBlocks()[$nested]]]]);

        $this->assertSame(["\n<ul>", null, "\n", null, "</ul>\n"], $plain->getInnerContent());
        $this->assertSame($plain->getInnerContent(), $wrapped->getInnerContent());
        $this->assertCount(2, $wrapped->getInnerBlocks());
    }

    /**
     * @return \Iterator<string, array{string, int}>
     */
    public static function nestedOwnChildProvider(): \Iterator
    {
        yield 'first child appended' => ['appendInnerBlocks', 0];
        yield 'last child appended' => ['appendInnerBlocks', 1];
        yield 'first child prepended' => ['prependInnerBlocks', 0];
        yield 'last child prepended' => ['prependInnerBlocks', 1];
    }

    /**
     * @param 'appendInnerBlocks'|'prependInnerBlocks' $method
     * @param list<string|null> $content
     * @param Closure(BlockNode, BlockNode): list<array<string, mixed>|BlockNode> $blocks
     */
    #[DataProvider('everyChildHeldProvider')]
    public function testBlocksHoldingEveryChildAreTheNewListAsWithSetInnerBlocks(string $method, array $content, Closure $blocks): void
    {
        $build = static fn (): BlockNode => new BlockNode('core/group', [], [new BlockNode('core/a'), new BlockNode('core/b')], $content);

        $set = $build();
        $set->setInnerBlocks($blocks(...$set->getInnerBlocks()));

        $node = $build();
        $node->{$method}($blocks(...$node->getInnerBlocks()));

        $this->assertSame($set->getInnerContent(), $node->getInnerContent());
        $this->assertSame((string) $set, (string) $node);
        $this->assertSame($this->names($set), $this->names($node));
        foreach ($node->getInnerBlocks() as $child) {
            $this->assertSame($node, $child->getParent());
        }
    }

    /**
     * @return \Iterator<string, array{string, list<string|null>, Closure(BlockNode, BlockNode): list<array<string, mixed>|BlockNode>}>
     */
    public static function everyChildHeldProvider(): \Iterator
    {
        $contents = [
            'markup between' => ['<div>', null, '<hr/>', null, '</div>'],
            'newline between' => ['<div>', null, "\n", null, '</div>'],
        ];
        $lists = [
            'one nested' => static fn (BlockNode $a, BlockNode $b): array => [['blockName' => 'core/quote', 'innerBlocks' => [$a]], $b],
            'both nested' => static fn (BlockNode $a, BlockNode $b): array => [['blockName' => 'core/quote', 'innerBlocks' => [$b, $a]]],
            'one nested and a new block' => static fn (BlockNode $a, BlockNode $b): array => [$b, ['blockName' => 'core/quote', 'innerBlocks' => [$a]], new BlockNode('core/c')],
        ];
        foreach (['appendInnerBlocks', 'prependInnerBlocks'] as $method) {
            foreach ($contents as $contentName => $content) {
                foreach ($lists as $listName => $list) {
                    yield \sprintf('%s, %s, %s', $method, $contentName, $listName) => [$method, $content, $list];
                }
            }
        }
    }

    public function testAppendingBlocksHoldingEveryChildKeepsTheMarkupBetweenThem(): void
    {
        $content = ['<div>', null, '<hr/>', null, '</div>'];
        $group = new BlockNode('core/group', [], [new BlockNode('core/a'), new BlockNode('core/b')], $content);
        [$a, $b] = $group->getInnerBlocks();

        $group->appendInnerBlocks([['blockName' => 'core/quote', 'innerBlocks' => [$a]], $b]);

        $this->assertSame($content, $group->getInnerContent());
        $this->assertSame([$a], $group->getInnerBlocks()[0]->getInnerBlocks());
        $this->assertSame($b, $group->getInnerBlocks()[1]);
    }

    public function testAppendingChildrenOneByOneStaysLinear(): void
    {
        self::assertStaysLinear(static function (int $count): float {
            $group = new BlockNode('core/group', [], [], ['<div class="wp-block-group"></div>']);
            $nodes = \array_map(static fn (): BlockNode => new BlockNode('core/a'), \range(1, $count));

            $start = self::cpuTime();
            foreach ($nodes as $node) {
                $group->appendInnerBlock($node);
            }
            $elapsed = self::cpuTime() - $start;

            self::assertSame($nodes, $group->getInnerBlocks());
            self::assertCount($count, \array_keys($group->getInnerContent(), null, true));
            self::assertSame('</div>', $group->getInnerContent()[2 * $count]);

            return $elapsed;
        });
    }

    public function testRemovingChildrenFromTheLastOneDownStaysLinear(): void
    {
        self::assertStaysLinear(function (int $count): float {
            $group = $this->wideGroup($count);
            $first = $group->getInnerBlocks()[0];

            $start = self::cpuTime();
            for ($index = $count - 1; $index >= 1; $index--) {
                $group->removeInnerBlockAt($index);
            }
            $elapsed = self::cpuTime() - $start;

            $this->assertSame([$first], $group->getInnerBlocks());
            $this->assertCount(1, \array_keys($group->getInnerContent(), null, true));

            return $elapsed;
        });
    }

    public function testRemovingChildrenByIdentityFromTheLastOneDownStaysLinear(): void
    {
        self::assertStaysLinear(function (int $count): float {
            $group = $this->wideGroup($count);
            $children = $group->getInnerBlocks();

            $start = self::cpuTime();
            for ($index = $count - 1; $index >= 1; $index--) {
                $group->removeInnerBlock($children[$index]);
            }
            $elapsed = self::cpuTime() - $start;

            $this->assertSame([$children[0]], $group->getInnerBlocks());
            $this->assertCount(1, \array_keys($group->getInnerContent(), null, true));

            return $elapsed;
        });
    }

    public function testMovingChildrenOneByOneFromTheLastOneDownStaysLinear(): void
    {
        self::assertStaysLinear(function (int $count): float {
            $from = $this->wideGroup($count);
            $children = $from->getInnerBlocks();
            $to = new BlockNode('core/group', [], [], ['<div></div>']);

            $start = self::cpuTime();
            for ($index = $count - 1; $index >= 0; $index--) {
                $to->appendInnerBlock($children[$index]);
            }
            $elapsed = self::cpuTime() - $start;

            $this->assertSame([], $from->getInnerBlocks());
            $this->assertSame(\array_reverse($children), $to->getInnerBlocks());

            return $elapsed;
        });
    }

    public function testMovingManyChildrenToAnotherParentStaysLinear(): void
    {
        self::assertStaysLinear(function (int $count): float {
            $from = $this->wideGroup($count);
            $to = new BlockNode('core/group', [], [], ['<div></div>']);

            $start = self::cpuTime();
            $to->setInnerBlocks($from->getInnerBlocks());
            $elapsed = self::cpuTime() - $start;

            $this->assertSame([], $from->getInnerBlocks());
            $this->assertCount($count, $to->getInnerBlocks());

            return $elapsed;
        });
    }

    private function wideGroup(int $children): BlockNode
    {
        return BlockNode::create([
            'blockName' => 'core/group',
            'innerBlocks' => \array_fill(0, $children, ['blockName' => 'core/paragraph', 'innerContent' => ['<p>x</p>']]),
            'innerContent' => ['<div class="wp-block-group">', '</div>'],
        ]);
    }

    public function testSerializationMatchesWordPressOnEveryBlockOfTheFixture(): void
    {
        $check = function (array $parsedBlock) use (&$check): void {
            $this->assertSame(\serialize_block($parsedBlock), (string) BlockNode::create($parsedBlock));
            \array_map($check, $parsedBlock['innerBlocks']);
        };

        \array_map($check, \parse_blocks(self::fixture('demo.html')));
    }

    /**
     * @param array<string, mixed> $parsedBlock
     */
    #[DataProvider('serializationEdgeCaseProvider')]
    public function testSerializationMatchesWordPressOnEdgeCases(array $parsedBlock): void
    {
        $this->assertSame(\serialize_block($parsedBlock), (string) BlockNode::create($parsedBlock));
    }

    /**
     * @return \Iterator<string, array{array<string, mixed>}>
     */
    public static function serializationEdgeCaseProvider(): \Iterator
    {
        $block = static fn (?string $name, array $attrs, array $innerContent): array => [
            'blockName' => $name,
            'attrs' => $attrs,
            'innerBlocks' => [],
            'innerHTML' => \implode('', $innerContent),
            'innerContent' => $innerContent,
        ];

        yield 'void block' => [$block('core/separator', [], [])];
        yield 'void block with attributes' => [$block('core/spacer', ['height' => '10px'], [])];
        yield 'content "0" is void' => [$block('core/paragraph', ['a' => 1], ['0'])];
        yield 'third-party namespace' => [$block('my_plugin/my_block', [], ['<p>x</p>'])];
        yield 'characters WordPress escapes' => [$block('core/html', ['content' => '<b>--&"\\'], ['<b>x</b>'])];
        yield 'freeform' => [$block(null, [], ["\n\n"])];
    }

    // ------------------------------------------------------------------
    //  Fixtures
    // ------------------------------------------------------------------

    // ------------------------------------------------------------------
    //  Wrapped content
    // ------------------------------------------------------------------

    public function testTheFirstChildOfContentWrappedInTwoElementsLandsInsideBoth(): void
    {
        $group = new BlockNode('core/group');
        $group->wrapInnerContent('<div class="wp-block-group"><div class="wp-block-group__inner-container">', '</div></div>');

        $group->appendInnerBlock(new BlockNode('core/paragraph', [], [], ['<p>x</p>']));

        $this->assertSame(
            ['<div class="wp-block-group"><div class="wp-block-group__inner-container">', null, '</div></div>'],
            $group->getInnerContent(),
        );
        $this->assertSame(
            '<!-- wp:group --><div class="wp-block-group"><div class="wp-block-group__inner-container"><!-- wp:paragraph --><p>x</p><!-- /wp:paragraph --></div></div><!-- /wp:group -->',
            (string) $group,
        );
    }

    public function testSetInnerBlocksOnContentWrappedInTwoElementsLandsInsideBoth(): void
    {
        $group = new BlockNode('core/group');
        $group->wrapInnerContent('<div class="a"><div class="b">', '</div></div>');

        $group->setInnerBlocks([new BlockNode('core/a'), new BlockNode('core/b')]);

        $this->assertSame(['<div class="a"><div class="b">', null, "\n\n", null, '</div></div>'], $group->getInnerContent());
    }

    public function testWrappingTheContentOfAChildlessNodeTwiceKeepsWhereItsChildrenGo(): void
    {
        $group = new BlockNode('core/group');
        $group->wrapInnerContent('<div class="inner">', '</div>')->wrapInnerContent('<section class="outer">', '</section>');

        $group->appendInnerBlock(new BlockNode('core/a'));

        $this->assertSame(['<section class="outer"><div class="inner">', null, '</div></section>'], $group->getInnerContent());
    }

    public function testWrappingContentThatHasChildrenKeepsTheirPlaceholders(): void
    {
        $group = new BlockNode('core/group', [], [new BlockNode('core/a'), new BlockNode('core/b')]);

        $group->wrapInnerContent('<div class="a"><div class="b">', '</div></div>');

        $this->assertSame(['<div class="a"><div class="b">', null, "\n\n", null, '</div></div>'], $group->getInnerContent());
    }

    // ------------------------------------------------------------------
    //  A block appears once
    // ------------------------------------------------------------------

    public function testAReplacedChildCannotComeBackBothAsItselfAndInsideAWrapper(): void
    {
        $child = new BlockNode('core/paragraph');
        $group = new BlockNode('core/group', [], [$child]);
        $wrapper = $this->wrapperLeftByAHook($group, $child, 'core/column');

        try {
            $group->replaceInnerBlockAt(0, $wrapper, $child);
            $this->fail('The child was accepted twice.');
        } catch (LogicException $exception) {
            $this->assertStringContainsString('list or hold it 2 times', $exception->getMessage());
        }

        $this->assertSame([$child], $group->getInnerBlocks());
        $this->assertSame($group, $child->getParent());
        $this->assertSame([null], $group->getInnerContent());
    }

    public function testAReplacedChildCannotComeBackInsideTwoWrappers(): void
    {
        $child = new BlockNode('core/paragraph');
        $group = new BlockNode('core/group', [], [$child]);
        $first = $this->wrapperLeftByAHook($group, $child, 'core/a');
        $second = $this->wrapperLeftByAHook($group, $child, 'core/b');

        try {
            $group->applyReplacements([0 => [$first, $second]]);
            $this->fail('The child was accepted twice.');
        } catch (LogicException $exception) {
            $this->assertStringContainsString('list or hold it 2 times', $exception->getMessage());
        }

        $this->assertSame([$child], $group->getInnerBlocks());
        $this->assertSame($group, $child->getParent());
    }

    public function testAReplacedChildComesBackInsideOneWrapper(): void
    {
        $child = new BlockNode('core/paragraph');
        $group = new BlockNode('core/group', [], [$child]);
        $wrapper = $this->wrapperLeftByAHook($group, $child, 'core/column');

        $group->replaceInnerBlockAt(0, new BlockNode('core/before'), $wrapper);

        $this->assertSame(['core/before', 'core/column'], $this->names($group));
        $this->assertSame($wrapper, $child->getParent());
        $this->assertSame($group, $wrapper->getParent());
    }

    // ------------------------------------------------------------------
    //  Parsed arrays are checked before anything moves
    // ------------------------------------------------------------------

    public function testARefusedParsedArrayLeavesTheNodeNestedBeforeItInPlace(): void
    {
        $paragraph = new BlockNode('core/paragraph');
        $home = new BlockNode('core/group', [], [$paragraph]);

        try {
            BlockNode::create([
                'blockName' => 'core/columns',
                'innerBlocks' => [
                    [
                        'blockName' => 'core/column',
                        'innerBlocks' => [$paragraph],
                    ],
                    [
                        'blockName' => 'Not Valid',
                    ],
                ],
            ]);
            $this->fail('The invalid name was accepted.');
        } catch (InvalidArgumentException $exception) {
            $this->assertStringContainsString('Invalid block name "Not Valid"', $exception->getMessage());
        }

        $this->assertSame($home, $paragraph->getParent());
        $this->assertSame([$paragraph], $home->getInnerBlocks());
    }

    public function testARefusedRootInAParsedArrayLeavesTheNodeNestedBeforeItInPlace(): void
    {
        $paragraph = new BlockNode('core/paragraph');
        $home = new BlockNode('core/group', [], [$paragraph]);

        try {
            new BlockNode('core/columns', [], [
                [
                    'blockName' => 'core/column',
                    'innerBlocks' => [$paragraph],
                ],
                [
                    'blockName' => BlockNode::ROOT_BLOCK_NAME,
                ],
            ]);
            $this->fail('The root name was accepted.');
        } catch (InvalidArgumentException $exception) {
            $this->assertStringContainsString('is not a block name', $exception->getMessage());
        }

        $this->assertSame($home, $paragraph->getParent());
        $this->assertSame([$paragraph], $home->getInnerBlocks());
    }

    /**
     * @param array<string, mixed> $parsedBlock
     */
    #[DataProvider('misshapenBlockProvider')]
    public function testAMisshapenParsedBlockIsRejectedBeforeAnythingMoves(array $parsedBlock, string $message): void
    {
        $paragraph = new BlockNode('core/paragraph');
        $home = new BlockNode('core/group', [], [$paragraph]);
        $target = new BlockNode('core/columns');
        $blocks = [
            [
                'blockName' => 'core/column',
                'innerBlocks' => [$paragraph],
            ],
            $parsedBlock,
        ];

        try {
            /** @phpstan-ignore argument.type */
            $target->appendInnerBlocks($blocks);
            $this->fail('The misshapen block was accepted.');
        } catch (InvalidArgumentException $exception) {
            $this->assertStringContainsString($message, $exception->getMessage());
        }

        $this->assertSame($home, $paragraph->getParent());
        $this->assertSame([], $target->getInnerBlocks());

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($message);

        BlockNode::create($parsedBlock);
    }

    /**
     * @return \Iterator<string, array{array<string, mixed>, string}>
     */
    public static function misshapenBlockProvider(): \Iterator
    {
        yield 'name' => [[
            'blockName' => 12,
        ], '"blockName" must be a string or null, int given',];
        yield 'missing name' => [[
            'name' => 'core/image',
            'attrs' => ['id' => 1],
        ], 'the "blockName" key is missing',];
        yield 'nested block with a missing name' => [[
            'blockName' => 'core/a',
            'innerBlocks' => [['attrs' => ['id' => 1]]],
        ], 'the "blockName" key is missing',];
        yield 'attributes' => [[
            'blockName' => 'core/a',
            'attrs' => 'oops',
        ], '"attrs" must be an array, string given',];
        yield 'inner blocks' => [[
            'blockName' => 'core/a',
            'innerBlocks' => 'oops',
        ], '"innerBlocks" must be an array, string given',];
        yield 'inner content' => [[
            'blockName' => 'core/a',
            'innerContent' => '<p>x</p>',
        ], '"innerContent" must be an array, string given',];
        yield 'inner HTML' => [[
            'blockName' => 'core/a',
            'innerHTML' => ['<p>x</p>'],
        ], '"innerHTML" must be a string, array given',];
        yield 'nested entry that is not a block' => [[
            'blockName' => 'core/a',
            'innerBlocks' => ['oops'],
        ], 'A block must be a BlockNode or a parse_blocks() array, string given',];
    }

    public function testAParsedBlockWithoutANameKeyIsRejectedByEveryBuilder(): void
    {
        $parsedBlock = ['attrs' => ['id' => 1], 'innerHTML' => '<p>x</p>'];
        $builders = [
            'constructor' => static fn (): BlockNode => new BlockNode('core/group', [], [$parsedBlock]),
            'root' => static fn (): BlockNode => BlockNode::createRoot([$parsedBlock]),
            'setInnerBlocks' => static fn (): BlockNode => (new BlockNode('core/group'))->setInnerBlocks([$parsedBlock]),
            'prependInnerBlocks' => static fn (): BlockNode => (new BlockNode('core/group'))->prependInnerBlocks([$parsedBlock]),
        ];

        foreach ($builders as $builder => $build) {
            try {
                $build();
                $this->fail(\sprintf('The block without a name key was accepted by %s.', $builder));
            } catch (InvalidArgumentException $exception) {
                $this->assertStringContainsString('the "blockName" key is missing', $exception->getMessage());
                $this->assertStringContainsString('null for freeform content', $exception->getMessage());
            }
        }

        $this->assertTrue(BlockNode::create(['blockName' => null, 'innerHTML' => '<p>x</p>'])->isFreeform());
    }

    public function testNullKeysOfAParsedBlockAreTakenAsMissing(): void
    {
        $node = BlockNode::create([
            'blockName' => 'core/a',
            'attrs' => null,
            'innerBlocks' => null,
            'innerContent' => null,
            'innerHTML' => null,
        ]);

        $this->assertSame('<!-- wp:a /-->', (string) $node);
    }

    public function testAttributesTheParserCouldNotReadAreAnEmptyArray(): void
    {
        $markup = '<!-- wp:paragraph {"a":} --><p>x</p><!-- /wp:paragraph -->';
        $parsed = \parse_blocks($markup);
        $this->assertNull($parsed[0]['attrs']);

        $root = BlockNode::createRoot($markup);
        $node = $root->getInnerBlocks()[0];

        $this->assertSame([], $node->getAttributes());
        $this->assertSame([], $node->toArray()['attrs']);
        $this->assertSame(\serialize_blocks($parsed), (string) $root);
    }

    public function testAttributesTheParserReadAsAListKeepTheirNumericKeys(): void
    {
        $markup = '<!-- wp:paragraph {"0":"a","1":"b"} --><p>x</p><!-- /wp:paragraph -->';

        $root = BlockNode::createRoot($markup);

        $this->assertSame(['a', 'b'], $root->getInnerBlocks()[0]->getAttributes());
        $this->assertSame($markup, (string) $root);
    }

    public function testBlocksNestedDeeperThanTheLimitAreRefused(): void
    {
        $nest = static fn (int $depth): string => \str_repeat('<!-- wp:group -->', $depth) . 'x' . \str_repeat('<!-- /wp:group -->', $depth);

        $this->assertSame($nest(BlockNode::MAX_DEPTH), (string) BlockNode::createRoot($nest(BlockNode::MAX_DEPTH)));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Blocks are nested more than 1000 levels deep.');

        BlockNode::createRoot($nest(BlockNode::MAX_DEPTH + 1));
    }

    /**
     * @param Closure(int): BlockNode $build Builds a node holding that many levels of blocks, a root not counting as one.
     */
    #[DataProvider('depthEntryPointProvider')]
    public function testEveryEntryPointAcceptsBlocksAsDeepAsTheLimitAndNoDeeper(Closure $build): void
    {
        $node = $build(BlockNode::MAX_DEPTH);

        $levels = $node->isRoot() ? 0 : 1;
        for ($bottom = $node; $bottom->getInnerBlocks() !== []; $bottom = $bottom->getInnerBlocks()[0]) {
            $levels++;
        }
        $this->assertSame(BlockNode::MAX_DEPTH, $levels);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Blocks are nested more than 1000 levels deep.');

        $build(BlockNode::MAX_DEPTH + 1);
    }

    /**
     * @return \Iterator<string, array{Closure(int): BlockNode}>
     */
    public static function depthEntryPointProvider(): \Iterator
    {
        $markup = static fn (int $levels): string => \str_repeat('<!-- wp:group -->', $levels) . 'x' . \str_repeat('<!-- /wp:group -->', $levels);
        $parsed = static function (int $levels): array {
            $block = ['blockName' => 'core/group', 'innerContent' => ['x']];
            for ($level = 1; $level < $levels; $level++) {
                $block = ['blockName' => 'core/group', 'innerBlocks' => [$block], 'innerContent' => [null]];
            }

            return $block;
        };

        yield 'create()' => [static fn (int $levels): BlockNode => BlockNode::create($parsed($levels))];
        yield 'createFromString()' => [static fn (int $levels): BlockNode => BlockNode::createFromString($markup($levels))];
        yield 'createRoot() from markup' => [static fn (int $levels): BlockNode => BlockNode::createRoot($markup($levels))];
        yield 'createRoot() from a list' => [static fn (int $levels): BlockNode => BlockNode::createRoot([$parsed($levels)])];
        yield 'constructor' => [static fn (int $levels): BlockNode => new BlockNode('core/group', [], [$parsed($levels - 1)])];
        // A mutator counts from the arrays of its list, as create() does from its array.
        yield 'appendInnerBlocks(), the appended block' => [static fn (int $levels): BlockNode => (new BlockNode('core/group'))->appendInnerBlocks([$parsed($levels)])->getInnerBlocks()[0]];
    }

    // ------------------------------------------------------------------
    //  Moving every child of a node onto itself
    // ------------------------------------------------------------------

    public function testMovingTheOnlyChildOntoItselfKeepsItsPlaceInTheContent(): void
    {
        $child = new BlockNode('core/a');
        $group = new BlockNode('core/group', [], [$child], [null, '<p>x</p>']);

        $group->prependInnerBlock($child);
        $this->assertSame([null, '<p>x</p>'], $group->getInnerContent());

        $group->appendInnerBlock($child);
        $this->assertSame([null, '<p>x</p>'], $group->getInnerContent());
        $this->assertSame([$child], $group->getInnerBlocks());
        $this->assertSame($group, $child->getParent());
    }

    public function testReorderingEveryChildKeepsTheMarkupBetweenThem(): void
    {
        $a = new BlockNode('core/a');
        $b = new BlockNode('core/b');
        $group = new BlockNode('core/group', [], [$a, $b], ['<div>', null, '<hr>', null, '</div>']);

        $group->insertInnerBlockAt(0, $b, $a);

        $this->assertSame(['<div>', null, '<hr>', null, '</div>'], $group->getInnerContent());
        $this->assertSame(['core/b', 'core/a'], $this->names($group));
    }

    public function testInsertingEveryChildAmongNewOnesGivesWhatSetInnerBlocksGives(): void
    {
        $build = (static fn (): BlockNode => new BlockNode('core/group', [], [new BlockNode('core/a'), new BlockNode('core/b')], ['<div>', null, '<hr>', null, '</div>']));

        $inserted = $build();
        [$a, $b] = $inserted->getInnerBlocks();
        $inserted->insertInnerBlockAt(1, $b, new BlockNode('core/new'), $a);

        $set = $build();
        [$a, $b] = $set->getInnerBlocks();
        $set->setInnerBlocks([$b, new BlockNode('core/new'), $a]);

        $this->assertSame($set->getInnerContent(), $inserted->getInnerContent());
        $this->assertSame(['core/b', 'core/new', 'core/a'], $this->names($inserted));
    }

    // ------------------------------------------------------------------
    //  Freeform nodes
    // ------------------------------------------------------------------

    #[DataProvider('freeformParentProvider')]
    public function testAFreeformNodeCannotHoldBlocks(Closure $attempt): void
    {
        $child = new BlockNode('core/paragraph');
        $home = new BlockNode('core/group', [], [$child]);

        try {
            $attempt(new BlockNode(null, [], [], ["\n\n"]), $child);
            $this->fail('The freeform node took a block.');
        } catch (LogicException $exception) {
            $this->assertStringContainsString('Cannot add inner blocks to a freeform node', $exception->getMessage());
        }

        $this->assertSame($home, $child->getParent());
        $this->assertSame([$child], $home->getInnerBlocks());
    }

    /**
     * @return \Iterator<string, array{Closure(BlockNode, BlockNode): mixed}>
     */
    public static function freeformParentProvider(): \Iterator
    {
        yield 'append' => [static fn (BlockNode $freeform, BlockNode $child): BlockNode => $freeform->appendInnerBlock($child)];
        yield 'append a list' => [static fn (BlockNode $freeform, BlockNode $child): BlockNode => $freeform->appendInnerBlocks([$child])];
        yield 'prepend' => [static fn (BlockNode $freeform, BlockNode $child): BlockNode => $freeform->prependInnerBlock($child)];
        yield 'prepend a list' => [static fn (BlockNode $freeform, BlockNode $child): BlockNode => $freeform->prependInnerBlocks([[
            'blockName' => 'core/a',
        ],]),];
        yield 'insert' => [static fn (BlockNode $freeform, BlockNode $child): BlockNode => $freeform->insertInnerBlockAt(0, $child)];
        yield 'set' => [static fn (BlockNode $freeform, BlockNode $child): BlockNode => $freeform->setInnerBlocks([$child])];
        yield 'constructor' => [static fn (BlockNode $freeform, BlockNode $child): BlockNode => new BlockNode(null, [], [$child])];
        yield 'parsed array' => [static fn (BlockNode $freeform, BlockNode $child): BlockNode => BlockNode::create([
            'blockName' => null,
            'innerBlocks' => [$child],
        ]),];
        yield 'nested parsed array' => [static fn (BlockNode $freeform, BlockNode $child): BlockNode => new BlockNode('core/group', [], [[
            'blockName' => null,
            'innerBlocks' => [[
                'blockName' => 'core/a',
            ],],
        ],]),];
        yield 'nested parsed array holding a node' => [static fn (BlockNode $freeform, BlockNode $child): BlockNode => new BlockNode('core/group', [], [[
            'blockName' => null,
            'innerBlocks' => [$child],
        ],]),];
    }

    public function testAFreeformNodeAcceptsAnEmptyListOfBlocks(): void
    {
        $freeform = new BlockNode(null, [], [], ["\n\n"]);

        $freeform->setInnerBlocks([])->appendInnerBlocks([])->prependInnerBlocks([])->insertInnerBlockAt(0);

        $this->assertSame("\n\n", (string) $freeform);
    }

    // ------------------------------------------------------------------
    //  Serialized nodes
    // ------------------------------------------------------------------

    public function testASerializedChildDoesNotTakeItsDocumentAlong(): void
    {
        $root = BlockNode::createRoot(\str_repeat('<!-- wp:group --><div><!-- wp:paragraph --><p>x</p><!-- /wp:paragraph --></div><!-- /wp:group -->', 20));
        $child = $root->getInnerBlocks()[0];

        $copy = \unserialize(\serialize($child));

        $this->assertInstanceOf(BlockNode::class, $copy);
        $this->assertNull($copy->getParent());
        $this->assertSame((string) $child, (string) $copy);
        $this->assertSame($copy, $copy->getInnerBlocks()[0]->getParent());
        $this->assertLessThan(\strlen(\serialize($root)) / 10, \strlen(\serialize($child)));
        $this->assertSame($root, $child->getParent());
    }

    public function testASerializedTreeComesBackWithItsParents(): void
    {
        $root = BlockNode::createRoot('<!-- wp:group --><div><!-- wp:paragraph --><p>x</p><!-- /wp:paragraph --></div><!-- /wp:group -->');

        $copy = \unserialize(\serialize($root));

        $this->assertInstanceOf(BlockNode::class, $copy);
        $this->assertTrue($copy->isRoot());
        $group = $copy->getInnerBlocks()[0];
        $this->assertSame($copy, $group->getParent());
        $this->assertSame($group, $group->getInnerBlocks()[0]->getParent());
        $this->assertSame(1, $group->getInnerBlocks()[0]->getDepth());
        $this->assertSame((string) $root, (string) $copy);
    }

    /**
     * @param Closure(): BlockNode $tampered
     */
    #[DataProvider('referencingPayloadProvider')]
    public function testUnserializeRejectsAPayloadThatListsANodeInTwoPlaces(Closure $tampered, string $message): void
    {
        $payload = \serialize($tampered());

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($message);

        \unserialize($payload);
    }

    /**
     * Trees no mutator builds, written into the nodes the way a forged payload would describe them.
     *
     * @return \Iterator<string, array{Closure(): BlockNode, string}>
     */
    public static function referencingPayloadProvider(): \Iterator
    {
        $list = static function (BlockNode $parent, BlockNode ...$children): void {
            (new \ReflectionProperty(BlockNode::class, 'innerBlocks'))->setValue($parent, $children);
            (new \ReflectionProperty(BlockNode::class, 'innerContent'))->setValue($parent, \array_fill(0, \count($children), null));
        };

        yield 'node under two parents' => [static function () use ($list): BlockNode {
            $shared = new BlockNode('core/paragraph', [], [], ['<p>x</p>']);
            $first = new BlockNode('core/group', [], [$shared]);
            $second = new BlockNode('core/group');
            $list($second, $shared);

            $top = new BlockNode('core/group');
            $list($top, $first, $second);

            return $top;
        }, 'lists the same node in two places',];
        yield 'node twice in one list' => [static function () use ($list): BlockNode {
            $shared = new BlockNode('core/paragraph', [], [], ['<p>x</p>']);
            $top = new BlockNode('core/group');
            $list($top, $shared, $shared);

            return $top;
        }, 'lists the same node in two places',];
        yield 'node under itself' => [static function () use ($list): BlockNode {
            $node = new BlockNode('core/group');
            $list($node, $node);

            return $node;
        }, 'lists the same node in two places',];
        yield 'node under its grandchild' => [static function () use ($list): BlockNode {
            $grandchild = new BlockNode('core/column');
            $top = new BlockNode('core/group', [], [new BlockNode('core/columns', [], [$grandchild])]);
            $list($grandchild, $top);

            return $top;
        }, 'lists it inside its own subtree',];
    }

    public function testUnserializeKeepsNoChunkAsAReference(): void
    {
        $payload = \serialize(new BlockNode('core/paragraph', ['x' => 'A'], [], ['B', 'C']));
        // R:4 is the value of the attribute: both chunks are forged as PHP references to it.
        $forged = \str_replace(['i:0;s:1:"B";', 'i:1;s:1:"C";'], ['i:0;R:4;', 'i:1;R:4;'], $payload);
        $this->assertNotSame($payload, $forged);

        $node = \unserialize($forged);
        $this->assertInstanceOf(BlockNode::class, $node);
        $this->assertSame(['A', 'A'], $node->getInnerContent());

        $node->setAttribute('x', '<b>set as an attribute</b>');

        $this->assertSame(['A', 'A'], $node->getInnerContent());

        $node->wrapInnerContent('[', ']');

        $this->assertSame(['[A', 'A]'], $node->getInnerContent());
        $this->assertSame('<b>set as an attribute</b>', $node->getAttribute('x'));
    }

    /**
     * @param array<string, mixed> $payload
     */
    #[DataProvider('invalidPayloadProvider')]
    public function testUnserializeRejectsAPayloadThatIsNotANode(array $payload, string $message): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($message);

        (new BlockNode('core/group'))->__unserialize($payload);
    }

    /**
     * @return \Iterator<string, array{array<string, mixed>, string}>
     */
    public static function invalidPayloadProvider(): \Iterator
    {
        $payload = static fn (array $overrides, string $message): array => [$overrides + [
            'blockName' => 'core/group',
            'attrs' => [],
            'innerBlocks' => [],
            'innerContent' => [],
        ], $message,];

        yield 'name of another type' => $payload([
            'blockName' => 12,
        ], 'the payload does not describe one');
        yield 'name that would not serialize' => $payload([
            'blockName' => 'Not Valid',
        ], 'Invalid block name "Not Valid"');
        yield 'attributes of another type' => $payload([
            'attrs' => 'oops',
        ], 'the payload does not describe one');
        yield 'inner blocks of another type' => $payload([
            'innerBlocks' => 'oops',
        ], 'the payload does not describe one');
        yield 'inner block that is not a node' => $payload([
            'innerBlocks' => ['oops'],
            'innerContent' => [null],
        ], 'its inner blocks must be block nodes, none of them a root');
        yield 'inner block that is a root' => $payload([
            'innerBlocks' => [BlockNode::createRoot('')],
            'innerContent' => [null],
        ], 'its inner blocks must be block nodes, none of them a root');
        yield 'chunk of another type' => $payload([
            'innerContent' => [12],
        ], 'innerContent must hold HTML strings and null placeholders, found int at position 0');
        yield 'placeholder without a block' => $payload([
            'innerContent' => [null],
        ], 'its content does not hold one placeholder per inner block');
        yield 'block without a placeholder' => $payload([
            'innerBlocks' => [new BlockNode('core/a')],
        ], 'its content does not hold one placeholder per inner block');
        yield 'freeform node with a block' => $payload([
            'blockName' => null,
            'innerBlocks' => [new BlockNode('core/a')],
            'innerContent' => [null],
        ], 'the payload does not describe one');
    }

    /**
     * A wrapper as a visitor builds it around a child of a node being visited: the child stays
     * listed in its parent, which the lock held then keeps as it is.
     */
    private function wrapperLeftByAHook(BlockNode $parent, BlockNode $child, string $blockName): BlockNode
    {
        $parent->lockChildren();
        try {
            return BlockNode::wrap($child, $blockName);
        } finally {
            $parent->unlockChildren();
        }
    }

    /**
     * A parsed group with two paragraphs, in the exact shape WordPress produces.
     */
    private function group(): BlockNode
    {
        return BlockNode::createFromString(<<<'HTML'
<!-- wp:group -->
<div class="wp-block-group"><!-- wp:paragraph -->
<p>A</p>
<!-- /wp:paragraph -->

<!-- wp:paragraph -->
<p>B</p>
<!-- /wp:paragraph --></div>
<!-- /wp:group -->
HTML);
    }

    /**
     * @return list<string|null>
     */
    private function names(BlockNode $node): array
    {
        return \array_map(static fn (BlockNode $block): ?string => $block->getBlockName(), $node->getInnerBlocks());
    }
}
