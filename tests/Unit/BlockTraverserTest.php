<?php

declare(strict_types=1);

namespace n5s\BlockVisitor\Tests\Unit;

use Closure;
use n5s\BlockVisitor\BlockNode;
use n5s\BlockVisitor\BlockTraverser;
use n5s\BlockVisitor\Exception\InvalidArgumentException;
use n5s\BlockVisitor\Exception\LogicException;
use n5s\BlockVisitor\Tests\Support\RecordingVisitor;
use n5s\BlockVisitor\Tests\TestCase;
use n5s\BlockVisitor\Visitor\AbstractBlockVisitor;
use n5s\BlockVisitor\Visitor\Traversal;
use PHPUnit\Framework\Assert;
use PHPUnit\Framework\Attributes\DataProvider;

final class BlockTraverserTest extends TestCase
{
    private const string GROUP = <<<'HTML'
<!-- wp:group -->
<div class="wp-block-group"><!-- wp:paragraph -->
<p>A</p>
<!-- /wp:paragraph -->

<!-- wp:paragraph -->
<p>B</p>
<!-- /wp:paragraph --></div>
<!-- /wp:group -->
HTML;

    private const string HEADING = <<<'HTML'
<!-- wp:heading -->
<h2>H</h2>
<!-- /wp:heading -->
HTML;

    private const string TWO_TOP_LEVEL = self::GROUP . "\n\n" . self::HEADING;

    private const string NESTED = <<<'HTML'
<!-- wp:group --><div class="wp-block-group"><!-- wp:columns --><div class="wp-block-columns"><!-- wp:column --><div class="wp-block-column"><!-- wp:paragraph --><p>P</p><!-- /wp:paragraph --></div><!-- /wp:column --></div><!-- /wp:columns --></div><!-- /wp:group -->
HTML;

    private const string PENDING_AT_EVERY_LEVEL = <<<'HTML'
<!-- wp:heading --><h2>H</h2><!-- /wp:heading --><!-- wp:group --><div class="wp-block-group"><!-- wp:paragraph --><p>A</p><!-- /wp:paragraph --><!-- wp:columns --><div class="wp-block-columns"><!-- wp:column --><div class="wp-block-column">1</div><!-- /wp:column --><!-- wp:column --><div class="wp-block-column">2</div><!-- /wp:column --></div><!-- /wp:columns --><!-- wp:paragraph --><p>B</p><!-- /wp:paragraph --></div><!-- /wp:group --><!-- wp:quote --><blockquote>Q</blockquote><!-- /wp:quote -->
HTML;

    // ------------------------------------------------------------------
    //  Construction
    // ------------------------------------------------------------------

    public function testHasNoVisitorByDefault(): void
    {
        $traverser = new BlockTraverser();

        $this->assertSame([], $traverser->getVisitors());
    }

    public function testSortsVisitorsByPriorityThenRegistrationOrder(): void
    {
        $low = $this->prioritized(-10);
        $plainA = new class extends AbstractBlockVisitor {
        };
        $zero = $this->prioritized(0);
        $plainB = new class extends AbstractBlockVisitor {
        };
        $high = $this->prioritized(10);

        $traverser = new BlockTraverser($low, $plainA, $zero, $plainB, $high);

        $this->assertSame([$high, $plainA, $zero, $plainB, $low], $traverser->getVisitors());
    }

    public function testAVisitorWithoutPriorityComesAfterOneOfPriorityOne(): void
    {
        $plain = new class extends AbstractBlockVisitor {
        };
        $one = $this->prioritized(1);

        $this->assertSame([$one, $plain], (new BlockTraverser($plain, $one))->getVisitors());
    }

    /**
     * Named arguments make every parameter name part of the API: a rename fails here first.
     */
    public function testADocumentAndAParentAreGivenByName(): void
    {
        $traverser = new BlockTraverser();
        $root = $traverser->traverse(document: self::GROUP);

        $this->assertSame(self::GROUP, (string) $root);
        $this->assertSame($root, $traverser->traverseChildren(parent: $root));
    }

    public function testAcceptsMarkupOrRootNode(): void
    {
        $traverser = new BlockTraverser();
        $root = BlockNode::createRoot(self::GROUP);

        $this->assertSame($root, $traverser->traverse($root));
        $this->assertTrue($traverser->traverse(self::GROUP)->isRoot());
    }

    // ------------------------------------------------------------------
    //  Visiting order and control flow
    // ------------------------------------------------------------------

    public function testVisitsDepthFirstInDocumentOrder(): void
    {
        $visitor = $this->logger();

        (new BlockTraverser($visitor))->traverse(self::GROUP);

        $this->assertSame([
            'before @root',
            'enter core/group',
            'enter core/paragraph',
            'leave core/paragraph',
            'enter core/paragraph',
            'leave core/paragraph',
            'leave core/group',
            'after @root',
        ], $visitor->log);
    }

    public function testRootNodeIsNotVisited(): void
    {
        $visitor = $this->logger();

        (new BlockTraverser($visitor))->traverse('');
        (new BlockTraverser($visitor))->traverse(BlockNode::createRoot(''));

        $this->assertSame(['before @root', 'after @root', 'before @root', 'after @root'], $visitor->log);
    }

    public function testNullDoesNothing(): void
    {
        $root = (new BlockTraverser(new class extends AbstractBlockVisitor {
        }))->traverse(self::GROUP);

        $this->assertSame(self::GROUP, (string) $root);
    }

    public function testSkipChildrenSkipsTheSubtreeButStillLeaves(): void
    {
        $visitor = $this->logger(enter: static fn (BlockNode $block): ?Traversal => $block->getBlockName() === 'core/group' ? Traversal::SkipChildren : null);

        (new BlockTraverser($visitor))->traverse(self::GROUP);

        $this->assertSame(['before @root', 'enter core/group', 'leave core/group', 'after @root'], $visitor->log);
    }

    public function testStopFromEnterEndsThePassImmediately(): void
    {
        $visitor = $this->logger(enter: static fn (BlockNode $block): ?Traversal => $block->getBlockName() === 'core/paragraph' ? Traversal::Stop : null);

        (new BlockTraverser($visitor))->traverse(self::TWO_TOP_LEVEL);

        $this->assertSame(['before @root', 'enter core/group', 'enter core/paragraph', 'after @root'], $visitor->log);
    }

    public function testStopFromLeaveEndsThePassAtEveryLevel(): void
    {
        $visitor = $this->logger(leave: static fn (BlockNode $block): ?Traversal => $block->getBlockName() === 'core/paragraph' ? Traversal::Stop : null);

        (new BlockTraverser($visitor))->traverse(self::TWO_TOP_LEVEL);

        $this->assertSame(['before @root', 'enter core/group', 'enter core/paragraph', 'leave core/paragraph', 'after @root'], $visitor->log);
    }

    public function testStopFromLeaveStillAppliesPendingReplacements(): void
    {
        $visitor = new class extends AbstractBlockVisitor {
            private int $paragraphs = 0;

            public function leave(BlockNode $block): ?Traversal
            {
                if ($block->getBlockName() !== 'core/paragraph') {
                    return null;
                }

                return ++$this->paragraphs === 1 ? Traversal::Remove : Traversal::Stop;
            }
        };

        $root = (new BlockTraverser($visitor))->traverse(self::GROUP);

        $this->assertCount(1, $root->getInnerBlocks()[0]->getInnerBlocks());
        $this->assertStringContainsString('<p>B</p>', (string) $root);
        $this->assertStringNotContainsString('<p>A</p>', (string) $root);
    }

    public function testStopIsResetBetweenVisitors(): void
    {
        $stopping = $this->logger(enter: static fn (): Traversal => Traversal::Stop);
        $counting = $this->logger();

        (new BlockTraverser($stopping, $counting))->traverse(self::GROUP);

        $this->assertSame(['before @root', 'enter core/group', 'after @root'], $stopping->log);
        $this->assertCount(8, $counting->log);
    }

    public function testEachVisitorGetsItsOwnPassAndSeesPreviousChanges(): void
    {
        $remover = new class extends AbstractBlockVisitor {
            public function leave(BlockNode $block): ?Traversal
            {
                return $block->getBlockName() === 'core/paragraph' ? Traversal::Remove : null;
            }
        };
        $counting = $this->logger();

        (new BlockTraverser($remover, $counting))->traverse(self::GROUP);

        $this->assertSame(['before @root', 'enter core/group', 'leave core/group', 'after @root'], $counting->log);
    }

    public function testPriorityDecidesThePassOrder(): void
    {
        $order = [];
        $first = $this->prioritized(10, static function () use (&$order): null {
            $order[] = 'first';

            return null;
        });
        $last = $this->prioritized(-10, static function () use (&$order): null {
            $order[] = 'last';

            return null;
        });

        (new BlockTraverser($last, $first))->traverse('<!-- wp:paragraph /-->');

        $this->assertSame(['first', 'last'], $order);
    }

    // ------------------------------------------------------------------
    //  Structural changes from leave()
    // ------------------------------------------------------------------

    public function testRemoveDropsTheNodeAndKeepsTheParentWrapper(): void
    {
        $visitor = new class extends AbstractBlockVisitor {
            public function leave(BlockNode $block): ?Traversal
            {
                return \str_contains($block->getInnerHTML(), '<p>A</p>') ? Traversal::Remove : null;
            }
        };

        $root = (new BlockTraverser($visitor))->traverse(self::GROUP);

        $this->assertSame(<<<'HTML'
<!-- wp:group -->
<div class="wp-block-group"><!-- wp:paragraph -->
<p>B</p>
<!-- /wp:paragraph --></div>
<!-- /wp:group -->
HTML
, (string) $root);
    }

    public function testRemovingEveryChildKeepsTheParentWrapper(): void
    {
        $visitor = new class extends AbstractBlockVisitor {
            public function leave(BlockNode $block): ?Traversal
            {
                return $block->getBlockName() === 'core/paragraph' ? Traversal::Remove : null;
            }
        };

        $root = (new BlockTraverser($visitor))->traverse(self::GROUP);

        $this->assertSame(<<<'HTML'
<!-- wp:group -->
<div class="wp-block-group"></div>
<!-- /wp:group -->
HTML
, (string) $root);
    }

    public function testReplacementFromLeaveIsNotVisitedAgain(): void
    {
        $visitor = $this->logger(leave: static fn (BlockNode $block): ?BlockNode => $block->getBlockName() === 'core/paragraph' ? BlockNode::createFromString(self::HEADING) : null);

        $root = (new BlockTraverser($visitor))->traverse(self::GROUP);
        $group = $root->getInnerBlocks()[0];

        $this->assertSame(['core/heading', 'core/heading'], \array_map(static fn (BlockNode $block): ?string => $block->getBlockName(), $group->getInnerBlocks()));
        $this->assertSame($group, $group->getInnerBlocks()[0]->getParent());
        $this->assertSame(1, $group->getInnerBlocks()[0]->getDepth());
        $this->assertNotContains('enter core/heading', $visitor->log);
    }

    public function testListFromLeaveExpandsTheNodeIntoSiblings(): void
    {
        $visitor = $this->logger(leave: static function (BlockNode $block): ?array {
            if (!\str_contains($block->getInnerHTML(), '<p>A</p>')) {
                return null;
            }

            return [$block, BlockNode::createFromString(self::HEADING)];
        });

        $root = (new BlockTraverser($visitor))->traverse(self::GROUP);
        $group = $root->getInnerBlocks()[0];

        $this->assertSame(<<<'HTML'
<!-- wp:group -->
<div class="wp-block-group"><!-- wp:paragraph -->
<p>A</p>
<!-- /wp:paragraph -->

<!-- wp:heading -->
<h2>H</h2>
<!-- /wp:heading -->

<!-- wp:paragraph -->
<p>B</p>
<!-- /wp:paragraph --></div>
<!-- /wp:group -->
HTML
, (string) $root);
        foreach ($group->getInnerBlocks() as $child) {
            $this->assertSame($group, $child->getParent());
            $this->assertSame(1, $child->getDepth());
        }
    }

