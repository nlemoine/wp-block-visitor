<?php

declare(strict_types=1);

namespace n5s\BlockVisitor\Tests\Integration;

use n5s\BlockVisitor\BlockTraverser;
use n5s\BlockVisitor\Examples\AccordionToDetailsVisitor;
use n5s\BlockVisitor\Tests\TestCase;

final class AccordionToDetailsVisitorTest extends TestCase
{
    public function testMigratesItemsToDetailsAndUnwrapsTheAccordion(): void
    {
        $migrated = (string) (new BlockTraverser(new AccordionToDetailsVisitor()))->traverse(self::fixture('accordion.html'));

        $expected = <<<'HTML'
            <!-- wp:heading -->
            <h2 class="wp-block-heading">FAQ</h2>
            <!-- /wp:heading -->

            <!-- wp:details {"showContent":true} -->
            <details class="wp-block-details" name="acme-accordion-1" open><summary>Shipping &amp; returns</summary><!-- wp:paragraph -->
            <p>Free over 50 €.</p>
            <!-- /wp:paragraph -->

            <!-- wp:list -->
            <ul class="wp-block-list"><!-- wp:list-item -->
            <li>Europe</li>
            <!-- /wp:list-item --></ul>
            <!-- /wp:list --></details>
            <!-- /wp:details --><!-- wp:details -->
            <details class="wp-block-details" name="acme-accordion-1"><summary>Warranty</summary><!-- wp:paragraph -->
            <p>Two years.</p>
            <!-- /wp:paragraph --></details>
            <!-- /wp:details -->

            <!-- wp:paragraph -->
            <p>Still lost?</p>
            <!-- /wp:paragraph -->

            HTML;

        $this->assertSame($expected, $migrated);
        $this->assertSame($migrated, serialize_blocks(parse_blocks($migrated)));
    }

    public function testRunningTheMigrationTwiceChangesNothing(): void
    {
        $traverser = new BlockTraverser(new AccordionToDetailsVisitor());
        $migrated = (string) $traverser->traverse(self::fixture('accordion.html'));

        $this->assertSame($migrated, (string) $traverser->traverse($migrated));
    }

    public function testNonExclusiveAccordionsGetNoNameAndNestedOnesKeepTheirOwn(): void
    {
        $content = '<!-- wp:acme/accordion {"exclusive":true} --><div>'
            . '<!-- wp:acme/accordion-item {"title":"Outer"} --><div>'
            . '<!-- wp:acme/accordion --><div>'
            . '<!-- wp:acme/accordion-item {"title":"<b>Inner</b>"} --><div></div><!-- /wp:acme/accordion-item -->'
            . '</div><!-- /wp:acme/accordion -->'
            . '</div><!-- /wp:acme/accordion-item -->'
            . '</div><!-- /wp:acme/accordion -->';

        $root = (new BlockTraverser(new AccordionToDetailsVisitor()))->traverse($content);

        $outer = $root->getInnerBlocks()[0];
        $inner = $outer->getInnerBlocks()[0];
        $this->assertSame('core/details', $outer->getBlockName());
        $this->assertSame([], $outer->getAttributes());
        $this->assertStringStartsWith("\n<details class=\"wp-block-details\" name=\"acme-accordion-1\"><summary>Outer</summary>", $outer->getInnerHTML());
        $this->assertSame('core/details', $inner->getBlockName());
        $this->assertSame("\n<details class=\"wp-block-details\"><summary>&lt;b&gt;Inner&lt;/b&gt;</summary></details>\n", $inner->getInnerHTML());
    }
}
