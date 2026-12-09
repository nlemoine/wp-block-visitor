<?php

declare(strict_types=1);

namespace n5s\BlockVisitor\Visitor;

use n5s\BlockVisitor\BlockNode;

/**
 * Visits every node of a block tree in document order.
 *
 * Mutating the current node and its own subtree in place is always allowed.
 * Structural changes to the current node itself go through a return value: `leave()`
 * can replace, remove, expand or wrap it, `enter()` can only replace it.
 *
 * A returned node is a new one, a copy, a block of another tree or a block from below
 * the current node. A node the tree already holds anywhere else is rejected: returning
 * it would move it, and the place it leaves would lose it without an error, which is
 * what returning one prepared node for several blocks would do.
 *
 * Ancestors and siblings must never be mutated from a visitor. The traverser enforces
 * the part that would break the pass: it rejects any change to the children list of an
 * ancestor, which is the list the siblings are in, as it rejects a returned node that is
 * an ancestor or a sibling of the current one. The inside of a sibling is not watched:
 * a change made there is not rejected, a sibling still to visit is visited as changed,
 * and one already visited is not visited again.
 *
 * An exception thrown from a hook propagates and leaves the tree in an undefined state.
 */
interface BlockVisitorInterface
{
    /**
     * Called once before this visitor's pass over the tree, with the node the traversal starts
     * from: the root of the document, or the node `traverseChildren()` was given. The place to
     * reset state kept between documents. The children of that node are not locked by this pass
     * yet, so they can be changed here, unless an outer pass is visiting them.
     */
    public function beforeTraverse(BlockNode $root): void;

    /**
     * Called once after this visitor's pass over the tree, with the node it started from as the
     * pass left it. Its children are no longer locked by this pass, so they can be changed here,
     * unless an outer pass is visiting them.
     * Also called when the pass ended with `Traversal::Stop`, not when a hook threw.
     */
    public function afterTraverse(BlockNode $root): void;

    /**
     * Called before the children of the node are visited.
     *
     * Children added to the node here will be visited. So are the children of a node
     * returned here, which is why it cannot hold the current node: returning
     * `BlockNode::wrap($block, ...)` would visit `$block` again and wrap it forever, so
     * the traverser rejects it. Wrap from `leave()` instead.
     *
     * @return BlockNode|Traversal::SkipChildren|Traversal::Stop|null `null` to do nothing, a node to
     *                                                              replace the current one (its
     *                                                              children are then visited),
     *                                                              `Traversal::SkipChildren` or
     *                                                              `Traversal::Stop`.
     */
    public function enter(BlockNode $block): BlockNode|Traversal|null;

    /**
     * Called after the children of the node have been visited.
     *
     * Children added to the node here will not be visited.
     *
     * @return BlockNode|list<BlockNode>|Traversal::Remove|Traversal::Stop|null `null` to do nothing, a
     *                                                                        node to replace the
     *                                                                        current one, a list of
     *                                                                        nodes to replace it by
     *                                                                        zero or more siblings,
     *                                                                        `Traversal::Remove` or
     *                                                                        `Traversal::Stop`.
     */
    public function leave(BlockNode $block): BlockNode|array|Traversal|null;
}
