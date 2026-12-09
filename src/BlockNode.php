<?php

declare(strict_types=1);

namespace n5s\BlockVisitor;

use n5s\BlockVisitor\Exception\InvalidArgumentException;
use n5s\BlockVisitor\Exception\LogicException;
use n5s\BlockVisitor\Exception\OutOfRangeException;
use n5s\BlockVisitor\Exception\RuntimeException;
use n5s\BlockVisitor\Internal\Placeholders;
use n5s\BlockVisitor\Internal\Tags;
use Stringable;

/**
 * A node in a tree of parsed WordPress blocks.
 *
 * Invariants maintained by every mutator:
 * - `innerBlocks` is a list.
 * - The k-th `null` chunk of `innerContent` is the placeholder of `innerBlocks[k]`.
 * - Content that came from the parser is only rewritten when the children of this
 *   very node are mutated, so the HTML of an untouched node is written back unchanged;
 *   its delimiter is re-encoded the way `serialize_block()` encodes it.
 * - Every inserted child gets this node as parent; every removed child is detached. The one
 *   exception is a wrapper built from a hook, which lists the wrapped node while that node
 *   still belongs to its locked parent, until the traverser swaps the two (see `wrap()`).
 * - A freeform node, which has no name and so no delimiters, has no children.
 * - A name is stored the way the parser reads it back: `paragraph` is `core/paragraph`.
 *
 * `innerHTML` is not stored: like the WordPress parser, it is the concatenation of the HTML
 * chunks of `innerContent`, so it never goes stale. A visitor exception leaves the tree in an
 * undefined state: discard it.
 *
 * What `parse_blocks()` returns for a block. `blockName` is required, `null` for freeform
 * content, so that an array written with other keys is refused rather than read as an empty
 * freeform block. Every other key is optional and `null` read as missing. The parser gives
 * `null` attributes when their JSON is malformed, and a list for an object whose names are all
 * numeric and in order: PHP gives `{"0":"a"}` back as `['a']`. A delimiter holding a JSON array,
 * such as `<!-- wp:foo ["a"] /-->`, is not read as a block at all.
 *
 * Two array shapes are declared here, for static analysis to import: `ParsedBlock` is the one
 * described above, which `create()` reads, and `BlockArray` is what `toArray()` returns, the
 * same keys with every one present.
 *
 * @phpstan-type ParsedBlock array{
 *  blockName: string|null,
 *  attrs?: array<array-key, mixed>|null,
 *  innerBlocks?: list<array<string, mixed>|BlockNode>|null,
 *  innerHTML?: string|null,
 *  innerContent?: list<string|null>|null,
 * }
 * @phpstan-type BlockArray array{
 *  blockName: string|null,
 *  attrs: array<string, mixed>,
 *  innerBlocks: list<array<string, mixed>>,
 *  innerHTML: string,
 *  innerContent: list<string|null>,
 * }
 */
final class BlockNode implements Stringable
{
    /**
     * The name `getBlockName()` gives for a document root. Not a block name: only
     * `createRoot()` builds a root, and no node can be given or renamed to it.
     */
    public const string ROOT_BLOCK_NAME = '@root';

    /**
     * Block names that can be written into a delimiter without breaking out of it, the same
     * set the WordPress block parser accepts.
     */
    private const string BLOCK_NAME_PATTERN = '#^[a-z][a-z0-9_-]*(/[a-z][a-z0-9_-]*)?\z#';

    /**
     * How many levels of blocks a node built from parsed arrays can hold, itself included.
     *
     * A root is not a block and not a level: a document can nest its top-level blocks this
     * deep, and a block it holds can be built on its own. The arrays of a list given to a
     * mutator are the first level, as the array given to `create()` is.
     *
     * Building, copying, visiting and serializing a tree recurse once per level, and PHP ends a
     * recursion that outgrows its stack with a crash no caller can catch. A document nested
     * deeper than this is therefore refused when it is built, far below the depth where the
     * crash starts and far above what an editor writes. A tree assembled node by node is not
     * checked when it is assembled; a traversal stops this many levels below the node it
     * started from. Only what is built from parsed arrays and what a traversal visits is
     * bounded: on a tree assembled by hand deeper than that, `(string)`, `toArray()` and
     * `clone` recurse without a bound.
     */
    public const int MAX_DEPTH = 1000;

    private ?string $blockName = null;

    /**
     * @var list<BlockNode>
     */
    private array $innerBlocks = [];

    /**
     * @var list<string|null>
     */
    private array $innerContent = [];

    private ?BlockNode $parent = null;

    /**
     * How many traversals are visiting the children right now. While it is above zero, the
     * children list cannot change, so a visitor touching an ancestor fails at its own call.
     * A counter rather than a flag, so that nested traversals of the same node unlock in turn.
     */
    private int $childrenLocks = 0;

    /**
     * The child a wrapper built from a hook lists while that child still belongs to its locked
     * parent, see `wrap()`. The one case where a node lists a child it is not the parent of,
     * kept so that the wrapper can refuse to take that child a second time.
     */
    private ?BlockNode $borrowed = null;

    /**
     * A child that already has a parent is moved here, as with the child mutators. Everything is
     * checked before any such child is moved, so a refusal leaves it where it was.
     *
     * @param string|null $blockName Null for a freeform node. A name without a namespace is
     *                               stored as the parser reads it back, in `core`.
     * @param array<string, mixed> $attrs
     * @param array<array<string, mixed>|BlockNode> $innerBlocks
     * @param list<string|null> $innerContent
     *
     * @throws InvalidArgumentException When the name would not survive serialization or is the
     *                                  root name, when a parsed array does not have the
     *                                  `parse_blocks()` shape or nests blocks deeper than
     *                                  `MAX_DEPTH`, or when a content chunk is neither a string
     *                                  nor a `null` placeholder.
     * @throws LogicException When the same node is listed twice, when a child is a root or cannot
     *                        leave its parent, or when a freeform node is given children.
     */
    public function __construct(
        ?string $blockName = null,
        private array $attrs = [],
        array $innerBlocks = [],
        array $innerContent = [],
    ) {

        $this->blockName = $this->blockNameFrom($blockName);
        $this->fill($innerBlocks, $innerContent);
    }

    /**
     * Gives a node that has just been built its children and its content.
     *
     * @param array<mixed> $innerBlocks
     * @param array<string|null> $innerContent
     *
     * @throws InvalidArgumentException|LogicException
     */
    private function fill(array $innerBlocks, array $innerContent): void
    {
        if ($innerBlocks === [] && $innerContent === []) {
            return;
        }

        $this->assertChunks($innerContent);
        $this->innerContent = \array_is_list($innerContent) ? $innerContent : \array_values($innerContent);

        if ($innerBlocks !== []) {
            $this->assertNamed();
            // A block is the first of the levels MAX_DEPTH counts; a root is not a block.
            $depth = $this->isRoot() ? 1 : 2;

            // Only nodes passed as such can be listed twice or belong to another parent; the ones
            // built here from arrays are new, which is every node of a parsed document. Looking
            // for them is one walk for the whole document: the nodes below are built without
            // coming back here.
            $given = self::givenNodes($innerBlocks, $depth);
            if ($given !== []) {
                $this->assertParsedBlocks($innerBlocks, $depth);
                $this->assertDistinct($given);
                foreach ($given as $node) {
                    $this->assertAdoptable($node);
                }
            }

            $this->innerBlocks = $this->buildChildren($innerBlocks, $depth);
        }

        $this->innerContent = Placeholders::reconcile($this->innerContent, \count($this->innerBlocks), $this->isRoot());
    }

    /**
     * The `blockName` key is required, `null` for a freeform node. Without `innerContent`, an
     * `innerHTML` key is taken as the only HTML chunk, so a hand-written array with just
     * `blockName` and `innerHTML` keeps its markup.
     *
     * @param array<string, mixed> $parsedBlock A `parse_blocks()` array, see the `ParsedBlock` shape.
     *
     * @throws InvalidArgumentException|LogicException For the same reasons as the constructor, and
     *                                                 when the array has no `blockName` key.
     */
    public static function create(array $parsedBlock): self
    {
        self::assertShape($parsedBlock);

        /** @var ParsedBlock $parsedBlock */
        $html = $parsedBlock['innerHTML'] ?? '';
        // The names of a JSON object, of which PHP stores a numeric one as an integer.
        /** @var array<string, mixed> $attrs */
        $attrs = $parsedBlock['attrs'] ?? [];

        return new self(
            $parsedBlock['blockName'] ?? null,
            $attrs,
            $parsedBlock['innerBlocks'] ?? [],
            $parsedBlock['innerContent'] ?? ($html === '' ? [] : [$html]),
        );
    }

