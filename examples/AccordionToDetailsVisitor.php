<?php

declare(strict_types=1);

namespace n5s\BlockVisitor\Examples;

use n5s\BlockVisitor\BlockNode;
use n5s\BlockVisitor\Visitor\AbstractBlockVisitor;
use n5s\BlockVisitor\Visitor\Traversal;

/**
 * Migrates a third-party accordion to core `details` blocks.
 *
 *     <!-- wp:acme/accordion {"exclusive":true} -->
 *     <div class="wp-block-acme-accordion">
 *       <!-- wp:acme/accordion-item {"title":"Question","open":true} -->
 *       <div class="wp-block-acme-accordion-item">...inner blocks...</div>
 *       <!-- /wp:acme/accordion-item -->
 *     </div>
 *     <!-- /wp:acme/accordion -->
 *
 * Each item becomes a `core/details` holding the item's inner blocks, and the
 * accordion is unwrapped: its items take its place. `core/details` reads its
 * summary and its `name` from the HTML, not from the block delimiter, so the
 * migration writes them into the markup and keeps only `showContent` as an
 * attribute.
 *
 * An exclusive accordion (one item open at a time) maps to a shared `name` on
 * its details elements. The items are left before their accordion, so the
 * accordion records the name in `enter()` and its items read it.
 */
class AccordionToDetailsVisitor extends AbstractBlockVisitor
{
    /**
     * Names of the exclusive groups being visited, innermost last; `null` for a non-exclusive accordion.
     *
     * @var list<string|null>
     */
    private array $groups = [];

    private int $count = 0;

    public function beforeTraverse(BlockNode $root): void
    {
        $this->groups = [];
    }

    public function enter(BlockNode $block): BlockNode|Traversal|null
    {
        if ($block->getBlockName() === 'acme/accordion') {
            $this->groups[] = $block->getAttribute('exclusive') === true ? 'acme-accordion-' . ++$this->count : null;
        }

        return null;
    }

    /**
     * @return BlockNode|list<BlockNode>|Traversal|null
     */
    public function leave(BlockNode $block): BlockNode|array|Traversal|null
    {
        return match ($block->getBlockName()) {
            'acme/accordion-item' => $this->migrateItem($block),
            'acme/accordion' => $this->unwrap($block),
            default => null,
        };
    }

    private function migrateItem(BlockNode $item): null
    {
        $title = $item->getAttribute('title');
        $open = $item->getAttribute('open') === true;
        $group = $this->groups === [] ? null : $this->groups[\array_key_last($this->groups)];

        $tag = '<details class="wp-block-details"'
            . ($group !== null ? ' name="' . $this->escape($group) . '"' : '')
            . ($open ? ' open' : '')
            . '><summary>' . $this->escape(\is_string($title) ? $title : '') . '</summary>';

        $item->setBlockName('core/details')->clearAttributes();
        if ($open) {
            $item->setAttribute('showContent', true);
        }

        // Drops the item's own wrapper and keeps the inner blocks where they are.
        $item->clearInnerContent();
        $item->setInnerContent(["\n" . $tag, ...$item->getInnerContent(), "</details>\n"]);

        return null;
    }

    /**
     * @return list<BlockNode>
     */
    private function unwrap(BlockNode $accordion): array
    {
        \array_pop($this->groups);

        return $accordion->getInnerBlocks();
    }

    /**
     * The title is plain text in the old block. `htmlspecialchars()` rather than `esc_html()`,
     * which reads the blog charset from the database and needs WordPress fully loaded.
     */
    private function escape(string $text): string
    {
        return \htmlspecialchars($text, \ENT_QUOTES | \ENT_SUBSTITUTE, 'UTF-8');
    }
}
