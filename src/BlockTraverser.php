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
     * where this pass locks nothing. If a visitor throws, the tree is left in an undefined state:
     * discard it.
     *
     * @param string|BlockNode $document The markup of a document, or a root from `BlockNode::createRoot()`.
     *
     * @throws InvalidArgumentException When the node is not a root, which would not be visited
     *                                  itself, or when the markup nests blocks deeper than
     *                                  `BlockNode::MAX_DEPTH` (see `BlockNode::createRoot()`).
     * @throws LogicException When a visitor breaks the contract of `BlockVisitorInterface`, or
     *                        when a pass goes deeper than `BlockNode::MAX_DEPTH`: a tree
     *                        assembled by hand that deep, or a visitor nesting without end.
     */
    public function traverse(string|BlockNode $document): BlockNode
    {
        $root = $document instanceof BlockNode ? $document : BlockNode::createRoot($document);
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
                'Cannot visit blocks nested more than %d levels deep in the pass of %s. Either the tree was assembled by hand deeper than that, or the visitor returns from enter() a new node holding a copy of the current one, which nests without end.',
                BlockNode::MAX_DEPTH,
                \get_debug_type($visitor),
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

        // Checked now rather than when leave() returns: a node returned for a block of this list
        // and for a block deeper in a later sibling has no parent either time, and gets one from
        // the deeper list, applied first.
        foreach ($replacements as $index => $nodes) {
            foreach ($nodes as $node) {
                $this->assertNotHeldElsewhere($parent, $index, $node, $visitor, 'leave');
            }
        }

        try {
            $parent->applyReplacements($replacements);
        } catch (LogicException $exception) {
            throw $this->blamed($visitor, 'leave', $exception); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
        }

        return $stopped;
    }

    /**
     * @param array<int, list<BlockNode>> $replacements Filled with what `leave()` returned, by index.
     * @return bool Whether the visitor asked to stop.
     */
    // phpcs:ignore SlevomatCodingStandard.Complexity.Cognitive.ComplexityTooHigh -- The loop every block goes through, kept in one method: a call per block costs more than it reads better.
    private function visitChildren(BlockNode $parent, BlockVisitorInterface $visitor, array &$replacements, int $depth): bool
    {
        foreach ($parent->getInnerBlocks() as $index => $child) {
            $result = $visitor->enter($child);

            if ($result === Traversal::Stop) {
                return true;
            }

            if ($result === Traversal::Remove) {
                throw new LogicException(\sprintf('%s cannot return Traversal::Remove, remove nodes from leave().', $this->hook($visitor, 'enter'))); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
            }

            if ($result instanceof BlockNode && $result !== $child) {
                $this->assertNotSibling($parent, $result, $this->hook($visitor, 'enter'));
                $this->assertNotHeldElsewhere($parent, $index, $result, $visitor, 'enter');
                $this->assertNotHolding($result, $child, $visitor);
                $this->replaceUnlocked($parent, $index, $result, $visitor);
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
                throw new LogicException(\sprintf('%s cannot return Traversal::SkipChildren, the children have already been visited.', $this->hook($visitor, 'leave'))); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
            }

            if ($result === Traversal::Remove) {
                $replacements[$index] = [];
            } elseif (\is_array($result)) {
                $this->queueList($replacements, $index, $parent, $result, $child, $visitor);
            } elseif ($result instanceof BlockNode && $result !== $child) {
                $this->assertNotSibling($parent, $result, $this->hook($visitor, 'leave'));
                $replacements[$index] = [$result];
            }
        }

        return false;
    }

    /**
     * Applies what `enter()` returned right away, since its children are visited next. Only this
     * one lock is lifted: if the parent is also locked by an outer pass, the change still fails.
     */
    private function replaceUnlocked(BlockNode $parent, int $index, BlockNode $node, BlockVisitorInterface $visitor): void
    {
        $parent->unlockChildren();
        try {
            $parent->replaceInnerBlockAt($index, $node);
        } catch (LogicException $exception) {
            throw $this->blamed($visitor, 'enter', $exception); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
        } finally {
            $parent->lockChildren();
        }
    }

    /**
     * How a hook is named in an exception message. A returned value is refused once the hook has
     * returned, so the visitor is not in the stack trace: the message is where it can be found.
     */
    private function hook(BlockVisitorInterface $visitor, string $hook): string
    {
        return \sprintf('%s::%s()', \get_debug_type($visitor), $hook);
    }

    /**
     * The refusal of a returned value by the tree, said again with the hook that returned it.
     * What `leave()` returned is applied after the whole sibling list has been visited, far from
     * the call that returned it.
     */
    private function blamed(BlockVisitorInterface $visitor, string $hook, LogicException $exception): LogicException
    {
        return new LogicException(
            \sprintf('%s returned a value the tree refuses. %s', $this->hook($visitor, $hook), $exception->getMessage()),
            0,
            $exception,
        );
    }

    /**
     * Rejects a node returned from `enter()` that holds the node it replaces, which is what
     * `BlockNode::wrap()` builds: its children are visited next, so the current node would be
     * entered again inside it, and wrapped again, without end.
     *
     * @throws LogicException
     */
    private function assertNotHolding(BlockNode $node, BlockNode $current, BlockVisitorInterface $visitor): void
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
                '%s cannot return a node that holds the current one ("%s" inside "%s"): it would be visited again. Wrap from leave() instead.',
                $this->hook($visitor, 'enter'),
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
            '%s cannot return a sibling of the current node ("%s" under "%s"), return a copy or a new node instead.',
            $hook,
            $node->getBlockName() ?? '(freeform)',
            $parent->getBlockName() ?? '(freeform)',
        ));
        // phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
    }

    /**
     * Rejects a returned node the tree being traversed already holds anywhere but below the
     * current node. Putting it in place would take it from where it is without an error, which
     * is what happens to a visitor returning one prepared node for several blocks: every block
     * but the last would lose its replacement.
     *
     * Three kinds of nodes that have a parent are let through. A node below the current one,
     * which is how a block is unwrapped. A node of another tree, which moves here. An ancestor of
     * the current node, which the tree refuses in its own words: it would close a cycle.
     *
     * @param int $index Where the current node is in the parent.
     *
     * @throws LogicException
     */
    private function assertNotHeldElsewhere(BlockNode $parent, int $index, BlockNode $node, BlockVisitorInterface $visitor, string $hook): void
    {
        $holder = $node->getParent();
        if (!$holder instanceof BlockNode) {
            return;
        }

        // The current node itself, which leave() may return in a list.
        $current = $parent->getInnerBlocks()[$index];
        if ($node === $current) {
            return;
        }

        $top = $holder;
        for ($up = $holder; $up instanceof BlockNode; $up = $up->getParent()) {
            if ($up === $current) {
                return;
            }
            $top = $up;
        }

        for ($up = $parent; $up !== $top; $up = $up->getParent()) {
            if (!$up instanceof BlockNode || $up === $node) {
                return;
            }
        }

        // phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped
        throw new LogicException(\sprintf(
            '%s cannot return a node the tree already holds elsewhere ("%s" under "%s"): it would be taken from there. Return a copy or a new node instead, or remove it from its parent first.',
            $this->hook($visitor, $hook),
            $node->getBlockName() ?? '(freeform)',
            $holder->getBlockName() ?? '(freeform)',
        ));
        // phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
    }

    /**
     * Queues the list `leave()` returned for the child at the given index. The current node alone
     * in a list is no change, as when it is returned by itself, so it is not queued: a nested pass
     * over a list an outer pass has locked would otherwise be refused for it.
     *
     * A method of its own so that `visitChildren()`, at the complexity limit, does not grow.
     *
     * @param array<int, list<BlockNode>> $replacements
     * @param array<mixed> $result
     *
     * @throws LogicException When an item is not a node, or is a sibling of the current one.
     */
    private function queueList(array &$replacements, int $index, BlockNode $parent, array $result, BlockNode $child, BlockVisitorInterface $visitor): void
    {
        if ($result !== [$child]) {
            $replacements[$index] = $this->replacementList($parent, $result, $child, $visitor);
        }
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
                    '%s returned a list holding %s at position %d, only BlockNode instances are allowed.',
                    $this->hook($visitor, 'leave'),
                    \get_debug_type($node),
                    $position,
                ));
                // phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
            }

            if ($node !== $child) {
                $this->assertNotSibling($parent, $node, $this->hook($visitor, 'leave'));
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