    /**
     * Creates a node from markup that holds one block.
     *
     * Whitespace around the block is ignored. Markup without any block comment is one freeform
     * block and yields a freeform node. Anything more is a document: use `createRoot()`.
     *
     * @throws InvalidArgumentException When the markup is blank, holds more than one block, text
     *                                  before or after a block included, or nests blocks deeper
     *                                  than `MAX_DEPTH`.
     */
    public static function createFromString(string $html): self
    {
        $blocks = [];
        foreach (\parse_blocks($html) as $parsedBlock) {
            // The parser gives the whitespace around blocks as freeform blocks of their own.
            if ($parsedBlock['blockName'] !== null || \trim($parsedBlock['innerHTML']) !== '') {
                $blocks[] = $parsedBlock;
            }
        }

        if ($blocks === []) {
            throw new InvalidArgumentException('No block found in the given markup.');
        }
        if (\count($blocks) > 1) {
            // phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped
            throw new InvalidArgumentException(\sprintf(
                'Expected one block in the given markup, found %d. Use BlockNode::createRoot() for a document.',
                \count($blocks),
            ));
            // phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
        }

        return self::create($blocks[0]);
    }

    /**
     * Creates a root node holding every top-level block of a document.
     *
     * The parser keeps the whitespace between top-level blocks as freeform blocks, so the
     * root content starts as bare placeholders and serializes back byte for byte. For the same
     * reason a root never gets separator chunks: new top-level siblings are written adjacent,
     * as `serialize_blocks()` does, so a reparse gives back the same children.
     *
     * A list of blocks makes a root of them, which is how a few nodes built by hand are given
     * to a traverser. A node of the list that has a parent is moved, as with the constructor.
     *
     * This is the only way to get a root: the root name is refused everywhere else.
     *
     * @param string|array<array<string, mixed>|BlockNode> $blocks The markup of a document, or its
     *                                                            top-level blocks as nodes or
     *                                                            `parse_blocks()` arrays.
     *
     * @throws InvalidArgumentException When the blocks nest deeper than `MAX_DEPTH`, or when a
     *                                  parsed array is one the constructor rejects.
     * @throws LogicException When a node of the list is listed twice, is a root or cannot leave
     *                        its parent.
     */
    public static function createRoot(string|array $blocks): self
    {
        $blocks = \is_string($blocks) ? \parse_blocks($blocks) : \array_values($blocks);

        $root = new self();
        $root->blockName = self::ROOT_BLOCK_NAME;
        $root->fill($blocks, \array_fill(0, \count($blocks), null));

        return $root;
    }

    /**
     * Creates a new block wrapping the given node, in that node's place.
     *
     * Outside a traversal, the wrapper takes the child's place in its parent right away. From a
     * visitor, the children of the parent are locked, so the child stays listed there, with that
     * parent, until the wrapper is returned from `leave()`, where the traverser makes the swap:
     * wrap only the node being left. Until then the wrapper cannot be used anywhere else.
     *
     * @param array<string, mixed> $attrs
     * @param string $before HTML emitted before the wrapped block, e.g. `<div class="wp-block-group">`.
     * @param string $after HTML emitted after the wrapped block, e.g. `</div>`.
     *
     * @throws InvalidArgumentException When the name is invalid.
     * @throws LogicException When the child is a root, or when its parent cannot take the wrapper
     *                        in its place.
     */
    public static function wrap(
        BlockNode $child,
        string $blockName,
        array $attrs = [],
        string $before = '',
        string $after = ''
    ): self {

        $innerContent = [];
        if ($before !== '') {
            $innerContent[] = $before;
        }
        $innerContent[] = null;
        if ($after !== '') {
            $innerContent[] = $after;
        }

        // Filled by hand: the constructor would take the child away from its parent, which the
        // lock a visitor holds on that parent forbids.
        $wrapper = new self($blockName, $attrs);
        $wrapper->assertNotRoot($child->blockName);
        $wrapper->innerBlocks = [$child];
        $wrapper->innerContent = $innerContent;

        $parent = $child->parent;
        if (!$parent instanceof self) {
            $child->parent = $wrapper;

            return $wrapper;
        }

        // Under a lock, the child keeps its parent and stays listed there until the traverser
        // swaps the wrapper in: until then, every check still sees it where it is. Tested before
        // looking the child up, which is a scan of the list and would make wrapping every child
        // of a wide parent from leave() quadratic.
        if ($parent->childrenLocks > 0) {
            $wrapper->borrowed = $child;

            return $wrapper;
        }

        $index = $parent->indexOf($child);
        if ($index === null) {
            $child->parent = $wrapper;

            return $wrapper;
        }

        $parent->replaceInnerBlockAt($index, $wrapper);

        return $wrapper;
    }

    public function getBlockName(): ?string
    {
        return $this->blockName;
    }

    /**
     * A name without a namespace is stored as the parser reads it back, in `core`.
     *
     * @throws InvalidArgumentException When the name is invalid or is the root name.
     * @throws LogicException When this node is a root: named, the document would become one
     *                        block holding every other.
     */
    public function setBlockName(string $blockName): self // phpcs:ignore Syde.Classes.DisallowGetterSetter.SetterFound -- Public API.
    {
        if ($this->isRoot()) {
            throw new LogicException('Cannot rename a document root: it would become a block holding the whole document. Build that block and give it the inner blocks of the root instead.');
        }

        $this->blockName = $this->blockNameFrom($blockName);

        return $this;
    }

    public function isRoot(): bool
    {
        return $this->blockName === self::ROOT_BLOCK_NAME;
    }

    /**
     * Whether the node is freeform content: HTML outside of any block, which has no name and no
     * delimiters. The parser builds one for the text, and for the whitespace, between blocks.
     */
    public function isFreeform(): bool
    {
        return $this->blockName === null;
    }

    public function getParent(): ?BlockNode
    {
        return $this->parent;
    }

    /**
     * Depth of the node, top-level blocks being at depth 0.
     */
    public function getDepth(): int
    {
        if (!$this->parent instanceof self || $this->parent->isRoot()) {
            return 0;
        }

        return $this->parent->getDepth() + 1;
    }

    // -------------------------------------------------------------------------
    //  Inner blocks
    // -------------------------------------------------------------------------

    /**
     * @return list<BlockNode>
     */
    public function getInnerBlocks(): array
    {
        return $this->innerBlocks;
    }

    /**
     * Index of the given child, compared by identity.
     */
    public function indexOf(BlockNode $child): ?int
    {
        // The last child first: taking children from the end, by identity or to another parent,
        // then costs one step each whatever the size of the list.
        $last = \array_key_last($this->innerBlocks);
        if ($last !== null && $this->innerBlocks[$last] === $child) {
            return $last;
        }

        $index = \array_search($child, $this->innerBlocks, true);

        return $index === false ? null : $index;
    }

    /**
     * Forbids any change to the children list until the matching `unlockChildren()`.
     *
     * @internal Reserved to the traverser, which calls it around the visit of the children. Not
     *           part of the supported API: a lock taken from anywhere else is never released.
     */
    public function lockChildren(): void
    {
        $this->childrenLocks++;
    }

    /**
     * @internal Reserved to the traverser, which calls it once the children have been visited.
     *           Not part of the supported API.
     *
     * @throws LogicException When there is no lock to release, so a stray call cannot wedge the node.
     */
    public function unlockChildren(): void
    {
        if ($this->childrenLocks === 0) {
            // phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped
            throw new LogicException(\sprintf(
                'Cannot unlock the children of "%s": they are not locked.',
                $this->label(),
            ));
            // phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
        }

        $this->childrenLocks--;
    }