    public function testKeyedListFromLeaveIsNormalized(): void
    {
        $visitor = $this->logger(leave: static fn (BlockNode $block): ?array => $block->getBlockName() === 'core/group' ? [4 => BlockNode::createFromString(self::HEADING)] : null);

        $root = (new BlockTraverser($visitor))->traverse(self::GROUP);

        $this->assertSame([0], \array_keys($root->getInnerBlocks()));
        $this->assertSame('core/heading', $root->getInnerBlocks()[0]->getBlockName());
    }

    public function testEmptyListFromLeaveRemovesTheNode(): void
    {
        $visitor = new class extends AbstractBlockVisitor {
            public function leave(BlockNode $block): ?array
            {
                return $block->getBlockName() === 'core/paragraph' ? [] : null;
            }
        };

        $root = (new BlockTraverser($visitor))->traverse(self::GROUP);

        $this->assertSame([], $root->getInnerBlocks()[0]->getInnerBlocks());
    }

    public function testWrapFromLeaveDoesNotLoop(): void
    {
        $visitor = new class extends AbstractBlockVisitor {
            public int $calls = 0;

            public function leave(BlockNode $block): ?BlockNode
            {
                $this->calls++;

                if ($block->getBlockName() !== 'core/paragraph') {
                    return null;
                }

                return BlockNode::wrap($block, 'core/cover', [], "\n<div class=\"cover\">", "</div>\n");
            }
        };

        $root = (new BlockTraverser($visitor))->traverse(self::GROUP);
        $cover = $root->getInnerBlocks()[0]->getInnerBlocks()[0];

        $this->assertSame(3, $visitor->calls);
        $this->assertSame('core/cover', $cover->getBlockName());
        $this->assertSame($root->getInnerBlocks()[0], $cover->getParent());
        $this->assertSame($cover, $cover->getInnerBlocks()[0]->getParent());
        $this->assertSame(2, $cover->getInnerBlocks()[0]->getDepth());
        $this->assertSame(<<<'HTML'
<!-- wp:group -->
<div class="wp-block-group"><!-- wp:cover -->
<div class="cover"><!-- wp:paragraph -->
<p>A</p>
<!-- /wp:paragraph --></div>
<!-- /wp:cover -->

<!-- wp:cover -->
<div class="cover"><!-- wp:paragraph -->
<p>B</p>
<!-- /wp:paragraph --></div>
<!-- /wp:cover --></div>
<!-- /wp:group -->
HTML
, (string) $root);
    }

    public function testTopLevelNodesCanBeReplacedToo(): void
    {
        $visitor = new class extends AbstractBlockVisitor {
            public function leave(BlockNode $block): ?Traversal
            {
                return $block->getBlockName() === 'core/group' ? Traversal::Remove : null;
            }
        };

        $root = (new BlockTraverser($visitor))->traverse(self::GROUP);

        $this->assertSame([], $root->getInnerBlocks());
        $this->assertSame('', (string) $root);
    }

    // ------------------------------------------------------------------
    //  Replacement from enter()
    // ------------------------------------------------------------------

    public function testReplacementFromEnterHasItsChildrenVisitedAndIsLeft(): void
    {
        $visitor = $this->logger(enter: static function (BlockNode $block): ?BlockNode {
            if ($block->getBlockName() !== 'core/group') {
                return null;
            }

            return BlockNode::createFromString('<!-- wp:columns --><div><!-- wp:column --><div></div><!-- /wp:column --></div><!-- /wp:columns -->');
        });

        $root = (new BlockTraverser($visitor))->traverse(self::GROUP);

        $this->assertSame([
            'before @root',
            'enter core/group',
            'enter core/column',
            'leave core/column',
            'leave core/columns',
            'after @root',
        ], $visitor->log);
        $this->assertSame('core/columns', $root->getInnerBlocks()[0]->getBlockName());
        $this->assertSame($root, $root->getInnerBlocks()[0]->getParent());
    }

    // ------------------------------------------------------------------
    //  In-place mutation of the current node
    // ------------------------------------------------------------------

    public function testChildrenAddedInEnterAreVisitedChildrenAddedInLeaveAreNot(): void
    {
        $visitor = $this->logger(
            enter: static function (BlockNode $block): null {
                if ($block->getBlockName() === 'core/group') {
                    $block->appendInnerBlock(BlockNode::createFromString('<!-- wp:list /-->'));
                }

                return null;
            },
            leave: static function (BlockNode $block): null {
                if ($block->getBlockName() === 'core/group') {
                    $block->appendInnerBlock(BlockNode::createFromString('<!-- wp:quote /-->'));
                }

                return null;
            },
        );

        $root = (new BlockTraverser($visitor))->traverse(self::GROUP);

        $this->assertContains('enter core/list', $visitor->log);
        $this->assertNotContains('enter core/quote', $visitor->log);
        $this->assertStringContainsString("<!-- wp:list /-->\n\n<!-- wp:quote /--></div>", (string) $root);
    }

    public function testAttributeChangesInPlaceAreSerialized(): void
    {
        $visitor = new class extends AbstractBlockVisitor {
            public function enter(BlockNode $block): ?Traversal
            {
                if ($block->getBlockName() === 'core/paragraph') {
                    $block->setAttribute('dropCap', true);
                }

                return null;
            }
        };

        $root = (new BlockTraverser($visitor))->traverse(self::GROUP);

        $this->assertSame(2, \substr_count((string) $root, '<!-- wp:paragraph {"dropCap":true} -->'));
    }

    // ------------------------------------------------------------------
    //  Misuse
    // ------------------------------------------------------------------

    public function testRemoveFromEnterIsRejected(): void
    {
        $visitor = $this->logger(enter: static fn (): Traversal => Traversal::Remove);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('enter() cannot return Traversal::Remove');

        (new BlockTraverser($visitor))->traverse(self::GROUP);
    }

    public function testSkipChildrenFromLeaveIsRejected(): void
    {
        $visitor = $this->logger(leave: static fn (): Traversal => Traversal::SkipChildren);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('leave() cannot return Traversal::SkipChildren');

        (new BlockTraverser($visitor))->traverse(self::GROUP);
    }

    public function testMutatingAnAncestorFromEnterIsRejected(): void
    {
        $visitor = $this->logger(enter: static function (BlockNode $block): null {
            if ($block->getBlockName() === 'core/paragraph') {
                $block->getParent()?->removeInnerBlockAt(0);
            }

            return null;
        });

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Cannot change the children of "core/group"');

        (new BlockTraverser($visitor))->traverse(self::GROUP);
    }

    public function testMutatingAnAncestorFromLeaveIsRejected(): void
    {
        $visitor = $this->logger(leave: static function (BlockNode $block): null {
            if (\str_contains($block->getInnerHTML(), '<p>B</p>')) {
                $block->getParent()?->setInnerBlocks([]);
            }

            return null;
        });

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Cannot change the children of "core/group"');

        (new BlockTraverser($visitor))->traverse(self::GROUP);
    }

    public function testVisitorExceptionsPropagate(): void
    {
        $visitor = $this->logger(enter: static function (): never {
            throw new \RuntimeException('attachment missing');
        });

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('attachment missing');

        (new BlockTraverser($visitor))->traverse(self::GROUP);
    }

    public function testLeaveReturningAnAncestorIsRejected(): void
    {
        $visitor = $this->logger(leave: static fn (BlockNode $block): ?BlockNode => $block->getBlockName() === 'core/inner' ? $block->getParent()?->getParent() : null);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('that would close a cycle');

        (new BlockTraverser($visitor))->traverse('<!-- wp:outer --><div><!-- wp:mid --><div><!-- wp:inner /--></div><!-- /wp:mid --></div><!-- /wp:outer -->');
    }

    public function testLeaveReturningTheParentIsRejected(): void
    {
        $visitor = $this->logger(leave: static fn (BlockNode $block): ?BlockNode => $block->getBlockName() === 'core/paragraph' ? $block->getParent() : null);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Cannot add block "core/group" to "core/group": that would close a cycle');

        (new BlockTraverser($visitor))->traverse(self::GROUP);
    }

    public function testAnExceptionFromLeaveAfterAStagedRemovalPropagatesAndReleasesTheLocks(): void
    {
        $boom = new \RuntimeException('boom');
        $visitor = $this->logger(leave: static function (BlockNode $block) use ($boom): ?Traversal {
            if (\str_contains($block->getInnerHTML(), '<p>A</p>')) {
                return Traversal::Remove;
            }
            if (\str_contains($block->getInnerHTML(), '<p>B</p>')) {
                throw $boom;
            }

            return null;
        });
        $root = BlockNode::createRoot(self::GROUP);

        try {
            (new BlockTraverser($visitor))->traverse($root);
            $this->fail('The visitor exception should propagate');
        } catch (\RuntimeException $exception) {
            $this->assertSame($boom, $exception);
        }

        // The tree itself is undefined after a throw; only the locks are promised to be gone.
        $group = $root->getInnerBlocks()[0];
        $group->setInnerBlocks([]);
        $root->appendInnerBlock(new BlockNode('core/late'));
        $this->assertSame([], $group->getInnerBlocks());
        $this->assertSame('core/late', $root->getInnerBlocks()[1]->getBlockName());
    }

    public function testEnterReturningTheSameInstanceIsANoOp(): void
    {
        $visitor = $this->logger(enter: static fn (BlockNode $block): BlockNode => $block);

        $root = (new BlockTraverser($visitor))->traverse(self::GROUP);

        $this->assertSame(self::GROUP, (string) $root);
        $this->assertSame($root->getInnerBlocks()[0], $root->getInnerBlocks()[0]->getInnerBlocks()[0]->getParent());
    }

    public function testANestedTraversalDoesNotStopTheOuterPass(): void
    {
        $inner = $this->logger(enter: static fn (BlockNode $block): ?Traversal => $block->getBlockName() === 'core/paragraph' ? Traversal::Stop : null);
        $outer = $this->logger(enter: static function (BlockNode $block) use ($inner): null {
            if ($block->getBlockName() === 'core/group') {
                (new BlockTraverser($inner))->traverseChildren($block);
            }

            return null;
        });

        (new BlockTraverser($outer))->traverse(self::GROUP . "\n\n" . self::HEADING);

        $this->assertContains('enter core/heading', $outer->log, 'the outer pass must survive the nested Stop');
    }

    public function testAppendingToAnAncestorFromAVisitorIsRejected(): void
    {
        $visitor = $this->logger(leave: static function (BlockNode $block): null {
            if (\str_contains($block->getInnerHTML(), '<p>A</p>')) {
                $block->getParent()?->appendInnerBlock(BlockNode::createFromString('<!-- wp:late /-->'));
            }

            return null;
        });

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Cannot change the children of "core/group"');

        (new BlockTraverser($visitor))->traverse(self::GROUP);
    }

    public function testMutatingAGrandparentFromAVisitorIsRejected(): void
    {
        $visitor = $this->logger(enter: static function (BlockNode $block): null {
            if ($block->getBlockName() === 'core/paragraph') {
                $block->getParent()?->getParent()?->appendInnerBlock(BlockNode::createFromString('<!-- wp:late /-->'));
            }

            return null;
        });
        $root = BlockNode::createRoot(self::GROUP);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Cannot change the children of "@root"');

        (new BlockTraverser($visitor))->traverse($root);
    }

    public function testReplacingAnEarlierSiblingFromAHookIsRejected(): void
    {
        $visitor = $this->logger(
            enter: static function (BlockNode $block): null {
                if (\str_contains($block->getInnerHTML(), '<p>B</p>')) {
                    $block->getParent()?->replaceInnerBlockAt(0, BlockNode::createFromString('<!-- wp:paragraph --><p>X</p><!-- /wp:paragraph -->'));
                }

                return null;
            },
            leave: static fn (BlockNode $block): ?Traversal => \str_contains($block->getInnerHTML(), '<p>A</p>') ? Traversal::Remove : null,
        );

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Cannot change the children of "core/group"');

        (new BlockTraverser($visitor))->traverse(self::GROUP);
    }

    public function testRemovingAndInsertingASiblingFromOneHookIsRejected(): void
    {
        $visitor = $this->logger(leave: static function (BlockNode $block): null {
            $parent = $block->getParent();
            if ($parent instanceof BlockNode && \str_contains($block->getInnerHTML(), '<p>B</p>')) {
                $parent->removeInnerBlockAt(0);
                $parent->insertInnerBlockAt(0, BlockNode::createFromString('<!-- wp:paragraph --><p>X</p><!-- /wp:paragraph -->'));
            }

            return null;
        });

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Cannot change the children of "core/group"');

        (new BlockTraverser($visitor))->traverse(self::GROUP);
    }

