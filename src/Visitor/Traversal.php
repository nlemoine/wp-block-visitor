<?php

declare(strict_types=1);

namespace n5s\BlockVisitor\Visitor;

/**
 * Control values a visitor can return instead of a node.
 */
enum Traversal
{
    /**
     * Removes the current node. Only valid from `leave()`.
     */
    case Remove;

    /**
     * Skips the children of the current node. `leave()` is still called. Only valid from `enter()`.
     */
    case SkipChildren;

    /**
     * Stops the traversal for the current visitor.
     *
     * `leave()` is not called for the nodes still open. What `leave()` already returned for the
     * lists being visited is applied, at every level, then `afterTraverse()` is called. The
     * visitors registered after this one still get their pass.
     */
    case Stop;
}