    /**
     * Replaces the child at the given index by zero, one or more nodes.
     *
     * Zero nodes removes the child and its placeholder, one node swaps it in place,
     * several nodes expand it into siblings joined by the separator of the list. A replacement
     * that is already another child of this node is moved, not duplicated. The replaced child
     * can be among the replacements, as itself or inside a wrapper built from a hook, but only
     * once. A wrapper built from a hook and kept rather than returned is the exception: it
     * refuses the block it wraps, which still belongs to another parent, even in its own place.
     *
     * @throws OutOfRangeException When there is no child at the index.
     * @throws LogicException When a visitor is visiting the children, when a replacement is
     *                        listed twice, is a root, would close a cycle or cannot leave its
     *                        parent, or when the replaced child would end up listed twice.
     */
    public function replaceInnerBlockAt(int $index, BlockNode ...$replacements): self
    {
        $this->assertUnlocked();
        $count = \count($this->innerBlocks);
        if ($index < 0 || $index >= $count) {
            throw $this->noInnerBlockAt($index, $count); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
        }

        $replacements = \array_values($replacements);
        $old = $this->innerBlocks[$index];
        $this->assertDistinct($replacements);
        $holders = 0;
        foreach ($replacements as $node) {
            $holders += $this->assertAdoptable($node, $old) + ($node === $old ? 1 : 0);
        }
        $this->assertHeldOnce($old, $holders);

        $separator = Placeholders::separator($this->innerContent, $this->isRoot());
        $index = $this->removeOwnChildren($replacements, $index, $old);
        $this->spliceChild($index, $replacements, $separator);

        if (!\in_array($old, $replacements, true)) {
            $this->handOver($old, $replacements);
        }
        $this->adoptAll($replacements);

        return $this;
    }

    /**
     * Replaces several children at once, in a single pass over the lists.
     *
     * Gives the same result as calling `replaceInnerBlockAt()` for each entry from the highest
     * index down, without its quadratic cost on a node with many children. Unlike it, a
     * replacement cannot be another child of this node.
     *
     * @internal Reserved to the traverser, which applies what `leave()` returned with it. Not
     *           part of the supported API.
     *
     * @param array<int, list<BlockNode>> $replacements Replacement nodes, keyed by the index of the child they replace.
     *
     * @throws OutOfRangeException When there is no child at one of the indexes.
     * @throws LogicException When a visitor is visiting the children, when a replacement is
     *                        another child of this node, appears twice, is a root, would close a
     *                        cycle or cannot leave its parent, or when a replaced child would end
     *                        up listed twice.
     */
    public function applyReplacements(array $replacements): self
    {
        // Before the lock check: a nested pass over a locked ancestor has nothing to apply.
        if ($replacements === []) {
            return $this;
        }

        $this->assertUnlocked();
        $adopted = $this->assertReplacements($replacements);
        $counts = \array_map(\count(...), $replacements);
        $this->innerContent = Placeholders::replaceMany($this->innerContent, $counts, \count($this->innerBlocks), $this->isRoot());

        $old = $this->innerBlocks;
        $this->innerBlocks = [];
        foreach ($old as $index => $node) {
            if (!\array_key_exists($index, $replacements)) {
                $this->innerBlocks[] = $node;
                continue;
            }

            \array_push($this->innerBlocks, ...$replacements[$index]);
            if (!\in_array($node, $replacements[$index], true)) {
                $this->handOver($node, $replacements[$index]);
            }
        }

        $this->adoptAll($adopted);

        return $this;
    }

    /**
     * Inserts nodes before the child at the given index, or at the end when the index equals the count.
     *
     * A node that is already a child of this node is moved, not duplicated. Nodes that hold
     * every child of this node are its new list whatever the index, as with `setInnerBlocks()`.
     *
     * A node without children takes its first ones before its last closing tag, or inside the
     * last empty `div` when it has one. That is where the blocks of a container go, and inside
     * the element, which is wrong for one that only holds text: `<p>Intro</p>` gets them before
     * `</p>`. In that case split the content where they belong, as in
     * `setInnerContent(['<p>Intro</p>', ''])`: content in two chunks or more takes the first
     * children before its last chunk.
     *
     * @throws OutOfRangeException When the index is below zero or above the number of children.
     * @throws LogicException When a visitor is visiting the children, when this node is freeform,
     *                        or when a node is listed twice, is a root, would close a cycle or
     *                        cannot leave its parent.
     */
    public function insertInnerBlockAt(int $index, BlockNode ...$blocks): self
    {
        return $this->insertNodes($index, \array_values($blocks));
    }

    /**
     * @param list<BlockNode> $nodes
     * @param string|null $separator The separator of the list, when the caller read it before an
     *                               own child nested in a parsed array was taken out of it.
     */
    private function insertNodes(int $index, array $nodes, ?string $separator = null): self
    {
        if ($nodes === []) {
            return $this;
        }

        $this->assertUnlocked();
        $this->assertNamed();
        $count = \count($this->innerBlocks);
        if ($index < 0 || $index > $count) {
            throw new OutOfRangeException(\sprintf('Cannot insert at index %d, valid indexes are 0 to %d.', $index, $count)); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
        }

        $this->assertDistinct($nodes);
        $own = 0;
        foreach ($nodes as $node) {
            $this->assertAdoptable($node);
            if ($node->parent === $this) {
                $own++;
            }
        }

        // Taking every child out to put it back would leave an empty list on the way, and the
        // children would come back where an empty node takes its first ones rather than where
        // they were.
        if ($count > 0 && $own === $count) {
            return $this->setInnerBlocks($nodes);
        }

        // Read before the own children are taken out: the separator is the one its siblings used.
        $separator ??= Placeholders::separator($this->innerContent, $this->isRoot());

        $index = $this->removeOwnChildren($nodes, $index);
        if ($count === 0) {
            $this->splitEmptyContainer();
        }

        Placeholders::insert($this->innerContent, $index, \count($nodes), \count($this->innerBlocks), $separator);
        $this->spliceChildren($index, 0, $nodes);

        $this->adoptAll($nodes);

        return $this;
    }

    /**
     * @throws OutOfRangeException When there is no child at the index.
     * @throws LogicException When a visitor is visiting the children.
     */
    public function removeInnerBlockAt(int $index): self
    {
        return $this->replaceInnerBlockAt($index);
    }

    /**
     * Removes the given child, compared by identity.
     *
     * @throws InvalidArgumentException When the node is not a child of this one.
     * @throws LogicException When a visitor is visiting the children.
     */
    public function removeInnerBlock(BlockNode $child): self
    {
        $index = $this->indexOf($child);
        if ($index === null) {
            // phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped
            throw new InvalidArgumentException(\sprintf(
                'Cannot remove block "%s" from "%s": it is not one of its inner blocks.',
                $child->label(),
                $this->label(),
            ));
            // phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
        }

        return $this->replaceInnerBlockAt($index);
    }

    /**
     * @throws LogicException For the same reasons as `insertInnerBlockAt()`.
     */
    public function appendInnerBlock(BlockNode $block): self
    {
        return $this->insertInnerBlockAt(\count($this->innerBlocks), $block);
    }

    /**
     * @param array<array<string, mixed>|BlockNode> $blocks
     *
     * @throws InvalidArgumentException When a parsed array is one the constructor rejects.
     * @throws LogicException For the same reasons as `insertInnerBlockAt()`.
     */
    public function appendInnerBlocks(array $blocks): self
    {
        if ($this->holdsEveryChild($blocks)) {
            return $this->setInnerBlocks($blocks);
        }

        // Building the arrays takes an own child nested in one of them out of the list. The
        // separator is read before, as its siblings used it, and the index after, on the list
        // that is left.
        $separator = Placeholders::separator($this->innerContent, $this->isRoot());
        $nodes = $this->toNodes($blocks);

        return $this->insertNodes(\count($this->innerBlocks), $nodes, $separator);
    }

    /**
     * @throws LogicException For the same reasons as `insertInnerBlockAt()`.
     */
    public function prependInnerBlock(BlockNode $block): self
    {
        return $this->insertInnerBlockAt(0, $block);
    }

    /**
     * @param array<array<string, mixed>|BlockNode> $blocks
     *
     * @throws InvalidArgumentException When a parsed array is one the constructor rejects.
     * @throws LogicException For the same reasons as `insertInnerBlockAt()`.
     */
    public function prependInnerBlocks(array $blocks): self
    {
        if ($this->holdsEveryChild($blocks)) {
            return $this->setInnerBlocks($blocks);
        }

        // Read before the arrays are built, see appendInnerBlocks().
        $separator = Placeholders::separator($this->innerContent, $this->isRoot());

        return $this->insertNodes(0, $this->toNodes($blocks), $separator);
    }