    public function testInsertingASiblingFromAHookIsRejectedBeforeAnythingChanges(): void
    {
        $root = BlockNode::createRoot(self::GROUP);
        $group = $root->getInnerBlocks()[0];
        $children = $group->getInnerBlocks();
        $inserted = BlockNode::createFromString('<!-- wp:paragraph --><p>X</p><!-- /wp:paragraph -->');
        $visitor = $this->logger(leave: static function (BlockNode $block) use ($inserted): null {
            if (\str_contains($block->getInnerHTML(), '<p>B</p>')) {
                $block->getParent()?->insertInnerBlockAt(0, $inserted);
            }

            return null;
        });

        try {
            (new BlockTraverser($visitor))->traverse($root);
            $this->fail('Inserting into the parent should be rejected');
        } catch (LogicException $exception) {
            $this->assertStringContainsString('Cannot change the children of "core/group" while a visitor is visiting them', $exception->getMessage());
        }

        $this->assertSame($children, $group->getInnerBlocks());
        $this->assertNull($inserted->getParent());
        $this->assertSame(self::GROUP, (string) $root);
    }

    public function testAGrandchildTouchingItsGrandparentIsRejectedBeforeTheParentLeaves(): void
    {
        $visitor = $this->logger(enter: static function (BlockNode $block): null {
            if ($block->getBlockName() === 'core/paragraph') {
                $block->getParent()?->getParent()?->appendInnerBlock(BlockNode::createFromString('<!-- wp:late /-->'));
            }

            return null;
        });

        try {
            (new BlockTraverser($visitor))->traverse(self::GROUP);
            $this->fail('The change to the root should be rejected');
        } catch (LogicException $exception) {
            $this->assertStringContainsString('Cannot change the children of "@root"', $exception->getMessage());
        }

        $this->assertNotContains('leave core/group', $visitor->log);
    }

    public function testChangingTheContentOfAnAncestorIsAllowed(): void
    {
        $visitor = $this->logger(enter: static function (BlockNode $block): null {
            if ($block->getBlockName() === 'core/paragraph') {
                $block->getParent()?->addClassName('has-paragraph');
            }

            return null;
        });

        $root = (new BlockTraverser($visitor))->traverse(self::GROUP);

        $this->assertTrue($root->getInnerBlocks()[0]->hasClassName('has-paragraph'));
    }

    public function testLeaveReturningASiblingIsRejected(): void
    {
        $visitor = $this->logger(leave: static function (BlockNode $block): ?BlockNode {
            $parent = $block->getParent();

            return $parent instanceof BlockNode && \str_contains($block->getInnerHTML(), '<p>A</p>') ? $parent->getInnerBlocks()[1] : null;
        });

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('leave() cannot return a sibling of the current node ("core/paragraph" under "core/group")');

        (new BlockTraverser($visitor))->traverse(self::GROUP);
    }

    public function testLeaveReturningASiblingInAListIsRejected(): void
    {
        $visitor = $this->logger(leave: static function (BlockNode $block): ?array {
            $parent = $block->getParent();

            return $parent instanceof BlockNode && \str_contains($block->getInnerHTML(), '<p>A</p>') ? [$block, $parent->getInnerBlocks()[1]] : null;
        });

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('leave() cannot return a sibling');

        (new BlockTraverser($visitor))->traverse(self::GROUP);
    }

    public function testEnterReturningASiblingIsRejected(): void
    {
        $visitor = $this->logger(enter: static function (BlockNode $block): ?BlockNode {
            $parent = $block->getParent();

            return $parent instanceof BlockNode && \str_contains($block->getInnerHTML(), '<p>A</p>') ? $parent->getInnerBlocks()[1] : null;
        });

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('enter() cannot return a sibling of the current node ("core/paragraph" under "core/group")');

        (new BlockTraverser($visitor))->traverse(self::GROUP);
    }

    /**
     * The tree refuses the value after the hook has returned, and for `leave()` after the whole
     * sibling list has been visited: nothing in the stack trace says which visitor returned it.
     */
    #[DataProvider('hookProvider')]
    public function testAReturnedValueTheTreeRefusesNamesTheVisitorAndTheHook(string $hook): void
    {
        $root = BlockNode::createRoot(self::TWO_TOP_LEVEL);
        $document = BlockNode::createRoot(self::HEADING);
        $returned = static fn (BlockNode $block): ?BlockNode => \str_contains($block->getInnerHTML(), '<p>A</p>') ? $document : null;
        $visitor = $hook === 'enter' ? $this->logger(enter: $returned) : $this->logger(leave: $returned);

        try {
            (new BlockTraverser($visitor))->traverse($root);
            $this->fail('A root should be refused as a child');
        } catch (LogicException $exception) {
            $this->assertStringStartsWith(
                \sprintf('%s::%s() returned a value the tree refuses. Cannot add a root node to "core/group"', RecordingVisitor::class, $hook),
                $exception->getMessage(),
            );
            $this->assertInstanceOf(LogicException::class, $exception->getPrevious());
        }

        $this->assertSame(self::HEADING, (string) $document);
        $this->assertSame(self::TWO_TOP_LEVEL, (string) $root);
    }

    /**
     * @return \Iterator<string, array{string}>
     */
    public static function hookProvider(): \Iterator
    {
        yield 'enter()' => ['enter'];
        yield 'leave()' => ['leave'];
    }

    #[DataProvider('hookProvider')]
    public function testAValueAHookMayNotReturnNamesTheVisitor(string $hook): void
    {
        $visitor = $hook === 'enter'
            ? $this->logger(enter: static fn (): Traversal => Traversal::Remove)
            : $this->logger(leave: static fn (): Traversal => Traversal::SkipChildren);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage(\sprintf('%s::%s() cannot return Traversal::', RecordingVisitor::class, $hook));

        (new BlockTraverser($visitor))->traverse(self::GROUP);
    }

    public function testBuildingAHolderOfTheCurrentBlockByHandPointsToWrap(): void
    {
        $root = BlockNode::createRoot(self::GROUP);
        $visitor = $this->logger(
            leave: static fn (BlockNode $block): ?BlockNode => $block->getBlockName() === 'core/paragraph' ? new BlockNode('core/group', [], [$block]) : null,
        );

        try {
            (new BlockTraverser($visitor))->traverse($root);
            $this->fail('A block cannot be taken out of the list being visited');
        } catch (LogicException $exception) {
            $this->assertStringContainsString('return BlockNode::wrap() of it from leave()', $exception->getMessage());
        }

        $this->assertSame(self::GROUP, (string) $root);
    }

    public function testLeaveReturningAListWithSomethingElseThanANodeIsRejected(): void
    {
        $visitor = $this->logger(leave: static fn (BlockNode $block): ?array => $block->getBlockName() === 'core/heading' ? [$block, 'oops'] : null);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('holding string at position 1');

        (new BlockTraverser($visitor))->traverse(self::HEADING);
    }

    public function testAListReturnedWithOtherKeysIsReportedByPosition(): void
    {
        $visitor = $this->logger(leave: static fn (BlockNode $block): ?array => $block->getBlockName() === 'core/heading' ? [5 => $block, 9 => 'oops'] : null);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('holding string at position 1');

        (new BlockTraverser($visitor))->traverse(self::HEADING);
    }

    public function testLeaveCannotReturnTheSameNewNodeForTwoSiblings(): void
    {
        $root = BlockNode::createRoot(self::GROUP);
        $heading = new BlockNode('core/heading', [], [], ['<h2>H</h2>']);
        $visitor = $this->logger(leave: static fn (BlockNode $block): ?BlockNode => $block->getBlockName() === 'core/paragraph' ? $heading : null);

        try {
            (new BlockTraverser($visitor))->traverse($root);
            $this->fail('The node was listed twice.');
        } catch (LogicException $exception) {
            $this->assertStringStartsWith(\sprintf('%s::leave() returned a value the tree refuses.', RecordingVisitor::class), $exception->getMessage());
            $this->assertStringContainsString('Cannot add block "core/heading" to "core/group" twice', $exception->getMessage());
        }

        $this->assertNull($heading->getParent());
        $this->assertSame(self::GROUP, (string) $root);
    }

    /**
     * Without the refusal the node would move to the second block, and the first one would be
     * removed without an error.
     */
    #[DataProvider('hookProvider')]
    public function testOneNodeCannotBeReturnedForBlocksInDifferentLists(string $hook): void
    {
        $root = BlockNode::createRoot('<!-- wp:group --><div><!-- wp:acme/divider /--></div><!-- /wp:group --><!-- wp:column --><div><!-- wp:acme/divider /--></div><!-- /wp:column -->');
        $separator = new BlockNode('core/separator');
        $prepared = static fn (BlockNode $block): ?BlockNode => $block->getBlockName() === 'acme/divider' ? $separator : null;
        $visitor = $hook === 'enter' ? $this->logger(enter: $prepared) : $this->logger(leave: $prepared);

        try {
            (new BlockTraverser($visitor))->traverse($root);
            $this->fail('The group already holds the node.');
        } catch (LogicException $exception) {
            $this->assertSame(
                \sprintf('%s::%s() cannot return a node the tree already holds elsewhere ("core/separator" under "core/group"): it would be taken from there. Return a copy or a new node instead, or remove it from its parent first.', RecordingVisitor::class, $hook),
                $exception->getMessage(),
            );
        }

        $this->assertSame('<!-- wp:group --><div><!-- wp:separator /--></div><!-- /wp:group --><!-- wp:column --><div><!-- wp:acme/divider /--></div><!-- /wp:column -->', (string) $root);
    }

    /**
     * What `leave()` returned for a block is applied after the lists below its later siblings:
     * the node has no parent either time it is returned, and has one when the first list is
     * applied.
     */
    public function testOneNodeCannotBeReturnedFromLeaveForABlockAndForOneDeeperInALaterSibling(): void
    {
        $root = BlockNode::createRoot('<!-- wp:acme/divider /--><!-- wp:group --><div><!-- wp:acme/divider /--></div><!-- /wp:group -->');
        $separator = new BlockNode('core/separator');
        $visitor = $this->logger(leave: static fn (BlockNode $block): ?BlockNode => $block->getBlockName() === 'acme/divider' ? $separator : null);

        try {
            (new BlockTraverser($visitor))->traverse($root);
            $this->fail('The group already holds the node.');
        } catch (LogicException $exception) {
            $this->assertStringContainsString('leave() cannot return a node the tree already holds elsewhere ("core/separator" under "core/group")', $exception->getMessage());
        }

        $this->assertSame('<!-- wp:acme/divider /--><!-- wp:group --><div><!-- wp:separator /--></div><!-- /wp:group -->', (string) $root);
    }

    /**
     * The tree is the whole of it, not the part a traversal started from: the node would be
     * taken from its place all the same.
     */
    public function testANodeTheTreeHoldsOutsideTheTraversedPartIsRefusedToo(): void
    {
        $root = BlockNode::createRoot(self::TWO_TOP_LEVEL);
        $group = $root->getInnerBlocks()[0];
        $heading = $root->getInnerBlocks()[2];
        $visitor = $this->logger(leave: static fn (BlockNode $block): ?BlockNode => \str_contains($block->getInnerHTML(), '<p>A</p>') ? $heading : null);

        try {
            (new BlockTraverser($visitor))->traverseChildren($group);
            $this->fail('The root already holds the node.');
        } catch (LogicException $exception) {
            $this->assertStringContainsString('leave() cannot return a node the tree already holds elsewhere ("core/heading" under "@root")', $exception->getMessage());
        }

        $this->assertSame(self::TWO_TOP_LEVEL, (string) $root);
    }

