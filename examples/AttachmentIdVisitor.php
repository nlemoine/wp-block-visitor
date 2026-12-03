<?php

declare(strict_types=1);

namespace n5s\BlockVisitor\Examples;

use n5s\BlockVisitor\BlockNode;
use n5s\BlockVisitor\Visitor\AbstractBlockVisitor;
use n5s\BlockVisitor\Visitor\Traversal;

/**
 * Collects the attachment IDs referenced by block attributes.
 *
 * WordPress primes attachments only after `do_blocks()`, from the `wp-image-{ID}`
 * classes of the rendered `<img>` tags, and never across posts. Collecting the
 * IDs of a list of posts and priming before the loop loads every attachment and
 * its meta in two queries:
 *
 *     $visitor = new AttachmentIdVisitor();
 *     $traverser = new BlockTraverser($visitor);
 *     foreach ($query->posts as $post) {
 *         $traverser->traverse($post->post_content);
 *     }
 *     $visitor->prime();
 *
 * The IDs add up from one traversal to the next on purpose, which is why nothing is reset in
 * `beforeTraverse()`: the point is one `prime()` for the whole list. Use a new instance to
 * start from an empty set.
 */
class AttachmentIdVisitor extends AbstractBlockVisitor
{
    /**
     * Core blocks and the attributes holding an attachment ID, or a list of them.
     */
    public const array CORE_ATTRIBUTES = [
        'core/audio' => ['id'],
        'core/cover' => ['id'],
        'core/file' => ['id'],
        'core/gallery' => ['ids'],
        'core/image' => ['id'],
        'core/media-text' => ['mediaId'],
        'core/video' => ['id'],
    ];

    /**
     * @var array<int, true>
     */
    private array $ids = [];

    /**
     * @param array<string, list<string>> $attributes Block name to attribute names. Replaces the core map: add `...self::CORE_ATTRIBUTES` to keep it.
     */
    public function __construct(
        private readonly array $attributes = self::CORE_ATTRIBUTES
    ) {
    }

    public function enter(BlockNode $block): BlockNode|Traversal|null
    {
        foreach ($this->attributes[$block->getBlockName() ?? ''] ?? [] as $attribute) {
            $value = $block->getAttribute($attribute);
            foreach (\is_array($value) ? $value : [$value] as $id) {
                if (\is_int($id) && $id > 0) {
                    $this->ids[$id] = true;
                }
            }
        }

        return null;
    }

    /**
     * @return list<int> In order of first appearance.
     */
    public function getIds(): array
    {
        return \array_keys($this->ids);
    }

    /**
     * Loads every collected attachment and its meta into the object cache, one query each.
     */
    public function prime(): void
    {
        if ($this->ids !== []) {
            \_prime_post_caches($this->getIds(), false, true);
        }
    }
}