    /**
     * Replaces every child.
     *
     * When the number of children does not change, the content is left untouched.
     * Otherwise the content before the first placeholder and after the last one is
     * kept and everything in between is replaced by one placeholder per new child.
     *
     * @param array<array<string, mixed>|BlockNode> $innerBlocks
     *
     * @throws InvalidArgumentException When a parsed array is one the constructor rejects.
     * @throws LogicException When a visitor is visiting the children, when this node is freeform
     *                        and the list is not empty, or when a node is listed twice, is a
     *                        root, would close a cycle or cannot leave its parent.
     */
    public function setInnerBlocks(array $innerBlocks): self // phpcs:ignore Syde.Classes.DisallowGetterSetter.SetterFound -- Public API.
    {
        $this->assertUnlocked();
        // Kept from before toNodes(), which takes an own child nested in a parsed array out of
        // the list and its placeholder out of the content: the new list is laid out on the
        // content as it was, like one that only holds nodes.
        $before = \count($this->innerBlocks);
        $content = $this->innerContent;
        $new = $this->toNodes($innerBlocks);
        $this->assertDistinct($new);
        foreach ($new as $node) {
            $this->assertAdoptable($node);
        }

        $old = $this->innerBlocks;
        $this->innerContent = $content;

        if (\count($new) !== $before) {
            if ($before === 0) {
                $this->splitEmptyContainer();
            }
            Placeholders::respan($this->innerContent, \count($new), $this->isRoot());
        }

        $this->innerBlocks = $new;

        $kept = [];
        foreach ($new as $node) {
            $kept[\spl_object_id($node)] = true;
        }
        foreach ($old as $node) {
            if (!isset($kept[\spl_object_id($node)])) {
                $this->detach($node);
            }
        }
        $this->adoptAll($new);

        return $this;
    }

    // -------------------------------------------------------------------------
    //  Content
    // -------------------------------------------------------------------------

    /**
     * The HTML chunks of the content joined together, as the WordPress parser builds it.
     */
    public function getInnerHTML(): string
    {
        return \implode('', \array_filter($this->innerContent, \is_string(...)));
    }

    /**
     * @return list<string|null>
     */
    public function getInnerContent(): array
    {
        return $this->innerContent;
    }

    /**
     * Sets the content, keeping one placeholder per child.
     *
     * A string is used as the sole HTML chunk, the placeholders after it. A list may contain
     * `null` placeholders, and the last ones are dropped when there are more than children.
     * Missing ones go after the last placeholder of the list; in a list without any, after the
     * chunk when there is one, and before the last chunk when there are several.
     *
     * @param string|list<string|null> $innerContent
     *
     * @throws InvalidArgumentException When a chunk is neither a string nor a `null` placeholder.
     */
    public function setInnerContent(string|array $innerContent): self // phpcs:ignore Syde.Classes.DisallowGetterSetter.SetterFound -- Public API.
    {
        if (\is_array($innerContent)) {
            $this->assertChunks($innerContent);
        }

        $this->innerContent = \is_string($innerContent) ? [$innerContent] : \array_values($innerContent);
        $this->innerContent = Placeholders::reconcile($this->innerContent, \count($this->innerBlocks), $this->isRoot());

        return $this;
    }

    /**
     * Wraps the content with the given HTML, written as it is on each side.
     *
     * Same shape as `wrap()`: nothing is read from the markup, so `$after` is what closes the
     * elements `$before` opens. An empty side adds nothing.
     *
     * On a node without children, the markup joins the first and the last chunk of the content
     * rather than adding chunks, so the rules of `insertInnerBlockAt()` read it as before:
     * several chunks keep the first children before the last one, and a lone chunk is read with
     * the new markup in it. An empty `<div class="wp-block-group"></div>` wrapped in a `section`
     * still takes them inside the `div`; `<p>Intro</p>` wrapped in a `div` takes them after the
     * paragraph, inside the `div`. A node without any content gets one chunk per non-empty side.
     *
     * @param string $before HTML written before the content, e.g. `<div class="wp-block-group">`.
     * @param string $after HTML written after the content, e.g. `</div>`.
     */
    public function wrapInnerContent(string $before, string $after): self
    {
        // A node without children decides where its first ones go from the number of its chunks:
        // before the last one when there are several, by reading it when it is alone. Adding a
        // chunk on each side would change that, so the new markup joins the chunks at both ends.
        $last = \count($this->innerContent) - 1;
        if ($this->innerBlocks === [] && $last >= 0) {
            $content = $this->innerContent;
            $content[0] = $before . $content[0];
            $content[$last] .= $after;
            $this->innerContent = \array_values($content);

            return $this;
        }

        if ($before !== '') {
            \array_unshift($this->innerContent, $before);
        }
        if ($after !== '') {
            $this->innerContent[] = $after;
        }

        return $this;
    }

    /**
     * Drops every HTML chunk, keeping the placeholders of the children and the separator between them.
     */
    public function clearInnerContent(): self
    {
        $separator = Placeholders::separator($this->innerContent, $this->isRoot());
        $this->innerContent = Placeholders::run(\count($this->innerBlocks), $separator, false, false);

        return $this;
    }

    // -------------------------------------------------------------------------
    //  Attributes
    // -------------------------------------------------------------------------

    /**
     * A numeric attribute name, such as the `0` of `{"0":"a"}`, comes back as an integer key,
     * which is how PHP stores it: the attribute methods take it as such.
     *
     * @return array<string, mixed>
     */
    public function getAttributes(): array
    {
        return $this->attrs;
    }

    public function getAttribute(int|string $name): mixed
    {
        return $this->attrs[$name] ?? null;
    }

    public function hasAttribute(int|string $name): bool
    {
        return \array_key_exists($name, $this->attrs);
    }

    /**
     * @param array<string, mixed> $attributes
     */
    public function setAttributes(array $attributes): self // phpcs:ignore Syde.Classes.DisallowGetterSetter.SetterFound -- Public API.
    {
        $this->attrs = $attributes;

        return $this;
    }

    public function setAttribute(int|string $name, mixed $value): self // phpcs:ignore Syde.Classes.DisallowGetterSetter.SetterFound -- Public API.
    {
        // The same key either way: PHP stores a numeric string name as an integer.
        $this->attrs[(string) $name] = $value;

        return $this;
    }

    public function removeAttribute(int|string $name): self
    {
        unset($this->attrs[$name]);

        return $this;
    }

    /**
     * @param list<int|string> $names
     */
    public function removeAttributes(array $names): self
    {
        foreach ($names as $name) {
            $this->removeAttribute($name);
        }

        return $this;
    }

    public function renameAttribute(int|string $from, int|string $to): self
    {
        // Compared as strings: 0 and '0' are one key, and taking them for two names would set the
        // attribute then remove it.
        if ((string) $from === (string) $to || !$this->hasAttribute($from)) {
            return $this;
        }

        $this->setAttribute($to, $this->getAttribute($from));
        $this->removeAttribute($from);

        return $this;
    }

    public function clearAttributes(): self
    {
        $this->attrs = [];

        return $this;
    }

    /**
     * The classes of the `className` attribute, split on whitespace like an HTML `class`.
     *
     * @return list<string>
     */
    public function getClassNames(): array
    {
        return $this->classNames();
    }

    /**
     * @param string $className One class, or several separated by whitespace: all of them must
     *                          be there. Never true for an empty string.
     */
    public function hasClassName(string $className): bool
    {
        $names = $this->classList($className);

        return $names !== [] && \array_diff($names, $this->classNames()) === [];
    }

    /**
     * Adds the classes the node does not have yet. The attribute is left as written when there
     * is nothing to add, and rewritten with single spaces otherwise. A `className` that is not
     * a string is read as no class, so adding a class replaces it, while `removeClassName()` has
     * nothing to remove and leaves it.
     *
     * @param string $className One class, or several separated by whitespace. An empty string
     *                          adds nothing.
     */
    public function addClassName(string $className): self
    {
        $classNames = $this->classNames();
        $missing = \array_unique(\array_diff($this->classList($className), $classNames));
        if ($missing === []) {
            return $this;
        }

        return $this->setClassNames([...$classNames, ...\array_values($missing)]);
    }

    /**
     * @param string $className One class, or several separated by whitespace.
     */
    public function removeClassName(string $className): self
    {
        $classNames = $this->classNames();
        $kept = \array_values(\array_diff($classNames, $this->classList($className)));
        if (\count($kept) === \count($classNames)) {
            return $this;
        }

        return $this->setClassNames($kept);
    }

    // -------------------------------------------------------------------------
    //  Copy
    // -------------------------------------------------------------------------