    /**
     * Removed from its parent first, a block of the same tree is returned like a new one.
     */
    public function testANodeRemovedFromItsParentFirstCanBeReturned(): void
    {
        $root = BlockNode::createRoot('<!-- wp:group --><div><!-- wp:acme/slot /--></div><!-- /wp:group --><!-- wp:column --><div><!-- wp:heading --><h2>H</h2><!-- /wp:heading --></div><!-- /wp:column -->');
        $column = $root->getInnerBlocks()[1];
        $heading = $column->getInnerBlocks()[0];
        $visitor = $this->logger(leave: static function (BlockNode $block) use ($column, $heading): ?BlockNode {
            if ($block->getBlockName() !== 'acme/slot') {
                return null;
            }
            $column->removeInnerBlock($heading);

            return $heading;
        });

        (new BlockTraverser($visitor))->traverse($root);

        $this->assertSame('<!-- wp:group --><div><!-- wp:heading --><h2>H</h2><!-- /wp:heading --></div><!-- /wp:group --><!-- wp:column --><div></div><!-- /wp:column -->', (string) $root);
    }

    /**
     * A node deeper than a child of the current one: every parent up to the current node is
     * looked at.
     */
    #[DataProvider('hookProvider')]
    public function testANodeBelowTheCurrentOneCanBeReturnedInItsPlace(string $hook): void
    {
        $root = BlockNode::createRoot(self::NESTED);
        $group = $root->getInnerBlocks()[0];
        $column = $group->getInnerBlocks()[0]->getInnerBlocks()[0];
        $deep = static fn (BlockNode $block): ?BlockNode => $block === $group ? $column : null;
        $visitor = $hook === 'enter' ? $this->logger(enter: $deep) : $this->logger(leave: $deep);

        (new BlockTraverser($visitor))->traverse($root);

        $this->assertSame([$column], $root->getInnerBlocks());
        $this->assertSame($root, $column->getParent());
        $this->assertNull($group->getParent());
        $this->assertSame('<!-- wp:column --><div class="wp-block-column"><!-- wp:paragraph --><p>P</p><!-- /wp:paragraph --></div><!-- /wp:column -->', (string) $root);
    }

    public function testLeaveReturningANodeOfAnotherTreeMovesItHere(): void
    {
        $other = BlockNode::createRoot(self::NESTED);
        $columns = $other->getInnerBlocks()[0]->getInnerBlocks()[0];
        $column = $columns->getInnerBlocks()[0];
        $root = BlockNode::createRoot(self::GROUP);
        $group = $root->getInnerBlocks()[0];
        $visitor = $this->logger(leave: static fn (BlockNode $block): ?BlockNode => \str_contains($block->getInnerHTML(), '<p>A</p>') ? $column : null);

        (new BlockTraverser($visitor))->traverse($root);

        $this->assertSame($column, $group->getInnerBlocks()[0]);
        $this->assertSame($group, $column->getParent());
        $this->assertSame([], $columns->getInnerBlocks());
        $this->assertSame('<!-- wp:group --><div class="wp-block-group"><!-- wp:columns --><div class="wp-block-columns"></div><!-- /wp:columns --></div><!-- /wp:group -->', (string) $other);
    }

    public function testRemovingEveryChildOfAWideParentStaysLinear(): void
    {
        $visitor = $this->logger(leave: static fn (BlockNode $block): ?Traversal => $block->getBlockName() === 'core/paragraph' ? Traversal::Remove : null);

        self::assertStaysLinear(static function (int $count) use ($visitor): float {
            $root = BlockNode::createRoot('<!-- wp:group --><div>' . \str_repeat("<!-- wp:paragraph --><p>x</p><!-- /wp:paragraph -->\n\n", $count) . '</div><!-- /wp:group -->');

            $start = self::cpuTime();
            (new BlockTraverser($visitor))->traverse($root);
            $elapsed = self::cpuTime() - $start;

            self::assertSame([], $root->getInnerBlocks()[0]->getInnerBlocks());

            return $elapsed;
        });
    }

    public function testAnAncestorChangeFailsInsideTheHookThatMakesIt(): void
    {
        $reachedAfterTheCall = false;
        $visitor = $this->logger(enter: static function (BlockNode $block) use (&$reachedAfterTheCall): null {
            if ($block->getBlockName() === 'core/paragraph') {
                $block->getParent()?->removeInnerBlockAt(0);
                $reachedAfterTheCall = true;
            }

            return null;
        });

        try {
            (new BlockTraverser($visitor))->traverse(self::GROUP);
            $this->fail('The change to the parent should be rejected');
        } catch (LogicException $exception) {
            $this->assertStringContainsString('Cannot change the children of "core/group"', $exception->getMessage());
        }

        $this->assertFalse($reachedAfterTheCall);
    }

    public function testARefusedMoveLeavesTheTreeUntouched(): void
    {
        $root = BlockNode::createRoot(self::TWO_TOP_LEVEL);
        $heading = $root->getInnerBlocks()[2];
        $caught = null;
        $visitor = $this->logger(enter: static function (BlockNode $block) use ($heading, &$caught): null {
            if ($block->getBlockName() === 'core/group') {
                try {
                    $block->appendInnerBlock($heading);
                } catch (LogicException $exception) {
                    $caught = $exception;
                }
            }

            return null;
        });

        (new BlockTraverser($visitor))->traverse($root);

        $this->assertInstanceOf(LogicException::class, $caught);
        $this->assertStringContainsString('Cannot move block "core/heading" out of "@root"', $caught->getMessage());
        $this->assertCount(2, $root->getInnerBlocks()[0]->getInnerBlocks());
        $this->assertSame($root, $heading->getParent());
        $this->assertSame(self::TWO_TOP_LEVEL, (string) $root);
    }

    public function testReturningAChildOfALockedAncestorIsRejectedBeforeAnythingChanges(): void
    {
        $root = BlockNode::createRoot(self::TWO_TOP_LEVEL);
        $group = $root->getInnerBlocks()[0];
        $heading = $root->getInnerBlocks()[2];
        $visitor = $this->logger(leave: static fn (BlockNode $block): ?BlockNode => \str_contains($block->getInnerHTML(), '<p>A</p>') ? $heading : null);

        try {
            (new BlockTraverser($visitor))->traverse($root);
            $this->fail('Taking a child from a locked ancestor should be rejected');
        } catch (LogicException $exception) {
            $this->assertStringContainsString('leave() cannot return a node the tree already holds elsewhere ("core/heading" under "@root")', $exception->getMessage());
        }

        $this->assertSame('<p>A</p>', \trim($group->getInnerBlocks()[0]->getInnerHTML()));
        $this->assertSame($root, $heading->getParent());
        $this->assertSame(self::TWO_TOP_LEVEL, (string) $root);
    }

    public function testReturningTheWrapperOfASiblingIsRejectedBeforeAnythingChanges(): void
    {
        $root = BlockNode::createRoot(self::GROUP);
        $previous = null;
        $visitor = $this->logger(leave: static function (BlockNode $block) use (&$previous): ?array {
            if ($block->getBlockName() !== 'core/paragraph') {
                return null;
            }
            if (!$previous instanceof BlockNode) {
                $previous = $block;

                return null;
            }

            return [BlockNode::wrap($previous, 'core/group', [], '<div>', '</div>'), $block];
        });

        try {
            (new BlockTraverser($visitor))->traverse($root);
            $this->fail('Wrapping a sibling from leave() should be rejected');
        } catch (LogicException $exception) {
            $this->assertStringContainsString('is still listed', $exception->getMessage());
        }

        $this->assertCount(2, $root->getInnerBlocks()[0]->getInnerBlocks());
        $this->assertSame(self::GROUP, (string) $root);
    }

    public function testUnwrappingAWideBlockFromLeaveStaysLinear(): void
    {
        $visitor = $this->logger(leave: static fn (BlockNode $block): ?array => $block->getBlockName() === 'core/group' ? $block->getInnerBlocks() : null);

        self::assertStaysLinear(fn (int $count): float => $this->timeTraversalOfAWideGroup($visitor, $count, static function (BlockNode $root) use ($count): void {
            self::assertCount($count, $root->getInnerBlocks());
        }));
    }

    public function testReplacingEveryChildOfAWideParentFromEnterStaysLinear(): void
    {
        $visitor = $this->logger(enter: static fn (BlockNode $block): ?BlockNode => $block->getBlockName() === 'core/paragraph' ? new BlockNode('core/heading', [], [], ['<h2>x</h2>']) : null);

        self::assertStaysLinear(fn (int $count): float => $this->timeTraversalOfAWideGroup($visitor, $count, static function (BlockNode $root) use ($count): void {
            $children = $root->getInnerBlocks()[0]->getInnerBlocks();
            self::assertCount($count, $children);
            self::assertSame('core/heading', $children[$count - 1]->getBlockName());
        }));
    }

    public function testWrappingEveryChildOfAWideParentFromLeaveStaysLinear(): void
    {
        $visitor = $this->logger(leave: static fn (BlockNode $block): ?BlockNode => $block->getBlockName() === 'core/paragraph' ? BlockNode::wrap($block, 'core/column') : null);

        self::assertStaysLinear(fn (int $count): float => $this->timeTraversalOfAWideGroup($visitor, $count, static function (BlockNode $root) use ($count): void {
            $children = $root->getInnerBlocks()[0]->getInnerBlocks();
            self::assertCount($count, $children);
            self::assertSame('core/column', $children[$count - 1]->getBlockName());
            self::assertSame($children[$count - 1], $children[$count - 1]->getInnerBlocks()[0]->getParent());
        }));
    }

    #[DataProvider('pendingWrapperHijackProvider')]
    public function testANodeWrappedAndReturnedFromLeaveStaysProtectedUntilTheSwap(Closure $hijack, string $message): void
    {
        $root = BlockNode::createRoot(self::GROUP);
        $group = $root->getInnerBlocks()[0];
        $a = $group->getInnerBlocks()[0];
        $visitor = $this->logger(
            enter: static fn (BlockNode $block): ?BlockNode => \str_contains($block->getInnerHTML(), '<p>B</p>') ? $hijack($block, $a) : null,
            leave: static fn (BlockNode $block): ?BlockNode => \str_contains($block->getInnerHTML(), '<p>A</p>') ? BlockNode::wrap($block, 'core/cover') : null,
        );

        try {
            (new BlockTraverser($visitor))->traverse($root);
            $this->fail('Taking the wrapped node should be rejected');
        } catch (LogicException $exception) {
            $this->assertStringContainsString($message, $exception->getMessage());
        }

        $this->assertSame([$a, $group->getInnerBlocks()[1]], $group->getInnerBlocks());
        $this->assertSame($group, $a->getParent());
        $this->assertSame(self::GROUP, (string) $root);
    }

    /**
     * @return \Iterator<string, array{Closure(BlockNode, BlockNode): ?BlockNode, string}>
     */
    public static function pendingWrapperHijackProvider(): \Iterator
    {
        yield 'listed in a new node' => [static function (BlockNode $current, BlockNode $wrapped): ?BlockNode {
            new BlockNode('core/group', [], [$wrapped]);

            return null;
        }, 'while a visitor is visiting',];
        yield 'appended to the current node' => [static function (BlockNode $current, BlockNode $wrapped): ?BlockNode {
            $current->appendInnerBlock($wrapped);

            return null;
        }, 'while a visitor is visiting',];
        yield 'returned from enter()' => [static fn (BlockNode $current, BlockNode $wrapped): BlockNode => $wrapped, 'cannot return a sibling'];
    }

    public function testAWrapperBuiltFromAHookAndNotReturnedChangesNothing(): void
    {
        $root = BlockNode::createRoot(self::GROUP);
        $group = $root->getInnerBlocks()[0];
        $a = $group->getInnerBlocks()[0];
        $orphan = null;
        $visitor = $this->logger(leave: static function (BlockNode $block) use ($a, &$orphan): null {
            if (\str_contains($block->getInnerHTML(), '<p>B</p>')) {
                $orphan = BlockNode::wrap($a, 'core/cover');
            }

            return null;
        });

        (new BlockTraverser($visitor))->traverse($root);

        $this->assertSame($group, $a->getParent());
        $this->assertSame(self::GROUP, (string) $root);
        $this->assertInstanceOf(BlockNode::class, $orphan);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('is still listed under');

        (new BlockNode('core/group'))->appendInnerBlock($orphan);
    }

