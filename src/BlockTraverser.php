<?php

declare(strict_types=1);

namespace n5s\BlockVisitor;

use n5s\BlockVisitor\Exception\InvalidArgumentException;
use n5s\BlockVisitor\Exception\LogicException;
use n5s\BlockVisitor\Visitor\BlockVisitorInterface;
use n5s\BlockVisitor\Visitor\PrioritizedVisitorInterface;
use n5s\BlockVisitor\Visitor\Traversal;

/**
 * Applies visitors to a block tree.
 *
 * Each visitor gets its own full pass over the tree, in priority order then
 * registration order, so a visitor sees the result of the previous ones. A pass
 * is wrapped in `beforeTraverse()` and `afterTraverse()`, both given the node the
 * traversal started from. Within a pass, nodes are visited depth-first in document
 * order: `enter()` before the children, `leave()` after them. The node the traversal
 * started from is never visited itself.
 */
final readonly class BlockTraverser
{
    /**
     * @var list<BlockVisitorInterface>
     */
    private array $visitors;

    public function __construct(BlockVisitorInterface ...$visitors)
    {
        $this->visitors = $this->sortByPriority(\array_values($visitors));
    }

    /**
     * @return list<BlockVisitorInterface>
     */
    public function getVisitors(): array
    {
        return $this->visitors;
    }

    /**
     * Traverses a document and returns its (mutated) root.
     *
     * Every block of the document is visited. The root is not: it is not a block. Its children
     * list is locked during each pass like any other, so a visitor changes the top-level blocks
     * through what `leave()` returns, or directly from `beforeTraverse()` and `afterTraverse()`,
     * where nothing is locked. If a visitor throws, the tree is left in an undefined state:
     * discard it.
     *
     * @param string|BlockNode $root The markup of a document, or a root from `BlockNode::createRoot()`.
     *
     * @throws InvalidArgumentException When the node is not a root: it would not be visited itself.
     * @throws LogicException When a visitor breaks the contract of `BlockVisitorInterface`, or
     *                        when the blocks are nested deeper than `BlockNode::MAX_DEPTH`.
     */
    public function traverse(string|BlockNode $root): BlockNode
    {
        $root = $root instanceof BlockNode ? $root : BlockNode::createRoot($root);
        if (!$root->isRoot()) {
            // phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped
            throw new InvalidArgumentException(\sprintf(
                'traverse() takes a document root and block "%s" is not one: it would not be visited itself. Give it to BlockNode::createRoot([$block]) when it has no parent, or call traverseChildren() to visit its inner blocks only.',
                $root->getBlockName() ?? '(freeform)',
            ));
            // phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
        }

        return $this->traverseChildren($root);
    }

    /**
     * Traverses the inner blocks of a node, at every depth, and returns the node.
     *
     * The node itself is not visited: no hook is called for it, and it is what `beforeTraverse()`
     * and `afterTraverse()` are given. This is `traverse()` for a part of a tree, a nested
     * traversal started from a hook included.
     *
     * @throws LogicException For the same reasons as `traverse()`.
     */
    public function traverseChildren(BlockNode $parent): BlockNode
    {
        foreach ($this->visitors as $visitor) {
            $visitor->beforeTraverse($parent);
            $this->descend($parent, $visitor, 1);
            $visitor->afterTraverse($parent);
        }

        return $parent;
    }

    /**
     * Visits the children of the parent with its children list locked, so that a hook changing
     * it, or the list of any other ancestor, fails at its own call instead of shifting the
     * indexes of the pass. What `leave()` returned is applied once the lock is released.
     *
     * A pass recurses once per level, and PHP ends a recursion that outgrows its stack with an
     * error no visitor is expected to catch, leaving a tree too deep to serialize. The pass
     * therefore stops at the depth `BlockNode` accepts from a parsed document. Only a tree
     * assembled by hand gets there, or a visitor nesting without end: `enter()` returning a new
     * node that holds a copy of the current one is entered again inside it.
     *
     * @param int $depth Depth of the children below the node the pass started from.
     * @return bool Whether the visitor asked to stop.
     *
     * @throws LogicException When the children are nested deeper than `BlockNode::MAX_DEPTH`.
     */
    private function descend(BlockNode $parent, BlockVisitorInterface $visitor, int $depth): bool
    {
        if ($parent->getInnerBlocks() === []) {
            return false;
        }

        if ($depth > BlockNode::MAX_DEPTH) {
            // phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped
            throw new LogicException(\sprintf(
                'Cannot visit blocks nested more than %d levels deep. A visitor that returns from enter() a new node holding a copy of the current one nests without end.',
                BlockNode::MAX_DEPTH,
            ));
            // phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
        }

        /** @var array<int, list<BlockNode>> $replacements */
        $replacements = [];

        $parent->lockChildren();
        try {
            $stopped = $this->visitChildren($parent, $visitor, $replacements, $depth);
        } finally {
            $parent->unlockChildren();
        }

        $parent->applyReplacements($replacements);

        return $stopped;
    }

    /**
     * @param array<int, list<BlockNode>> $replacements Filled with what `leave()` returned, by index.
     * @return bool Whether the visitor asked to stop.
     */
    private function visitChildren(BlockNode $parent, BlockVisitorInterface $visitor, array &$replacements, int $depth): bool
    {
        foreach ($parent->getInnerBlocks() as $index => $child) {
            $result = $visitor->enter($child);

            if ($result === Traversal::Stop) {
                return true;
            }

            if ($result === Traversal::Remove) {
                throw new LogicException('enter() cannot return Traversal::Remove, remove nodes from leave().');
            }

            if ($result instanceof BlockNode && $result !== $child) {
                $this->assertNotSibling($parent, $result, 'enter');
                $this->assertNotHolding($result, $child);
                $this->replaceUnlocked($parent, $index, $result);
                $child = $result;
            }

            if ($result !== Traversal::SkipChildren && $this->descend($child, $visitor, $depth + 1)) {
                return true;
            }

            $result = $visitor->leave($child);

            if ($result === Traversal::Stop) {
                return true;
            }

            if ($result === Traversal::SkipChildren) {
                throw new LogicException('leave() cannot return Traversal::SkipChildren, the children have already been visited.');
            }

            if ($result === Traversal::Remove) {
                $replacements[$index] = [];
            } elseif (\is_array($result)) {
                $replacements[$index] = $this->replacementList($parent, $result, $child, $visitor);
            } elseif ($result instanceof BlockNode && $result !== $child) {
                $this->assertNotSibling($parent, $result, 'leave');
                $replacements[$index] = [$result];
            }
        }

        return false;
    }

    /**
     * Applies what `enter()` returned right away, since its children are visited next. Only this
     * one lock is lifted: if the parent is also locked by an outer pass, the change still fails.
     */
    private function replaceUnlocked(BlockNode $parent, int $index, BlockNode $node): void
    {
        $parent->unlockChildren();
        try {
            $parent->replaceInnerBlockAt($index, $node);
        } finally {
            $parent->lockChildren();
        }
    }

    /**
     * Rejects a node returned from `enter()` that holds the node it replaces, which is what
     * `BlockNode::wrap()` builds: its children are visited next, so the current node would be
     * entered again inside it, and wrapped again, without end.
     *
     * @throws LogicException
     */
    private function assertNotHolding(BlockNode $node, BlockNode $current): void
    {
        $pending = $node->getInnerBlocks();
        while ($pending !== []) {
            $held = \array_pop($pending);
            if ($held !== $current) {
                \array_push($pending, ...$held->getInnerBlocks());
                continue;
            }

            // phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped
            throw new LogicException(\sprintf(
                'enter() cannot return a node that holds the current one ("%s" inside "%s"): it would be visited again. Wrap from leave() instead.',
                $current->getBlockName() ?? '(freeform)',
                $node->getBlockName() ?? '(freeform)',
            ));
            // phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
        }
    }

    /**
     * Rejects a returned sibling: moving it would shift the indexes of the pass.
     *
     * @throws LogicException
     */
    private function assertNotSibling(BlockNode $parent, BlockNode $node, string $hook): void
    {
        if ($node->getParent() !== $parent) {
            return;
        }

        // phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped
        throw new LogicException(\sprintf(
            '%s() cannot return a sibling of the current node ("%s" under "%s"), return a copy or a new node instead.',
            $hook,
            $node->getBlockName() ?? '(freeform)',
            $parent->getBlockName() ?? '(freeform)',
        ));
        // phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
    }

    /**
     * @param array<mixed> $result
     * @return list<BlockNode>
     *
     * @throws LogicException When an item is not a node, or is a sibling of the current one.
     */
    private function replacementList(BlockNode $parent, array $result, BlockNode $child, BlockVisitorInterface $visitor): array
    {
        $nodes = [];
        foreach (\array_values($result) as $position => $node) {
            if (!$node instanceof BlockNode) {
                // phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped
                throw new LogicException(\sprintf(
                    '%s::leave() returned a list holding %s at position %d, only BlockNode instances are allowed.',
                    $visitor::class,
                    \get_debug_type($node),
                    $position,
                ));
                // phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
            }

            if ($node !== $child) {
                $this->assertNotSibling($parent, $node, 'leave');
            }
            $nodes[] = $node;
        }

        return $nodes;
    }

    /**
     * @param list<BlockVisitorInterface> $visitors
     * @return list<BlockVisitorInterface>
     */
    private function sortByPriority(array $visitors): array
    {
        \usort($visitors, static function (BlockVisitorInterface $a, BlockVisitorInterface $b): int {
            $priorityA = $a instanceof PrioritizedVisitorInterface ? $a->getPriority() : 0;
            $priorityB = $b instanceof PrioritizedVisitorInterface ? $b->getPriority() : 0;

            return $priorityB <=> $priorityA;
        });

        return $visitors;
    }
}