    /**
     * A copy is a new subtree: its children are copies too, and it has no parent until it is
     * inserted somewhere. Without this, the copy would share its children with the original,
     * so a change to one would show in both and moving one child would break the other.
     */
    public function __clone()
    {
        $this->parent = null;
        // A copy made during a traversal is not part of it, and its children are its own.
        $this->childrenLocks = 0;
        $this->borrowed = null;

        foreach ($this->innerBlocks as $index => $child) {
            $copy = clone $child;
            $copy->parent = $this;
            $this->innerBlocks[$index] = $copy;
        }
    }

    /**
     * Like a copy, a serialized node is a subtree of its own: the parent is left out, so
     * serializing one block does not take the whole document along, and the node comes back
     * without a parent until it is inserted somewhere.
     *
     * The lock is left out too: a tree serialized from inside a hook comes back outside of any
     * traversal, so the lock a visitor held on it must not come back with it.
     *
     * @return array{blockName: string|null, attrs: array<string, mixed>, innerBlocks: list<BlockNode>, innerContent: list<string|null>}
     */
    public function __serialize(): array
    {
        return [
            'blockName' => $this->blockName,
            'attrs' => $this->attrs,
            'innerBlocks' => $this->innerBlocks,
            'innerContent' => $this->innerContent,
        ];
    }

    /**
     * Checks the payload like the constructor checks its arguments, since `unserialize()` builds
     * the node without going through it.
     *
     * @param array<array-key, mixed> $data
     *
     * @throws InvalidArgumentException When the payload is not one `__serialize()` wrote, which
     *                                  includes a node referenced twice or from its own subtree.
     *                                  Whatever is wrong with a payload, it is this exception.
     */
    public function __unserialize(array $data): void
    {
        // PHP restores the children before their parent, none of them with one. A node that has
        // one already was referenced from its own subtree, which restored it first: a cycle.
        if ($this->parent instanceof self) {
            throw new InvalidArgumentException('Cannot unserialize a block node: the payload lists it inside its own subtree.');
        }

        $blockName = $data['blockName'] ?? null;
        $attrs = $data['attrs'] ?? [];
        $innerBlocks = $data['innerBlocks'] ?? [];
        $innerContent = $data['innerContent'] ?? [];

        if (
            ($blockName !== null && !\is_string($blockName))
            || !\is_array($attrs)
            || !\is_array($innerBlocks)
            || !\is_array($innerContent)
            || ($blockName === null && $innerBlocks !== [])
        ) {
            throw new InvalidArgumentException('Cannot unserialize a block node: the payload does not describe one.');
        }

        $children = $this->unserializedChildren($innerBlocks);

        // The one place besides createRoot() where the root name is read: a root comes back as one.
        $this->blockName = $blockName === self::ROOT_BLOCK_NAME ? $blockName : $this->blockNameFrom($blockName);
        $this->assertChunks($innerContent);
        // Copied one by one: a forged payload can make a chunk a PHP reference to an attribute
        // value or to another chunk, which array_values() keeps, and writing one would then
        // rewrite the other.
        $chunks = [];
        foreach ($innerContent as $chunk) {
            $chunks[] = $chunk;
        }
        $innerContent = $chunks;
        if (\count(\array_keys($innerContent, null, true)) !== \count($children)) {
            throw new InvalidArgumentException('Cannot unserialize a block node: its content does not hold one placeholder per inner block.');
        }

        /** @var array<string, mixed> $attrs */
        $this->attrs = $attrs;
        $this->innerBlocks = $children;
        /** @var list<string|null> $innerContent */
        $this->innerContent = $innerContent;
        $this->childrenLocks = 0;

        // The children are unserialized first, without a parent since none is written.
        foreach ($children as $child) {
            $child->parent = $this;
        }
    }

    /**
     * The inner blocks of a serialized payload, once checked.
     *
     * @param array<mixed> $innerBlocks
     * @return list<BlockNode>
     *
     * @throws InvalidArgumentException
     */
    private function unserializedChildren(array $innerBlocks): array
    {
        $children = [];
        foreach ($innerBlocks as $child) {
            if (!$child instanceof self || $child->blockName === self::ROOT_BLOCK_NAME) {
                throw new InvalidArgumentException('Cannot unserialize a block node: its inner blocks must be block nodes, none of them a root.');
            }
            // A reference in the payload: the same node under two parents, under itself, or
            // twice in this list.
            $id = \spl_object_id($child);
            if ($child === $this || $child->parent instanceof self || isset($children[$id])) {
                throw new InvalidArgumentException('Cannot unserialize a block node: the payload lists the same node in two places.');
            }
            $children[$id] = $child;
        }

        return \array_values($children);
    }

    // -------------------------------------------------------------------------
    //  Serialization
    // -------------------------------------------------------------------------

    /**
     * The node as `parse_blocks()` would give it, with one difference: attributes the parser
     * could not read, which it gives as `null`, are an empty array here.
     *
     * @return BlockArray
     *
     * @throws LogicException When this node is a root, which is a document and not a block: its
     *                        array would carry the root name, and `serialize_block()` would
     *                        write it as a delimiter.
     */
    public function toArray(): array
    {
        if ($this->isRoot()) {
            throw new LogicException('A document root is not a block and has no parse_blocks() array: take the array of each of its inner blocks, or cast the root to a string.');
        }

        return [
            'blockName' => $this->blockName,
            'attrs' => $this->attrs,
            'innerBlocks' => \array_map(static fn (BlockNode $block): array => $block->toArray(), $this->innerBlocks),
            'innerHTML' => $this->getInnerHTML(),
            'innerContent' => $this->innerContent,
        ];
    }

    /**
     * Serializes like `serialize_block()`, straight from the nodes, with one difference:
     * attributes whose names are all numeric and in order are written as a JSON object
     * (`{"0":"a"}`), where `serialize_blocks()` writes a list its own parser no longer reads as
     * a block.
     *
     * @throws RuntimeException When the attributes of a block hold a value JSON cannot encode, or
     *                          a name in invalid UTF-8 that leaves them encoded as a list.
     */
    public function __toString(): string
    {
        $content = '';
        $index = 0;
        foreach ($this->innerContent as $chunk) {
            $content .= $chunk ?? (string) $this->innerBlocks[$index++];
        }

        if ($this->blockName === null || $this->isRoot()) {
            return $content;
        }

        // Writes what get_comment_delimited_block_content() does, which would encode the
        // attributes a second time after the check below.
        $attributes = '';
        if ($this->attrs !== []) {
            // The parser only reads a JSON object from the delimiter, and a list would encode as
            // `["a"]` and swallow the blocks that follow. Cast, it keeps its numeric keys: `{"0":"a"}`.
            $attributes = \serialize_block_attributes(\array_is_list($this->attrs) ? (object) $this->attrs : $this->attrs);
            // Empty when JSON cannot encode a value. A list when WordPress encodes again with the
            // invalid UTF-8 dropped (`mbstring.substitute_character` set to `none`) and is left
            // with names that are all numeric and in order.
            if (!\str_starts_with($attributes, '{')) {
                // phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped
                throw new RuntimeException(\sprintf(
                    'Cannot serialize the attributes of block "%s": they hold a value JSON cannot encode, or a name in invalid UTF-8.',
                    $this->blockName,
                ));
                // phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
            }
            $attributes .= ' ';
        }

        $name = \strip_core_block_namespace($this->blockName);

        // WordPress tests the content with empty(), so "0" also makes a void block.
        if ($content === '' || $content === '0') {
            return \sprintf('<!-- wp:%s %s/-->', $name, $attributes);
        }

        return \sprintf('<!-- wp:%s %s-->%s<!-- /wp:%s -->', $name, $attributes, $content, $name);
    }

    // -------------------------------------------------------------------------
    //  Internals
    // -------------------------------------------------------------------------

    /**
     * @return list<string>
     */
    private function classNames(): array
    {
        $className = $this->getAttribute('className');

        return \is_string($className) ? $this->classList($className) : [];
    }

    /**
     * Splits a class list on the whitespace HTML separates classes with.
     *
     * @return list<string>
     */
    private function classList(string $classNames): array
    {
        $names = \preg_split('/[ \t\n\f\r]+/', $classNames, -1, \PREG_SPLIT_NO_EMPTY);

        return $names === false ? [] : $names;
    }

    /**
     * @param list<string> $classNames
     */
    private function setClassNames(array $classNames): self
    {
        return $classNames === []
            ? $this->removeAttribute('className')
            : $this->setAttribute('className', \implode(' ', $classNames));
    }