    public function testAWrapperPutInsideAnotherAndNotReturnedLeavesTheNodeWithItsParent(): void
    {
        $root = BlockNode::createRoot(self::GROUP . '<!-- wp:quote --><blockquote class="wp-block-quote"></blockquote><!-- /wp:quote -->');
        [$group, $quote] = $root->getInnerBlocks();
        $a = $group->getInnerBlocks()[0];
        $visitor = $this->logger(leave: static function (BlockNode $block) use ($a): null {
            if ($block === $a) {
                $outer = BlockNode::wrap($block, 'core/group', [], '<div class="outer">', '</div>');
                $outer->replaceInnerBlockAt(0, BlockNode::wrap($block, 'core/group', [], '<div class="inner">', '</div>'));
            }

            return null;
        });

        (new BlockTraverser($visitor))->traverse($root);

        $this->assertSame($group, $a->getParent());
        $this->assertSame($a, $group->getInnerBlocks()[0]);

        $quote->appendInnerBlock($a);

        $this->assertSame($quote, $a->getParent());
        $this->assertCount(1, $group->getInnerBlocks());
        $this->assertSame(1, \substr_count((string) $root, '<p>A</p>'));
    }

    public function testAWrapperPutInsideAnotherCanStillBeReturned(): void
    {
        $root = BlockNode::createRoot(self::GROUP);
        $group = $root->getInnerBlocks()[0];
        $a = $group->getInnerBlocks()[0];
        $visitor = $this->logger(leave: static function (BlockNode $block) use ($a): ?BlockNode {
            if ($block !== $a) {
                return null;
            }

            $outer = BlockNode::wrap($block, 'core/group', [], '<div class="outer">', '</div>');
            $outer->replaceInnerBlockAt(0, BlockNode::wrap($block, 'core/group', [], '<div class="inner">', '</div>'));

            return $outer;
        });

        (new BlockTraverser($visitor))->traverse($root);

        $outer = $group->getInnerBlocks()[0];
        $inner = $outer->getInnerBlocks()[0];
        $this->assertSame($group, $outer->getParent());
        $this->assertSame($outer, $inner->getParent());
        $this->assertSame([$a], $inner->getInnerBlocks());
        $this->assertSame($inner, $a->getParent());
        $this->assertStringContainsString('<div class="outer"><!-- wp:group --><div class="inner"><!-- wp:paragraph -->', (string) $root);
        $this->assertSame(1, \substr_count((string) $root, '<p>A</p>'));
    }

    public function testANestedTraversalOfAWrapperNotReturnedLeavesTheNodeWithItsParent(): void
    {
        $root = BlockNode::createRoot(self::GROUP);
        $group = $root->getInnerBlocks()[0];
        $a = $group->getInnerBlocks()[0];
        $wrapping = $this->logger(leave: static fn (BlockNode $block): BlockNode => BlockNode::wrap($block, 'core/column'));
        $visitor = $this->logger(leave: static function (BlockNode $block) use ($a, $wrapping): null {
            if ($block === $a) {
                (new BlockTraverser($wrapping))->traverseChildren(BlockNode::wrap($block, 'core/columns'));
            }

            return null;
        });

        (new BlockTraverser($visitor))->traverse($root);

        $this->assertSame($group, $a->getParent());
        $this->assertSame($a, $group->getInnerBlocks()[0]);
        $this->assertSame(self::GROUP, (string) $root);
    }

    /**
     * @param Closure(BlockNode, BlockNode, BlockNode): mixed $take
     */
    #[DataProvider('keptWrapperProvider')]
    public function testAWrapperKeptAfterTheTraversalCannotTakeItsNodeASecondTime(Closure $take): void
    {
        $root = BlockNode::createRoot(self::GROUP);
        $group = $root->getInnerBlocks()[0];
        $a = $group->getInnerBlocks()[0];
        $kept = null;
        $visitor = $this->logger(leave: static function (BlockNode $block) use ($a, &$kept): null {
            if ($block === $a) {
                $kept = BlockNode::wrap($block, 'core/cover', [], '<section>', '</section>');
            }

            return null;
        });
        (new BlockTraverser($visitor))->traverse($root);
        $this->assertInstanceOf(BlockNode::class, $kept);

        try {
            $take($kept, $a, $group);
            $this->fail('The wrapper took its node a second time.');
        } catch (LogicException $exception) {
            $this->assertStringContainsString('this wrapper already lists "core/paragraph", which still belongs to "core/group"', $exception->getMessage());
        }

        $this->assertSame([$a], $kept->getInnerBlocks());
        $this->assertSame($group, $a->getParent());
        $this->assertSame($a, $group->getInnerBlocks()[0]);
        $this->assertSame(self::GROUP, (string) $root);
    }

    /**
     * @return \Iterator<string, array{Closure(BlockNode, BlockNode, BlockNode): mixed}>
     */
    public static function keptWrapperProvider(): \Iterator
    {
        yield 'as itself' => [static fn (BlockNode $kept, BlockNode $node, BlockNode $parent): BlockNode => $kept->appendInnerBlock($node)];
        yield 'inside its parent' => [static fn (BlockNode $kept, BlockNode $node, BlockNode $parent): BlockNode => $kept->appendInnerBlock($parent)];
        $nested = static fn (BlockNode $kept, BlockNode $node, BlockNode $parent): BlockNode => $kept->appendInnerBlocks([
            ['blockName' => 'core/group', 'innerBlocks' => [$node]],
        ]);
        yield 'nested in a parsed array' => [$nested];
        yield 'in a new list' => [static fn (BlockNode $kept, BlockNode $node, BlockNode $parent): BlockNode => $kept->setInnerBlocks([new BlockNode('core/heading'), $parent])];
        yield 'in its own place' => [static fn (BlockNode $kept, BlockNode $node, BlockNode $parent): BlockNode => $kept->replaceInnerBlockAt(0, $node)];
        yield 'as itself, after another block came and went' => [static function (BlockNode $kept, BlockNode $node, BlockNode $parent): BlockNode {
            $other = new BlockNode('core/heading');
            $kept->appendInnerBlock($other)->removeInnerBlock($other);

            return $kept->appendInnerBlock($node);
        },];
    }

    public function testATraversalOfAKeptWrapperReturningItsNodeAloneInAListLeavesItAlone(): void
    {
        [$root, $group, $a, $kept] = $this->keptWrapper();
        $visitor = $this->logger(leave: static fn (BlockNode $block): array => [$block]);

        (new BlockTraverser($visitor))->traverseChildren($kept);

        $this->assertSame(['before core/cover', 'enter core/paragraph', 'leave core/paragraph', 'after core/cover'], $visitor->log);
        $this->assertSame([$a], $kept->getInnerBlocks());
        $this->assertSame($group, $a->getParent());
        $this->assertSame($a, $group->getInnerBlocks()[0]);
        $this->assertSame(self::GROUP, (string) $root);
    }

    public function testATraversalOfAKeptWrapperCannotExpandItsNode(): void
    {
        [$root, $group, $a, $kept] = $this->keptWrapper();
        $visitor = $this->logger(leave: static fn (BlockNode $block): array => [$block, new BlockNode('core/spacer')]);

        try {
            (new BlockTraverser($visitor))->traverseChildren($kept);
            $this->fail('The wrapper took its node a second time.');
        } catch (LogicException $exception) {
            $this->assertStringStartsWith(\sprintf('%s::leave() returned a value the tree refuses.', RecordingVisitor::class), $exception->getMessage());
            $this->assertStringContainsString('this wrapper already lists "core/paragraph", which still belongs to "core/group"', $exception->getMessage());
        }

        $this->assertSame([$a], $kept->getInnerBlocks());
        $this->assertSame($group, $a->getParent());
        $this->assertSame($a, $group->getInnerBlocks()[0]);
        $this->assertSame(self::GROUP, (string) $root);
    }

    public function testAWrapperKeptAfterTheTraversalCanTakeThePlaceOfItsNode(): void
    {
        $root = BlockNode::createRoot(self::GROUP);
        $group = $root->getInnerBlocks()[0];
        $a = $group->getInnerBlocks()[0];
        $kept = null;
        $visitor = $this->logger(leave: static function (BlockNode $block) use ($a, &$kept): null {
            if ($block === $a) {
                $kept = BlockNode::wrap($block, 'core/cover', [], '<section>', '</section>');
            }

            return null;
        });
        (new BlockTraverser($visitor))->traverse($root);
        $this->assertInstanceOf(BlockNode::class, $kept);

        $group->replaceInnerBlockAt(0, $kept);
        $kept->appendInnerBlock(new BlockNode('core/heading', [], [], ['<h2>H</h2>']));

        $this->assertSame($group, $kept->getParent());
        $this->assertSame($kept, $a->getParent());
        $this->assertCount(2, $kept->getInnerBlocks());
        $this->assertSame(1, \substr_count((string) $root, '<p>A</p>'));

        // Once in place the wrapper is a parent like any other: its node moves within it.
        $kept->appendInnerBlock($a);

        $this->assertSame($a, $kept->getInnerBlocks()[1]);
        $this->assertSame(1, \substr_count((string) $root, '<p>A</p>'));
    }

    public function testAKeptWrapperThatNoLongerListsItsNodeCanTakeIt(): void
    {
        [$root, $group, $a, $kept] = $this->keptWrapper();
        $heading = new BlockNode('core/heading', [], [], ['<h2>H</h2>']);

        $kept->replaceInnerBlockAt(0, $heading);

        $this->assertSame([$heading], $kept->getInnerBlocks());
        $this->assertSame($group, $a->getParent());
        $this->assertSame(self::GROUP, (string) $root);

        $kept->appendInnerBlock($a);

        $this->assertSame([$heading, $a], $kept->getInnerBlocks());
        $this->assertSame($kept, $a->getParent());
        $this->assertCount(1, $group->getInnerBlocks());
        $this->assertSame(1, \substr_count((string) $kept, '<p>A</p>'));
    }

    public function testAKeptWrapperWhoseNodeLeftItsParentIsRefusedElsewhere(): void
    {
        [, $group, $a, $kept] = $this->keptWrapper();
        $group->removeInnerBlock($a);
        $receiver = new BlockNode('core/group');

        try {
            $receiver->appendInnerBlock($kept);
            $this->fail('A wrapper listing a block it is not the parent of was accepted.');
        } catch (LogicException $exception) {
            $this->assertStringContainsString('Cannot add block "core/cover" to "core/group": it holds "core/paragraph", which no longer has a parent.', $exception->getMessage());
        }

        $this->assertSame([], $receiver->getInnerBlocks());
        $this->assertNull($kept->getParent());
    }

    public function testAKeptWrapperWhoseNodeLeftItsParentStillRefusesItASecondTime(): void
    {
        [, $group, $a, $kept] = $this->keptWrapper();
        $group->removeInnerBlock($a);

        try {
            $kept->appendInnerBlock($a);
            $this->fail('The wrapper listed its block twice.');
        } catch (LogicException $exception) {
            $this->assertStringContainsString('this wrapper already lists "core/paragraph", which no longer has a parent.', $exception->getMessage());
        }

        $this->assertSame([$a], $kept->getInnerBlocks());
        $this->assertNull($a->getParent());
    }

    public function testAWrapperCanTakeOtherNodesBeforeItIsReturned(): void
    {
        $root = BlockNode::createRoot(self::GROUP);
        $group = $root->getInnerBlocks()[0];
        $visitor = $this->logger(leave: static fn (BlockNode $block): ?BlockNode => $block->getBlockName() === 'core/paragraph'
            ? BlockNode::wrap($block, 'core/column')->prependInnerBlock(new BlockNode('core/heading', [], [], ['<h2>H</h2>']))
            : null);

        (new BlockTraverser($visitor))->traverse($root);

        $column = $group->getInnerBlocks()[0];
        $this->assertSame(['core/heading', 'core/paragraph'], \array_map(static fn (BlockNode $block): ?string => $block->getBlockName(), $column->getInnerBlocks()));
        $this->assertSame($column, $column->getInnerBlocks()[1]->getParent());
        $this->assertSame(2, \substr_count((string) $root, '<h2>H</h2>'));
    }