    /**
     * Builds the nodes of a list mixing parsed arrays and nodes, checking everything first.
     *
     * A node nested in a parsed array is adopted by the node built from that array, so every
     * array and every node is checked before any array is built: a refusal coming later would
     * otherwise leave a node moved into one that is thrown away.
     *
     * @param array<array<string, mixed>|BlockNode> $blocks
     * @return list<BlockNode>
     */
    private function toNodes(array $blocks): array
    {
        if ($blocks === []) {
            return [];
        }

        $this->assertUnlocked();
        $this->assertNamed();
        $this->assertParsedBlocks($blocks);
        $given = self::givenNodes($blocks);
        $this->assertDistinct($given);
        foreach ($given as $node) {
            $this->assertAdoptable($node);
        }

        $nodes = [];
        foreach ($blocks as $block) {
            $nodes[] = $block instanceof self ? $block : self::create($block);
        }

        return $nodes;
    }

    /**
     * Whether the given blocks hold every child of this node, at the top level or nested in the
     * parsed arrays. Such a list is the new list of children, laid out by `setInnerBlocks()`:
     * building the arrays takes the nested ones out first, and the children left would no longer
     * be every child the node had.
     *
     * @param array<array<string, mixed>|BlockNode> $blocks
     *
     * @throws InvalidArgumentException When the arrays nest blocks deeper than `MAX_DEPTH`.
     */
    private function holdsEveryChild(array $blocks): bool
    {
        // Under a lock the mutator refuses the call, whatever it is given.
        if ($this->innerBlocks === [] || $this->childrenLocks > 0) {
            return false;
        }

        $own = [];
        foreach (self::givenNodes($blocks) as $node) {
            if ($node->parent === $this) {
                $own[\spl_object_id($node)] = true;
            }
        }

        return \count($own) === \count($this->innerBlocks);
    }

    /**
     * Builds the children of this node from a list mixing parsed arrays and nodes.
     *
     * The nodes of the arrays are filled here rather than by the constructor, which would look
     * for nodes passed as such at every level. The caller has checked those already, at any
     * depth, so adopting them cannot be refused halfway.
     *
     * @param array<mixed> $blocks
     * @param int $depth The level of these children as `MAX_DEPTH` counts them.
     * @return list<BlockNode>
     *
     * @throws InvalidArgumentException|LogicException
     */
    private function buildChildren(array $blocks, int $depth): array
    {
        self::assertDepth($depth);

        $children = [];
        $given = [];
        foreach ($blocks as $block) {
            if ($block instanceof self) {
                $children[] = $block;
                $given[] = $block;
                continue;
            }

            self::assertShape($block);
            /** @var ParsedBlock $block */
            /** @var array<string, mixed> $attrs */
            $attrs = $block['attrs'] ?? [];
            $node = new self($block['blockName'] ?? null, $attrs);

            $html = $block['innerHTML'] ?? '';
            $content = $block['innerContent'] ?? ($html === '' ? [] : [$html]);
            $node->assertChunks($content);
            $node->innerContent = \array_is_list($content) ? $content : \array_values($content);

            $innerBlocks = $block['innerBlocks'] ?? [];
            if ($innerBlocks !== []) {
                $node->assertNamed();
                $node->innerBlocks = $node->buildChildren($innerBlocks, $depth + 1);
            }

            $node->innerContent = Placeholders::reconcile($node->innerContent, \count($node->innerBlocks), false);
            $node->parent = $this;
            $children[] = $node;
        }

        if ($given !== []) {
            $this->adoptAll($given);
        }

        return $children;
    }

    /**
     * Checks what the constructor would reject in the parsed arrays of a list, at any depth,
     * before any node is built from them.
     *
     * @param array<mixed> $blocks
     *
     * @throws InvalidArgumentException|LogicException
     */
    private function assertParsedBlocks(array $blocks, int $depth = 1): void
    {
        self::assertDepth($depth);

        foreach ($blocks as $block) {
            if ($block instanceof self) {
                continue;
            }

            self::assertShape($block);
            /** @var ParsedBlock $block */
            $blockName = $block['blockName'] ?? null;
            $this->blockNameFrom($blockName);
            $this->assertChunks($block['innerContent'] ?? []);

            $innerBlocks = $block['innerBlocks'] ?? [];
            if ($innerBlocks === []) {
                continue;
            }

            if ($blockName === null) {
                throw $this->freeformParent();
            }
            $this->assertParsedBlocks($innerBlocks, $depth + 1);
        }
    }

    /**
     * The nodes passed as such in a list of parsed arrays and nodes, at any depth.
     *
     * @param array<mixed> $blocks
     * @return list<BlockNode>
     */
    private static function givenNodes(array $blocks, int $depth = 1): array
    {
        self::assertDepth($depth);

        $given = [];
        foreach ($blocks as $block) {
            if ($block instanceof self) {
                $given[] = $block;
                continue;
            }

            $innerBlocks = \is_array($block) ? ($block['innerBlocks'] ?? []) : [];
            if (\is_array($innerBlocks) && $innerBlocks !== []) {
                \array_push($given, ...self::givenNodes($innerBlocks, $depth + 1));
            }
        }

        return $given;
    }

    /**
     * Checks that a block has the types `parse_blocks()` gives its keys, so that a wrong one is
     * reported as such rather than as a type error from deep inside the build.
     *
     * @phpstan-assert array<string, mixed> $block
     *
     * @throws InvalidArgumentException
     */
    private static function assertShape(mixed $block): void
    {
        // Every block of a parsed document passes here, so the valid case is one condition.
        if (
            \is_array($block)
            && \array_key_exists('blockName', $block)
            && \is_string($block['blockName'] ?? '')
            && \is_array($block['attrs'] ?? [])
            && \is_array($block['innerBlocks'] ?? [])
            && \is_array($block['innerContent'] ?? [])
            && \is_string($block['innerHTML'] ?? '')
        ) {
            return;
        }

        self::refuseShape($block);
    }

    /**
     * Says what is wrong with a value `assertShape()` did not take for a parsed block.
     *
     * @throws InvalidArgumentException
     */
    private static function refuseShape(mixed $block): void
    {
        if (!\is_array($block)) {
            throw new InvalidArgumentException(\sprintf('A block must be a BlockNode or a parse_blocks() array, %s given.', \get_debug_type($block))); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
        }

        // Without it, an array written with other keys, such as `name`, would build an empty
        // freeform node and lose the block.
        if (!\array_key_exists('blockName', $block)) {
            throw new InvalidArgumentException('Invalid parsed block: the "blockName" key is missing. Give it null for freeform content.');
        }

        $expected = [
            'blockName' => 'a string or null',
            'attrs' => 'an array',
            'innerBlocks' => 'an array',
            'innerContent' => 'an array',
            'innerHTML' => 'a string',
        ];
        foreach ($expected as $key => $type) {
            $value = $block[$key] ?? null;
            if ($value === null || ($type === 'an array' ? \is_array($value) : \is_string($value))) {
                continue;
            }

            // phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped
            throw new InvalidArgumentException(\sprintf(
                'Invalid parsed block: "%s" must be %s, %s given.',
                $key,
                $type,
                \get_debug_type($value),
            ));
            // phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
        }
    }

    /**
     * @throws InvalidArgumentException When the arrays nest blocks deeper than `MAX_DEPTH`.
     */
    private static function assertDepth(int $depth): void
    {
        if ($depth > self::MAX_DEPTH) {
            throw new InvalidArgumentException(\sprintf('Blocks are nested more than %d levels deep.', self::MAX_DEPTH)); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
        }
    }

    /**
     * The name as the parser reads it back from a delimiter: a name without a namespace belongs
     * to `core`, so `paragraph` and `core/paragraph` are one block and are stored as one name.
     * Kept as given, a visitor matching `core/paragraph` would miss the node until a reparse.
     *
     * @throws InvalidArgumentException When the name would not survive a serialize and reparse.
     */
    private function blockNameFrom(?string $blockName): ?string
    {
        if ($blockName === null) {
            return null;
        }

        if ($blockName === self::ROOT_BLOCK_NAME) {
            // phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped
            throw new InvalidArgumentException(\sprintf(
                '"%s" is not a block name: a root has no delimiters to write it in. Use BlockNode::createRoot() for a document root.',
                self::ROOT_BLOCK_NAME,
            ));
            // phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
        }

        if (\preg_match(self::BLOCK_NAME_PATTERN, $blockName) !== 1) {
            // The name can come from a document: only its start goes into the message, escaped
            // so that the message stays printable ASCII.
            $length = \strlen($blockName);
            // phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped
            throw new InvalidArgumentException(\sprintf(
                'Invalid block name "%s"%s: expected a lowercase name such as "paragraph" or "core/paragraph".',
                \addcslashes(\substr($blockName, 0, 64), "\0..\37\"\\\177..\377"),
                $length > 64 ? \sprintf('... (%d bytes)', $length) : '',
            ));
            // phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
        }

        return \str_contains($blockName, '/') ? $blockName : 'core/' . $blockName;
    }

    /**
     * A freeform node serializes without delimiters, so its children would be written straight
     * into its parent and reparse as that many siblings.
     *
     * @throws LogicException
     */
    private function assertNamed(): void
    {
        if ($this->blockName === null) {
            throw $this->freeformParent();
        }
    }

    private function freeformParent(): LogicException
    {
        return new LogicException('Cannot add inner blocks to a freeform node: it has no delimiters to hold them, give it a block name.');
    }

    /**
     * How the node is named in an exception message.
     */
    private function label(): string
    {
        return $this->blockName ?? '(freeform)';
    }

    /**
     * The refusal of an index that is not one of a child, `$count` being the number of children.
     */
    private function noInnerBlockAt(int $index, int $count): OutOfRangeException
    {
        // phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped
        return new OutOfRangeException($count === 0
            ? \sprintf('No inner block at index %d: "%s" has no inner blocks.', $index, $this->label())
            : \sprintf('No inner block at index %d, valid indexes are 0 to %d.', $index, $count - 1));
        // phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
    }

    /**
     * Makes this node the parent of the given nodes. Callers check `assertAdoptable()` on each
     * of them first, before changing anything.
     *
     * A block belongs to one parent, so attaching it here takes it away from its former one.
     * Without this, moving a block would silently duplicate it: it would stay in its former
     * parent's children while its own pointer names the new one. The removals are grouped by
     * former parent and made in one pass each, so moving many children stays linear.
     *
     * @param list<BlockNode> $nodes
     */
    private function adoptAll(array $nodes): void
    {
        $formers = [];
        $leaving = [];
        foreach ($nodes as $node) {
            if ($node->parent instanceof self && $node->parent !== $this) {
                $id = \spl_object_id($node->parent);
                $formers[$id] = $node->parent;
                $leaving[$id][] = $node;
            }
        }
        foreach ($leaving as $id => $group) {
            $formers[$id]->removeChildren($group);
        }

        foreach ($nodes as $node) {
            $node->parent = $this;
        }
    }

    /**
     * Takes the given children out of this node in one pass, placeholders included. Nodes that
     * are not children of this node are skipped.
     *
     * @param list<BlockNode> $nodes
     * @return list<int> The indexes the nodes had, in ascending order.
     */
    private function removeChildren(array $nodes): array
    {
        $this->assertUnlocked();

        // One node, which is every move of a single block: looked up and cut out by the engine
        // rather than in a pass over the children written here.
        if (\count($nodes) === 1) {
            $index = $this->indexOf($nodes[0]);
            if ($index === null) {
                return [];
            }

            Placeholders::replace($this->innerContent, $index, 0, \count($this->innerBlocks), '');
            $this->spliceChildren($index, 1, []);
            $this->detach($nodes[0]);

            return [$index];
        }

        $leaving = [];
        foreach ($nodes as $node) {
            $leaving[\spl_object_id($node)] = true;
        }

        $indexes = [];
        $kept = [];
        foreach ($this->innerBlocks as $index => $child) {
            if (isset($leaving[\spl_object_id($child)])) {
                $indexes[] = $index;
                continue;
            }

            $kept[] = $child;
        }
        if ($indexes === []) {
            return [];
        }

        $this->innerContent = Placeholders::replaceMany($this->innerContent, \array_fill_keys($indexes, 0), \count($this->innerBlocks), $this->isRoot());
        foreach ($indexes as $index) {
            $this->detach($this->innerBlocks[$index]);
        }
        $this->innerBlocks = $kept;

        return $indexes;
    }

    /**
     * Rejects a child that would close a cycle, that is one whose subtree already holds this
     * node, that holds a node still listed elsewhere, or that a visitor's lock keeps in its
     * current parent.
     *
     * Called before any mutation so that a refused node never leaves the tree half-changed. The
     * walk goes through children rather than parents because a parent pointer only records one
     * of the lists a node may sit in, while the children lists are what gets serialized.
     *
     * @param BlockNode|null $replacing The child of this node the given node takes the place of. A
     *                                  wrapper built from a hook holds it while it is still listed
     *                                  here, which is the one case where a held node may point
     *                                  elsewhere.
     * @return int How many times the node holds `$replacing` that way. The caller adds them up
     *             over the nodes taking its place, see `assertHeldOnce()`.
     *
     * @throws LogicException
     */
    private function assertAdoptable(BlockNode $node, ?BlockNode $replacing = null): int
    {
        $this->assertNotRoot($node->blockName);
        // The borrowed child itself, even in its own place: adopting it would take it from the
        // parent that still lists it.
        if ($node === $this->borrowedChild()) {
            throw $this->borrowedTwice($node, $node); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
        }
        // Replacing the borrowed child by a node that holds it is how a wrapper is put inside another.
        $forbidden = $this->borrowedChild($replacing);

        $held = 0;
        $pending = [$node];
        while ($pending !== []) {
            $current = \array_pop($pending);
            if ($current === $forbidden) {
                throw $this->borrowedTwice($node, $current); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
            }
            if ($current === $this) {
                // phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped
                throw new LogicException(\sprintf(
                    'Cannot add block "%s" to "%s": that would close a cycle, the block already holds it.',
                    $node->label(),
                    $this->label(),
                ));
                // phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
            }

            foreach ($current->innerBlocks as $child) {
                $pending[] = $child;
                if ($child->parent === $current) {
                    continue;
                }
                if ($child !== $replacing) {
                    throw $this->heldElsewhere($node, $child); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
                }
                $held++;
            }
        }

        $this->assertFreeToLeave($node);

        return $held;
    }

    /**
     * Adopting a node takes it from its parent, which is what the lock on that parent forbids.
     *
     * @throws LogicException When a visitor is visiting the children of the parent of the node.
     */
    private function assertFreeToLeave(BlockNode $node): void
    {
        $parent = $node->parent;
        if ($parent instanceof self && $parent !== $this && $parent->childrenLocks > 0 && $parent->indexOf($node) !== null) {
            // phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped
            throw new LogicException(\sprintf(
                'Cannot move block "%s" out of "%s" while a visitor is visiting its children. To put it inside a new block, return BlockNode::wrap() of it from leave(); to have it somewhere else as well, use a clone.',
                $node->label(),
                $parent->label(),
            ));
            // phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
        }
    }

    /**
     * The child this node lists without being its parent, when it is a wrapper built from a hook
     * that the traverser has not swapped in yet.
     *
     * @param BlockNode|null $except The child being replaced, which a replacement may hold.
     */
    private function borrowedChild(?BlockNode $except = null): ?BlockNode
    {
        $borrowed = $this->borrowed;

        return $borrowed === $except || $borrowed?->parent === $this ? null : $borrowed;
    }

    /**
     * The refusal of a node that is, or holds, the child a wrapper built from a hook already
     * lists: the child would be listed twice in the wrapper, and serialize twice.
     */
    private function borrowedTwice(BlockNode $node, BlockNode $borrowed): LogicException
    {
        // phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped
        return new LogicException(\sprintf(
            'Cannot add block "%s" to "%s": this wrapper already lists "%s", which %s. Return the wrapper from leave(), or put it in the place of that block.',
            $node->label(),
            $this->label(),
            $borrowed->label(),
            $borrowed->parent instanceof self ? \sprintf('still belongs to "%s"', $borrowed->parent->label()) : 'no longer has a parent',
        ));
        // phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
    }

    /**
     * The refusal of a node that holds a block whose parent is another node.
     */
    private function heldElsewhere(BlockNode $node, BlockNode $held): LogicException
    {
        // phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped
        return new LogicException(\sprintf(
            'Cannot add block "%s" to "%s": it holds "%s", which %s. Wrap only the node being left, and return the wrapper from leave().',
            $node->label(),
            $this->label(),
            $held->label(),
            $held->parent instanceof self ? \sprintf('is still listed under "%s"', $held->parent->label()) : 'no longer has a parent',
        ));
        // phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
    }