    public function testANodeCanBeWrappedTwiceFromLeave(): void
    {
        $root = BlockNode::createRoot('<!-- wp:paragraph --><p>A</p><!-- /wp:paragraph -->');
        $a = $root->getInnerBlocks()[0];
        $visitor = $this->logger(leave: static fn (BlockNode $block): ?BlockNode => $block->getBlockName() === 'core/paragraph'
            ? BlockNode::wrap(BlockNode::wrap($block, 'core/group', [], '<div>', '</div>'), 'core/cover', [], '<section>', '</section>')
            : null);

        (new BlockTraverser($visitor))->traverse($root);

        $cover = $root->getInnerBlocks()[0];
        $group = $cover->getInnerBlocks()[0];
        $this->assertSame('core/cover', $cover->getBlockName());
        $this->assertSame('core/group', $group->getBlockName());
        $this->assertSame([$a], $group->getInnerBlocks());
        $this->assertSame($group, $a->getParent());
        $this->assertSame($cover, $group->getParent());
        $this->assertSame($root, $cover->getParent());
        $this->assertSame('<!-- wp:cover --><section><!-- wp:group --><div><!-- wp:paragraph --><p>A</p><!-- /wp:paragraph --></div><!-- /wp:group --></section><!-- /wp:cover -->', (string) $root);
    }

    public function testTakingASiblingIntoANewNodeIsRejected(): void
    {
        $visitor = $this->logger(leave: static function (BlockNode $block): ?BlockNode {
            $parent = $block->getParent();
            if (!$parent instanceof BlockNode || !\str_contains($block->getInnerHTML(), '<p>A</p>')) {
                return null;
            }

            return new BlockNode('core/group', [], [$parent->getInnerBlocks()[1]]);
        });

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Cannot move block "core/paragraph" out of "core/group"');

        (new BlockTraverser($visitor))->traverse(self::GROUP);
    }

    #[DataProvider('throwingHookProvider')]
    public function testEveryLockedListIsReleasedWhenAHookThrowsAtDepth(string $hook): void
    {
        $boom = new \RuntimeException('boom');
        $throw = static function (BlockNode $block) use ($boom): null {
            if ($block->getBlockName() === 'core/paragraph') {
                throw $boom;
            }

            return null;
        };
        $visitor = $hook === 'enter' ? $this->logger(enter: $throw) : $this->logger(leave: $throw);
        $root = BlockNode::createRoot(self::NESTED);

        try {
            (new BlockTraverser($visitor))->traverse($root);
            $this->fail('The visitor exception should propagate');
        } catch (\RuntimeException $exception) {
            $this->assertSame($boom, $exception);
        }

        // root, group, columns and column were all locked when the paragraph hook threw.
        $this->assertEveryLevelOfNestedCanChange($root);
    }

    /**
     * @return \Iterator<string, array{string}>
     */
    public static function throwingHookProvider(): \Iterator
    {
        yield 'enter()' => ['enter'];
        yield 'leave()' => ['leave'];
    }

    public function testEveryLockedListIsReleasedWhenANestedTraversalThrows(): void
    {
        $boom = new \RuntimeException('boom');
        $inner = $this->logger(enter: static function (BlockNode $block) use ($boom): null {
            if ($block->getBlockName() === 'core/paragraph') {
                throw $boom;
            }

            return null;
        });
        $outer = $this->logger(enter: static function (BlockNode $block) use ($inner): null {
            if ($block->getBlockName() === 'core/column') {
                $root = $block->getParent()?->getParent()?->getParent();
                Assert::assertInstanceOf(BlockNode::class, $root);
                (new BlockTraverser($inner))->traverse($root);
            }

            return null;
        });
        $root = BlockNode::createRoot(self::NESTED);

        try {
            (new BlockTraverser($outer))->traverse($root);
            $this->fail('The nested visitor exception should propagate through the outer pass');
        } catch (\RuntimeException $exception) {
            $this->assertSame($boom, $exception);
        }

        $this->assertNotContains('leave core/column', $outer->log);
        // root, group and columns were locked twice, by both passes, and column once.
        $this->assertEveryLevelOfNestedCanChange($root);
    }

    public function testANestedTraversalOfAnAncestorCannotChangeIt(): void
    {
        $inner = $this->logger(leave: static fn (BlockNode $block): ?Traversal => $block->getBlockName() === 'core/heading' ? Traversal::Remove : null);
        $outer = $this->logger(enter: static function (BlockNode $block) use ($inner): null {
            $root = $block->getParent();
            if ($root?->isRoot() === true && $block->getBlockName() === 'core/group') {
                (new BlockTraverser($inner))->traverse($root);
            }

            return null;
        });

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Cannot change the children of "@root"');

        (new BlockTraverser($outer))->traverse(self::TWO_TOP_LEVEL);
    }

    public function testATraverserSurvivesSerialization(): void
    {
        $traverser = \unserialize(\serialize(new BlockTraverser()));

        $this->assertInstanceOf(BlockTraverser::class, $traverser);
        $this->assertSame('<!-- wp:paragraph /-->', (string) $traverser->traverse('<!-- wp:paragraph /-->'));
    }

    public function testEachPassIsWrappedInBeforeAndAfterTraverse(): void
    {
        $first = $this->logger();
        $second = $this->logger();

        (new BlockTraverser($first, $second))->traverse('<!-- wp:paragraph /-->');

        $this->assertSame(['before @root', 'enter core/paragraph', 'leave core/paragraph', 'after @root'], $first->log);
        $this->assertSame($first->log, $second->log);
    }

    public function testAfterTraverseSeesTheMutatedRootAndRunsAfterAStop(): void
    {
        $seen = null;
        $visitor = new RecordingVisitor(
            static fn (): Traversal => Traversal::Stop,
            null,
            onAfterTraverse: static function (BlockNode $root) use (&$seen): void {
                $seen = $root;
            },
        );
        $root = BlockNode::createRoot(self::TWO_TOP_LEVEL);

        (new BlockTraverser($visitor))->traverse($root);

        $this->assertSame($root, $seen);
        $this->assertSame(['before @root', 'enter core/group', 'after @root'], $visitor->log);
    }

    public function testAfterTraverseIsSkippedWhenAHookThrows(): void
    {
        $visitor = $this->logger(enter: static function (): never {
            throw new \RuntimeException('boom');
        });

        try {
            (new BlockTraverser($visitor))->traverse('<!-- wp:paragraph /-->');
            $this->fail('The visitor exception should propagate');
        } catch (\RuntimeException) {
        }

        $this->assertSame(['before @root', 'enter core/paragraph'], $visitor->log);
    }

    public function testAReadOnlyNestedTraversalOfAnAncestorCompletes(): void
    {
        $inner = $this->logger();
        $outer = $this->logger(enter: static function (BlockNode $block) use ($inner): null {
            $root = $block->getParent();
            if ($root?->isRoot() === true && $block->getBlockName() === 'core/group') {
                (new BlockTraverser($inner))->traverse($root);
            }

            return null;
        });

        (new BlockTraverser($outer))->traverse(self::TWO_TOP_LEVEL);

        $this->assertContains('leave core/heading', $inner->log);
    }

    public function testANestedTraversalOfAnAncestorCanReturnTheCurrentNodeAloneInAList(): void
    {
        $inner = $this->logger(leave: static fn (BlockNode $block): array => [$block]);
        $outer = $this->logger(enter: static function (BlockNode $block) use ($inner): null {
            $root = $block->getParent();
            if ($root?->isRoot() === true && $block->getBlockName() === 'core/group') {
                (new BlockTraverser($inner))->traverse($root);
            }

            return null;
        });

        $root = (new BlockTraverser($outer))->traverse(self::TWO_TOP_LEVEL);

        $this->assertContains('leave core/heading', $inner->log);
        $this->assertSame(self::TWO_TOP_LEVEL, (string) $root);
    }

    public function testANestedTraversalOfTheCurrentNodeCanChangeIt(): void
    {
        $inner = $this->logger(leave: static fn (BlockNode $block): ?Traversal => \str_contains($block->getInnerHTML(), '<p>A</p>') ? Traversal::Remove : null);
        $outer = $this->logger(enter: static function (BlockNode $block) use ($inner): null {
            if ($block->getBlockName() === 'core/group') {
                (new BlockTraverser($inner))->traverseChildren($block);
            }

            return null;
        });

        $root = (new BlockTraverser($outer))->traverse(self::GROUP);

        $this->assertCount(1, $root->getInnerBlocks()[0]->getInnerBlocks());
    }

    // ------------------------------------------------------------------
    //  A block appears once
    // ------------------------------------------------------------------

    public function testLeaveCannotReturnTheNodeBothWrappedAndAsItself(): void
    {
        $visitor = $this->logger(leave: static fn (BlockNode $block): ?array => $block->getBlockName() === 'core/paragraph'
            ? [BlockNode::wrap($block, 'core/column'), $block]
            : null);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Cannot replace block "core/paragraph" under "core/group" by nodes that list or hold it 2 times');

        (new BlockTraverser($visitor))->traverse(self::GROUP);
    }

    public function testLeaveCannotReturnTheNodeInsideTwoWrappers(): void
    {
        $visitor = $this->logger(leave: static fn (BlockNode $block): ?array => $block->getBlockName() === 'core/paragraph'
            ? [BlockNode::wrap($block, 'core/a'), BlockNode::wrap($block, 'core/b')]
            : null);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Cannot replace block "core/paragraph" under "core/group" by nodes that list or hold it 2 times');

        (new BlockTraverser($visitor))->traverse(self::GROUP);
    }

    public function testLeaveCanReturnTheWrappedNodeAmongNewSiblings(): void
    {
        $visitor = $this->logger(leave: static fn (BlockNode $block): ?array => $block->getBlockName() === 'core/paragraph'
            ? [new BlockNode('core/before'), BlockNode::wrap($block, 'core/column'), new BlockNode('core/after')]
            : null);

        $root = (new BlockTraverser($visitor))->traverse(self::GROUP);
        $group = $root->getInnerBlocks()[0];

        $this->assertSame(
            ['core/before', 'core/column', 'core/after', 'core/before', 'core/column', 'core/after'],
            \array_map(static fn (BlockNode $block): ?string => $block->getBlockName(), $group->getInnerBlocks()),
        );
        $column = $group->getInnerBlocks()[1];
        $this->assertSame($column, $column->getInnerBlocks()[0]->getParent());
        $this->assertSame(2, \substr_count((string) $root, '<p>A</p>') + \substr_count((string) $root, '<p>B</p>'));
    }

    public function testEnterCannotReturnAWrapperOfTheCurrentNode(): void
    {
        $visitor = $this->logger(enter: static fn (BlockNode $block): ?BlockNode => $block->getBlockName() === 'core/paragraph'
            ? BlockNode::wrap($block, 'core/column')
            : null);
        $root = BlockNode::createRoot(self::GROUP);
        $before = (string) $root;

        try {
            (new BlockTraverser($visitor))->traverse($root);
            $this->fail('The wrapper was accepted.');
        } catch (LogicException $exception) {
            $this->assertStringContainsString(
                'enter() cannot return a node that holds the current one ("core/paragraph" inside "core/column")',
                $exception->getMessage(),
            );
        }

        $this->assertSame($before, (string) $root);
        $this->assertSame(['enter core/group', 'enter core/paragraph'], \array_slice($visitor->log, 1));
    }

    public function testEnterCannotReturnANodeHoldingTheCurrentOneDeeper(): void
    {
        $visitor = $this->logger(enter: static fn (BlockNode $block): ?BlockNode => $block->getBlockName() === 'core/paragraph'
            ? BlockNode::wrap(BlockNode::wrap($block, 'core/column'), 'core/columns')
            : null);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('("core/paragraph" inside "core/columns")');

        (new BlockTraverser($visitor))->traverse(self::GROUP);
    }

    // ------------------------------------------------------------------
    //  Siblings
    // ------------------------------------------------------------------

    public function testAChangeInsideASiblingStillToVisitIsNotRejectedAndIsVisitedAsChanged(): void
    {
        $visitor = $this->logger(enter: static function (BlockNode $block): null {
            $parent = $block->getParent();
            if ($parent?->isRoot() === true && $parent->indexOf($block) === 0) {
                $parent->getInnerBlocks()[1]->removeInnerBlockAt(0);
            }

            return null;
        });

        $root = (new BlockTraverser($visitor))->traverse(self::GROUP . self::GROUP);

        $this->assertCount(3, \array_keys($visitor->log, 'enter core/paragraph', true));
        $this->assertCount(1, $root->getInnerBlocks()[1]->getInnerBlocks());
    }

    public function testAChangeInsideASiblingAlreadyVisitedIsNotVisitedAgain(): void
    {
        $visitor = $this->logger(enter: static function (BlockNode $block): null {
            $parent = $block->getParent();
            if ($parent?->isRoot() === true && $parent->indexOf($block) === 1) {
                $parent->getInnerBlocks()[0]->appendInnerBlock(new BlockNode('core/late'));
            }

            return null;
        });

        $root = (new BlockTraverser($visitor))->traverse(self::GROUP . self::GROUP);

        $this->assertNotContains('enter core/late', $visitor->log);
        $this->assertCount(3, $root->getInnerBlocks()[0]->getInnerBlocks());
    }

    // ------------------------------------------------------------------
    //  Nodes returned from enter()
    // ------------------------------------------------------------------

    /**
     * @param Closure(BlockNode): ?BlockNode $ancestor
     */
    #[DataProvider('ancestorProvider')]
    public function testEnterReturningAnAncestorIsRejectedBeforeAnythingChanges(Closure $ancestor, string $holder): void
    {
        $root = BlockNode::createRoot(self::GROUP);
        $group = $root->getInnerBlocks()[0];
        $children = $group->getInnerBlocks();
        $visitor = $this->logger(enter: static fn (BlockNode $block): ?BlockNode => \str_contains($block->getInnerHTML(), '<p>A</p>') ? $ancestor($block) : null);

        try {
            (new BlockTraverser($visitor))->traverse($root);
            $this->fail('Returning an ancestor from enter() should be rejected');
        } catch (LogicException $exception) {
            $this->assertStringContainsString(\sprintf('enter() cannot return a node that holds the current one ("core/paragraph" inside "%s")', $holder), $exception->getMessage());
        }

        $this->assertSame([$group], $root->getInnerBlocks());
        $this->assertSame($children, $group->getInnerBlocks());
        $this->assertSame($group, $children[0]->getParent());
        $this->assertSame(self::GROUP, (string) $root);
    }

    /**
     * @return \Iterator<string, array{Closure(BlockNode): ?BlockNode, string}>
     */
    public static function ancestorProvider(): \Iterator
    {
        yield 'the parent' => [static fn (BlockNode $block): ?BlockNode => $block->getParent(), 'core/group'];
        yield 'the traversal root' => [static fn (BlockNode $block): ?BlockNode => $block->getParent()?->getParent(), '@root'];
    }

    public function testEnterReturningAChildOfTheGrandparentIsRejectedBeforeAnythingChanges(): void
    {
        $root = BlockNode::createRoot(self::TWO_TOP_LEVEL);
        $group = $root->getInnerBlocks()[0];
        $children = $group->getInnerBlocks();
        $heading = $root->getInnerBlocks()[2];
        $visitor = $this->logger(enter: static fn (BlockNode $block): ?BlockNode => \str_contains($block->getInnerHTML(), '<p>A</p>') ? $heading : null);

        try {
            (new BlockTraverser($visitor))->traverse($root);
            $this->fail('Taking a child from the locked grandparent should be rejected');
        } catch (LogicException $exception) {
            $this->assertStringContainsString('enter() cannot return a node the tree already holds elsewhere ("core/heading" under "@root")', $exception->getMessage());
        }

        $this->assertSame($children, $group->getInnerBlocks());
        $this->assertSame($group, $children[0]->getParent());
        $this->assertSame($root, $heading->getParent());
        $this->assertSame(self::TWO_TOP_LEVEL, (string) $root);
    }

    public function testEnterReturningANodeOfAnotherTreeMovesItHere(): void
    {
        $other = BlockNode::createRoot('<!-- wp:quote --><blockquote><!-- wp:list --><ul><!-- wp:list-item --><li>i</li><!-- /wp:list-item --></ul><!-- /wp:list --></blockquote><!-- /wp:quote -->');
        $quote = $other->getInnerBlocks()[0];
        $list = $quote->getInnerBlocks()[0];
        $root = BlockNode::createRoot(self::GROUP);
        $group = $root->getInnerBlocks()[0];
        $a = $group->getInnerBlocks()[0];
        $visitor = $this->logger(enter: static fn (BlockNode $block): ?BlockNode => $block === $a ? $list : null);

        (new BlockTraverser($visitor))->traverse($root);

        $this->assertSame([$list, $group->getInnerBlocks()[1]], $group->getInnerBlocks());
        $this->assertSame($group, $list->getParent());
        $this->assertNull($a->getParent());
        $this->assertSame([], $quote->getInnerBlocks());
        $this->assertSame('<!-- wp:quote --><blockquote></blockquote><!-- /wp:quote -->', (string) $other);
        $this->assertSame(<<<'HTML'
<!-- wp:group -->
<div class="wp-block-group"><!-- wp:list --><ul><!-- wp:list-item --><li>i</li><!-- /wp:list-item --></ul><!-- /wp:list -->

<!-- wp:paragraph -->
<p>B</p>
<!-- /wp:paragraph --></div>
<!-- /wp:group -->
HTML
, (string) $root);
        $this->assertSame([
            'before @root',
            'enter core/group',
            'enter core/paragraph',
            'enter core/list-item',
            'leave core/list-item',
            'leave core/list',
            'enter core/paragraph',
            'leave core/paragraph',
            'leave core/group',
            'after @root',
        ], $visitor->log);
    }

    public function testANestedTraversalOfAnAncestorCannotReplaceANodeFromEnter(): void
    {
        $root = BlockNode::createRoot(self::TWO_TOP_LEVEL);
        $heading = $root->getInnerBlocks()[2];
        $inner = $this->logger(enter: static fn (BlockNode $block): ?BlockNode => $block === $heading ? new BlockNode('core/separator') : null);
        $outer = $this->logger(enter: static function (BlockNode $block) use ($root, $inner): null {
            if (\str_contains($block->getInnerHTML(), '<p>A</p>')) {
                (new BlockTraverser($inner))->traverse($root);
            }

            return null;
        });

        try {
            (new BlockTraverser($outer))->traverse($root);
            $this->fail('The nested pass should not change a list the outer pass is visiting');
        } catch (LogicException $exception) {
            $this->assertStringContainsString('Cannot change the children of "@root" while a visitor is visiting them', $exception->getMessage());
        }

        $this->assertSame($root, $heading->getParent());
        $this->assertSame(self::TWO_TOP_LEVEL, (string) $root);
    }

    // ------------------------------------------------------------------
    //  Stop with pending replacements
    // ------------------------------------------------------------------

    public function testStopAtDepthAppliesThePendingReplacementsOfEveryListAndEndsOnlyThisPass(): void
    {
        $stopping = $this->logger(
            enter: static fn (BlockNode $block): ?Traversal => $block->getInnerHTML() === '<div class="wp-block-column">2</div>' ? Traversal::Stop : null,
            leave: static fn (BlockNode $block): BlockNode|Traversal|null => match (true) {
                $block->getBlockName() === 'core/heading' => Traversal::Remove,
                $block->getInnerHTML() === '<p>A</p>' => new BlockNode('core/separator', [], [], ['<hr/>']),
                $block->getInnerHTML() === '<div class="wp-block-column">1</div>' => BlockNode::wrap($block, 'core/cover', [], '<div class="cover">', '</div>'),
                default => null,
            },
        );
        $following = $this->logger();

        $root = (new BlockTraverser($stopping, $following))->traverse(self::PENDING_AT_EVERY_LEVEL);

        $this->assertSame(
            '<!-- wp:group --><div class="wp-block-group"><!-- wp:separator --><hr/><!-- /wp:separator --><!-- wp:columns --><div class="wp-block-columns">'
            . '<!-- wp:cover --><div class="cover"><!-- wp:column --><div class="wp-block-column">1</div><!-- /wp:column --></div><!-- /wp:cover -->'
            . '<!-- wp:column --><div class="wp-block-column">2</div><!-- /wp:column --></div><!-- /wp:columns -->'
            . '<!-- wp:paragraph --><p>B</p><!-- /wp:paragraph --></div><!-- /wp:group --><!-- wp:quote --><blockquote>Q</blockquote><!-- /wp:quote -->',
            (string) $root,
        );
        $this->assertSame([
            'before @root',
            'enter core/heading',
            'leave core/heading',
            'enter core/group',
            'enter core/paragraph',
            'leave core/paragraph',
            'enter core/columns',
            'enter core/column',
            'leave core/column',
            'enter core/column',
            'after @root',
        ], $stopping->log);
        $this->assertSame([
            'before @root',
            'enter core/group',
            'enter core/separator',
            'leave core/separator',
            'enter core/columns',
            'enter core/cover',
            'enter core/column',
            'leave core/column',
            'leave core/cover',
            'enter core/column',
            'leave core/column',
            'leave core/columns',
            'enter core/paragraph',
            'leave core/paragraph',
            'leave core/group',
            'enter core/quote',
            'leave core/quote',
            'after @root',
        ], $following->log);
    }

    // ------------------------------------------------------------------
    //  Unwrapping from leave()
    // ------------------------------------------------------------------

    public function testLeaveCanUnwrapANodeIntoItsChildren(): void
    {
        $root = BlockNode::createRoot(self::GROUP);
        $group = $root->getInnerBlocks()[0];
        [$a, $b] = $group->getInnerBlocks();
        $visitor = $this->logger(leave: static fn (BlockNode $block): ?array => $block === $group ? $block->getInnerBlocks() : null);

        (new BlockTraverser($visitor))->traverse($root);

        $this->assertSame([$a, $b], $root->getInnerBlocks());
        $this->assertSame($root, $a->getParent());
        $this->assertSame($root, $b->getParent());
        $this->assertSame(0, $a->getDepth());
        $this->assertNull($group->getParent());
        $this->assertSame([], $group->getInnerBlocks());
        $this->assertSame(<<<'HTML'
<!-- wp:paragraph -->
<p>A</p>
<!-- /wp:paragraph --><!-- wp:paragraph -->
<p>B</p>
<!-- /wp:paragraph -->
HTML
, (string) $root);
    }

    // ------------------------------------------------------------------
    //  Copies made from a hook
    // ------------------------------------------------------------------

    /**
     * @param Closure(BlockNode): BlockNode $copy
     */
    #[DataProvider('copyProvider')]
    public function testACopyOfALockedAncestorMadeInAHookIsDetachedAndUnlocked(Closure $copy): void
    {
        $copies = [];
        $visitor = $this->logger(enter: static function (BlockNode $block) use ($copy, &$copies): null {
            $group = $block->getParent();
            if ($group instanceof BlockNode && \str_contains($block->getInnerHTML(), '<p>A</p>')) {
                $copies[] = $copy($group);
            }

            return null;
        });
        $root = (new BlockTraverser($visitor))->traverse(self::GROUP);

        $this->assertCount(1, $copies);
        [$groupCopy] = $copies;
        $this->assertNull($groupCopy->getParent());
        $this->assertNotSame($root->getInnerBlocks()[0], $groupCopy);
        $groupCopy->appendInnerBlock(new BlockNode('core/separator'));
        $groupCopy->removeInnerBlockAt(0);
        $this->assertSame(['core/paragraph', 'core/separator'], \array_map(static fn (BlockNode $block): ?string => $block->getBlockName(), $groupCopy->getInnerBlocks()));
        $this->assertSame(self::GROUP, (string) $root);
    }

    /**
     * @param Closure(BlockNode): BlockNode $copy
     */
    #[DataProvider('copyProvider')]
    public function testACopyMadeInLeaveCanReplaceTheNode(Closure $copy): void
    {
        $root = BlockNode::createRoot(self::GROUP);
        $group = $root->getInnerBlocks()[0];
        $visitor = $this->logger(leave: static fn (BlockNode $block): ?BlockNode => $block === $group ? $copy($block)->setAttribute('copied', true) : null);

        (new BlockTraverser($visitor))->traverse($root);

        $groupCopy = $root->getInnerBlocks()[0];
        $this->assertNotSame($group, $groupCopy);
        $this->assertSame($root, $groupCopy->getParent());
        $this->assertNull($group->getParent());
        $this->assertCount(2, $group->getInnerBlocks(), 'the original keeps its own children');
        foreach ($groupCopy->getInnerBlocks() as $child) {
            $this->assertSame($groupCopy, $child->getParent());
            $this->assertNotContains($child, $group->getInnerBlocks());
        }
        $this->assertSame(\str_replace('<!-- wp:group -->', '<!-- wp:group {"copied":true} -->', self::GROUP), (string) $root);
    }