    /**
     * A replaced child can come back once among the nodes taking its place: as itself, or held
     * by one wrapper built from a hook. More than that and it would be listed in two places,
     * serialize twice and share every change.
     *
     * @param int $holders How many times the replacements list or hold the child.
     *
     * @throws LogicException
     */
    private function assertHeldOnce(BlockNode $old, int $holders): void
    {
        if ($holders <= 1) {
            return;
        }

        // phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped
        throw new LogicException(\sprintf(
            'Cannot replace block "%s" under "%s" by nodes that list or hold it %d times: a block appears at most once in the tree. Return a copy for the others.',
            $old->label(),
            $this->label(),
            $holders,
        ));
        // phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
    }

    /**
     * Anything but a string or a `null` placeholder would serialize one way and read another:
     * `__toString()` concatenates the chunk, `getInnerHTML()` skips it.
     *
     * @param array<mixed> $content
     *
     * @throws InvalidArgumentException
     */
    private function assertChunks(array $content): void
    {
        foreach ($content as $position => $chunk) {
            if ($chunk !== null && !\is_string($chunk)) {
                // phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped
                throw new InvalidArgumentException(\sprintf(
                    'innerContent must hold HTML strings and null placeholders, found %s at position %s.',
                    \get_debug_type($chunk),
                    $position,
                ));
                // phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
            }
        }
    }

    /**
     * A root serializes without delimiters and resets the depth of its children, so nesting one
     * would write its blocks straight into this node and reparse as that many children.
     *
     * @throws LogicException
     */
    private function assertNotRoot(?string $blockName): void
    {
        if ($blockName !== self::ROOT_BLOCK_NAME) {
            return;
        }

        // phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped
        throw new LogicException(\sprintf(
            'Cannot add a root node to "%s": a root has no delimiters, use its inner blocks instead.',
            $this->label(),
        ));
        // phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
    }

    /**
     * @throws LogicException When a traversal is visiting the children.
     */
    private function assertUnlocked(): void
    {
        if ($this->childrenLocks === 0) {
            return;
        }

        // phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped
        throw new LogicException(\sprintf(
            'Cannot change the children of "%s" while a visitor is visiting them. Visitors must not mutate ancestors or siblings; return a value from leave() instead.',
            $this->label(),
        ));
        // phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
    }

    /**
     * Rejects a list holding the same node twice: it would serialize twice and share every change.
     *
     * @param list<BlockNode> $nodes
     *
     * @throws LogicException
     */
    private function assertDistinct(array $nodes): void
    {
        $seen = [];
        foreach ($nodes as $node) {
            $id = \spl_object_id($node);
            if (isset($seen[$id])) {
                // phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped
                throw new LogicException(\sprintf(
                    'Cannot add block "%s" to "%s" twice: a block appears at most once in the tree.',
                    $node->label(),
                    $this->label(),
                ));
                // phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
            }
            $seen[$id] = true;
        }
    }

    /**
     * Puts the given nodes in place of the child at the given index, in both lists.
     *
     * @param list<BlockNode> $replacements
     */
    private function spliceChild(int $index, array $replacements, string $separator): void
    {
        if (\count($replacements) === 1) {
            // A swap leaves the placeholder where it is. Written in place: going through a copy
            // of the list would cost its length on every swap, which makes replacing each child
            // of a wide parent from enter() quadratic. Overwriting an existing index keeps a list.
            $this->innerBlocks[$index] = $replacements[0]; // @phpstan-ignore assign.propertyType

            return;
        }

        Placeholders::replace($this->innerContent, $index, \count($replacements), \count($this->innerBlocks), $separator);
        $this->spliceChildren($index, 1, $replacements);
    }

    /**
     * `array_splice()` on the children, without its cost at the end of a long list: it rebuilds
     * the whole list even there, which made appending children one by one, or removing them
     * from the last one down, quadratic.
     *
     * @param list<BlockNode> $nodes
     */
    private function spliceChildren(int $index, int $length, array $nodes): void
    {
        if ($index + $length !== \count($this->innerBlocks)) {
            \array_splice($this->innerBlocks, $index, $length, $nodes);

            return;
        }

        for ($i = 0; $i < $length; $i++) {
            \array_pop($this->innerBlocks);
        }
        \array_push($this->innerBlocks, ...$nodes);
    }

    /**
     * Checks a batch for `applyReplacements()` before anything changes.
     *
     * @param array<int, list<BlockNode>> $replacements
     * @return list<BlockNode> Every replacement node.
     *
     * @throws OutOfRangeException|LogicException
     */
    private function assertReplacements(array $replacements): array
    {
        $count = \count($this->innerBlocks);
        $adopted = [];
        foreach ($replacements as $index => $nodes) {
            if ($index < 0 || $index >= $count) {
                throw $this->noInnerBlockAt($index, $count); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
            }

            $old = $this->innerBlocks[$index];
            $holders = 0;
            foreach ($nodes as $node) {
                if ($node->parent === $this && $node !== $old) {
                    // phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped
                    throw new LogicException(\sprintf(
                        'Cannot replace child %d of "%s" by one of its siblings, use replaceInnerBlockAt() to move a child.',
                        $index,
                        $this->label(),
                    ));
                    // phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
                }
                $holders += $this->assertAdoptable($node, $old) + ($node === $old ? 1 : 0);
                $adopted[] = $node;
            }
            $this->assertHeldOnce($old, $holders);
        }
        $this->assertDistinct($adopted);

        return $adopted;
    }

    /**
     * Takes out the given nodes that are already children of this node, so that adding them
     * back moves them instead of listing them twice.
     *
     * @param list<BlockNode> $nodes
     * @param BlockNode|null $kept The child being replaced, which stays where it is.
     * @return int The index, shifted by the children taken out before it.
     */
    private function removeOwnChildren(array $nodes, int $index, ?BlockNode $kept = null): int
    {
        $own = [];
        foreach ($nodes as $node) {
            if ($node !== $kept && $node->parent === $this) {
                $own[] = $node;
            }
        }
        if ($own === []) {
            return $index;
        }

        // The indexes come back in the coordinates of the list before the removal, so they are
        // compared with the target as it was, not with the target being shifted.
        $shifted = $index;
        foreach ($this->removeChildren($own) as $from) {
            if ($from < $index) {
                $shifted--;
            }
        }

        return $shifted;
    }

    /**
     * Forgets the parent of a node that was taken out of the children, when it still points here.
     * A child borrowed from its locked parent keeps that parent and is only forgotten.
     */
    private function detach(BlockNode $node): void
    {
        if ($node->parent === $this) {
            $node->parent = null;
        }
        if ($node === $this->borrowed) {
            $this->borrowed = null;
        }
    }

    /**
     * Gives a replaced child to the replacement that holds it, a wrapper built from a hook, or
     * detaches it when none does.
     *
     * @param list<BlockNode> $replacements
     */
    private function handOver(BlockNode $old, array $replacements): void
    {
        // A wrapper built from a hook lists a child that still belongs to its locked parent. That
        // child is not this node's to give: handing it to a replacement would point it away from
        // the parent that still lists it, and a later move would leave it listed twice.
        if ($old->parent !== $this) {
            $this->detach($old);

            return;
        }

        $pending = $replacements;
        while ($pending !== []) {
            $current = \array_pop($pending);
            if (\in_array($old, $current->innerBlocks, true)) {
                $old->parent = $current;
                $current->borrowed = null;

                return;
            }

            \array_push($pending, ...$current->innerBlocks);
        }

        $this->detach($old);
    }

    /**
     * Prepares a node without children for its first ones.
     *
     * A container the parser left empty keeps its opening and closing markup in a single chunk,
     * so the chunk is cut where its children go (see `Tags::emptyPosition()`) and they land
     * between the two halves; otherwise they would serialize after the wrapper instead of inside
     * it. Only called when the first children are inserted: the constructor and
     * `setInnerContent()` never cut a chunk, they put the placeholders after it.
     *
     * Nothing tells a chunk the parser left from one set by hand, nor a container from an
     * element holding text, so a lone `<p>Intro</p>` is cut before `</p>` like `<li>Item</li>`,
     * where a nested list does belong.
     */
    private function splitEmptyContainer(): void
    {
        if (\count($this->innerContent) !== 1) {
            return;
        }

        $chunk = (string) $this->innerContent[0];
        $position = Tags::emptyPosition($chunk);
        if ($position !== null && $position > 0) {
            $this->innerContent = [\substr($chunk, 0, $position), \substr($chunk, $position)];
        }
    }
}