    /**
     * @return \Iterator<string, array{Closure(BlockNode): BlockNode}>
     */
    public static function copyProvider(): \Iterator
    {
        yield 'clone' => [static fn (BlockNode $block): BlockNode => clone $block];
        yield 'serialize' => [static function (BlockNode $block): BlockNode {
            $copy = \unserialize(\serialize($block));
            Assert::assertInstanceOf(BlockNode::class, $copy);

            return $copy;
        },];
    }

    // ------------------------------------------------------------------
    //  Reparse after a mutating pass
    // ------------------------------------------------------------------

    public function testATreeMutatedByAVisitorReparsesToTheSameShape(): void
    {
        $visitor = $this->logger(leave: static fn (BlockNode $block): BlockNode|array|Traversal|null => match (true) {
            $block->getBlockName() === 'core/paragraph' => BlockNode::wrap($block, 'core/group', ['wrapped' => true], '<div class="wp-block-group">', '</div>'),
            $block->getBlockName() === 'core/heading' => [$block, new BlockNode('core/separator', [], [], ['<hr class="wp-block-separator"/>'])],
            // Nested only: a top-level removal leaves two freeform runs side by side, which a
            // reparse reads back as one.
            \in_array($block->getBlockName(), ['core/image', 'core/spacer'], true) && $block->getDepth() > 0 => Traversal::Remove,
            default => null,
        });
        $root = BlockNode::createRoot(self::fixture('demo.html'));
        $before = $this->shape($root);

        (new BlockTraverser($visitor))->traverse($root);

        $after = $this->shape($root);
        $this->assertNotSame($before, $after, 'the pass changed the structure');
        $this->assertStringNotContainsString('<!-- wp:image', (string) $root);
        $this->assertStringContainsString('<!-- wp:group {"wrapped":true} -->', (string) $root);

        $reparsed = BlockNode::createRoot((string) $root);

        $this->assertSame($after, $this->shape($reparsed));
        $this->assertSame((string) $root, (string) $reparsed);
    }

    // ------------------------------------------------------------------
    //  Where a traversal starts
    // ------------------------------------------------------------------

    public function testTraverseRefusesANodeThatIsNotARoot(): void
    {
        $visitor = $this->logger();
        $block = BlockNode::createFromString(self::HEADING);

        try {
            (new BlockTraverser($visitor))->traverse($block);
            $this->fail('A block was taken for a document.');
        } catch (InvalidArgumentException $exception) {
            $this->assertStringContainsString('traverse() takes a document root and block "core/heading" is not one', $exception->getMessage());
        }

        $this->assertSame([], $visitor->log);
    }

    public function testASingleBlockIsVisitedOnceMadeIntoARoot(): void
    {
        $visitor = $this->logger(leave: static fn (BlockNode $block): BlockNode => $block->setAttribute('level', 3));
        $block = BlockNode::createFromString(self::HEADING);

        $root = (new BlockTraverser($visitor))->traverse(BlockNode::createRoot([$block]));

        $this->assertSame(['before @root', 'enter core/heading', 'leave core/heading', 'after @root'], $visitor->log);
        $this->assertSame([$block], $root->getInnerBlocks());
        $this->assertSame(3, $block->getAttribute('level'));
    }

    public function testTraverseChildrenVisitsTheInnerBlocksOfANodeAndNotTheNode(): void
    {
        $visitor = $this->logger();
        $group = BlockNode::createFromString(self::GROUP);

        $returned = (new BlockTraverser($visitor))->traverseChildren($group);

        $this->assertSame($group, $returned);
        $this->assertSame([
            'before core/group',
            'enter core/paragraph',
            'leave core/paragraph',
            'enter core/paragraph',
            'leave core/paragraph',
            'after core/group',
        ], $visitor->log);
    }

    public function testTraverseChildrenAppliesWhatLeaveReturnsToTheNode(): void
    {
        $visitor = $this->logger(leave: static fn (BlockNode $block): ?Traversal => \str_contains($block->getInnerHTML(), '<p>A</p>') ? Traversal::Remove : null);
        $root = BlockNode::createRoot(self::GROUP);
        $group = $root->getInnerBlocks()[0];

        (new BlockTraverser($visitor))->traverseChildren($group);

        $this->assertCount(1, $group->getInnerBlocks());
        $this->assertStringNotContainsString('<p>A</p>', (string) $root);
        $this->assertStringContainsString('<p>B</p>', (string) $root);
    }

    public function testTheTopLevelBlocksCanBeChangedBeforeAndAfterAPass(): void
    {
        $visitor = new class extends AbstractBlockVisitor {
            public function beforeTraverse(BlockNode $root): void
            {
                $root->prependInnerBlock(new BlockNode('core/first'));
            }

            public function afterTraverse(BlockNode $root): void
            {
                $root->appendInnerBlock(new BlockNode('core/last'));
            }
        };

        $root = (new BlockTraverser($visitor))->traverse(self::HEADING);

        $this->assertSame(
            ['core/first', 'core/heading', 'core/last'],
            \array_map(static fn (BlockNode $block): ?string => $block->getBlockName(), $root->getInnerBlocks()),
        );
    }

    // ------------------------------------------------------------------
    //  Depth
    // ------------------------------------------------------------------

    public function testADocumentAsDeepAsTheLimitIsVisitedToTheBottom(): void
    {
        $markup = \str_repeat('<!-- wp:group -->', BlockNode::MAX_DEPTH) . 'x' . \str_repeat('<!-- /wp:group -->', BlockNode::MAX_DEPTH);
        $visitor = $this->logger();

        $root = (new BlockTraverser($visitor))->traverse($markup);

        $this->assertCount(BlockNode::MAX_DEPTH, \array_keys($visitor->log, 'enter core/group', true));
        $this->assertCount(BlockNode::MAX_DEPTH, \array_keys($visitor->log, 'leave core/group', true));
        $this->assertSame($markup, (string) $root);
    }

    public function testABlockAsDeepAsTheLimitIsWrittenToADocumentAndVisited(): void
    {
        $markup = \str_repeat('<!-- wp:group -->', BlockNode::MAX_DEPTH) . 'x' . \str_repeat('<!-- /wp:group -->', BlockNode::MAX_DEPTH);
        $block = BlockNode::createFromString($markup);

        $fromMarkup = $this->logger();
        $root = (new BlockTraverser($fromMarkup))->traverse(BlockNode::createRoot((string) $block));

        $this->assertSame($markup, (string) $root);
        $this->assertCount(BlockNode::MAX_DEPTH, \array_keys($fromMarkup->log, 'leave core/group', true));

        $asIs = $this->logger();
        $root = (new BlockTraverser($asIs))->traverse(BlockNode::createRoot([$block]));

        $this->assertSame($markup, (string) $root);
        $this->assertCount(BlockNode::MAX_DEPTH, \array_keys($asIs->log, 'leave core/group', true));
    }

    public function testAVisitorNestingWithoutEndIsStoppedAtTheLimit(): void
    {
        $root = BlockNode::createRoot(self::HEADING);
        $visitor = $this->logger(enter: static fn (BlockNode $block): BlockNode => new BlockNode('core/group', [], [clone $block]));

        try {
            (new BlockTraverser($visitor))->traverse($root);
            $this->fail('The traversal went past the limit.');
        } catch (LogicException $exception) {
            $this->assertStringContainsString(\sprintf('Cannot visit blocks nested more than 1000 levels deep in the pass of %s', RecordingVisitor::class), $exception->getMessage());
        }

        $this->assertCount(BlockNode::MAX_DEPTH, \array_keys($visitor->log, 'enter core/heading', true));

        // Every lock is released, and the tree is still shallow enough to be written.
        $root->appendInnerBlock(new BlockNode('core/late'));

        $this->assertStringEndsWith('<!-- wp:late /-->', (string) $root);
    }

    public function testATreeAssembledDeeperThanTheLimitIsNotVisitedPastIt(): void
    {
        $root = new BlockNode('core/group');
        $bottom = $root;
        for ($level = 0; $level <= BlockNode::MAX_DEPTH; $level++) {
            $child = new BlockNode('core/group');
            $bottom->appendInnerBlock($child);
            $bottom = $child;
        }
        $visitor = $this->logger();

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage(\sprintf('Cannot visit blocks nested more than 1000 levels deep in the pass of %s', RecordingVisitor::class));

        (new BlockTraverser($visitor))->traverseChildren($root);
    }

    // ------------------------------------------------------------------
    //  Helpers
    // ------------------------------------------------------------------

    private function logger(?Closure $enter = null, ?Closure $leave = null): RecordingVisitor
    {
        return new RecordingVisitor($enter, $leave);
    }

    /**
     * A tree built from `GROUP` and a wrapper of its first paragraph, built from `leave()` and
     * not returned.
     *
     * @return array{BlockNode, BlockNode, BlockNode, BlockNode} The root, the group, the paragraph and the wrapper.
     */
    private function keptWrapper(): array
    {
        $root = BlockNode::createRoot(self::GROUP);
        $group = $root->getInnerBlocks()[0];
        $a = $group->getInnerBlocks()[0];
        $kept = null;
        $visitor = $this->logger(leave: static function (BlockNode $block) use ($a, &$kept): null {
            if ($block === $a) {
                $kept = BlockNode::wrap($block, 'core/cover', [], '<section>', '</section>');
            }

            return null;
        });
        (new BlockTraverser($visitor))->traverse($root);
        $this->assertInstanceOf(BlockNode::class, $kept);

        return [$root, $group, $a, $kept];
    }

    /**
     * Block names and nesting at every level, freeform nodes included.
     *
     * @return list<array{string|null, list<mixed>}>
     */
    private function shape(BlockNode $node): array
    {
        return \array_map(fn (BlockNode $child): array => [$child->getBlockName(), $this->shape($child)], $node->getInnerBlocks());
    }

    /**
     * Changes the children list at every level of a tree built from `NESTED`.
     */
    private function assertEveryLevelOfNestedCanChange(BlockNode $root): void
    {
        $group = $root->getInnerBlocks()[0];
        $columns = $group->getInnerBlocks()[0];
        $column = $columns->getInnerBlocks()[0];

        $root->appendInnerBlock(new BlockNode('core/late'));
        $group->appendInnerBlock(new BlockNode('core/spacer'));
        $columns->appendInnerBlock(new BlockNode('core/column'));
        $column->removeInnerBlockAt(0);

        $names = static fn (BlockNode $node): array => \array_map(static fn (BlockNode $block): ?string => $block->getBlockName(), $node->getInnerBlocks());
        $this->assertSame(['core/group', 'core/late'], $names($root));
        $this->assertSame(['core/columns', 'core/spacer'], $names($group));
        $this->assertSame(['core/column', 'core/column'], $names($columns));
        $this->assertSame([], $column->getInnerBlocks());
    }

    /**
     * Times one traversal of a root holding a group with the given number of paragraphs.
     *
     * @param (Closure(BlockNode): void)|null $check Run on the root after the traversal, untimed.
     */
    private function timeTraversalOfAWideGroup(RecordingVisitor $visitor, int $children, ?Closure $check = null): float
    {
        $root = BlockNode::createRoot('');
        $root->appendInnerBlock(BlockNode::create([
            'blockName' => 'core/group',
            'innerBlocks' => \array_fill(0, $children, ['blockName' => 'core/paragraph', 'innerContent' => ['<p>x</p>']]),
            'innerContent' => ['<div class="wp-block-group">', '</div>'],
        ]));

        $start = self::cpuTime();
        (new BlockTraverser($visitor))->traverse($root);
        $elapsed = self::cpuTime() - $start;

        if ($check instanceof Closure) {
            $check($root);
        }

        return $elapsed;
    }

    private function prioritized(int $priority, ?Closure $onEnter = null): RecordingVisitor
    {
        return new RecordingVisitor($onEnter, null, $priority);
    }
}
