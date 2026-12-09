<?php

declare(strict_types=1);

// phpcs:disable PSR1.Files.SideEffects.FoundWithSymbols -- A bootstrap: it defines the two constants WordPress needs and loads its files.

$root = realpath(__DIR__ . '/..');
if ($root === false) {
    throw new RuntimeException('Could not resolve root directory');
}

define('ABSPATH', $root . '/tmp/wordpress/'); // phpcs:ignore Syde.PHP.DisallowTopLevelDefine.Found
define('WPINC', 'wp-includes'); // phpcs:ignore Syde.PHP.DisallowTopLevelDefine.Found

require $root . '/vendor/autoload.php';
require ABSPATH . WPINC . '/plugin.php';
require ABSPATH . WPINC . '/functions.php';
require ABSPATH . WPINC . '/blocks.php';
require ABSPATH . WPINC . '/class-wp-block-parser-block.php';
require ABSPATH . WPINC . '/class-wp-block-parser-frame.php';
require ABSPATH . WPINC . '/class-wp-block-parser.php';
require ABSPATH . WPINC . '/class-wp-token-map.php';
require ABSPATH . WPINC . '/html-api/html5-named-character-references.php';
require ABSPATH . WPINC . '/html-api/class-wp-html-attribute-token.php';
require ABSPATH . WPINC . '/html-api/class-wp-html-span.php';
require ABSPATH . WPINC . '/html-api/class-wp-html-text-replacement.php';
require ABSPATH . WPINC . '/html-api/class-wp-html-decoder.php';
require ABSPATH . WPINC . '/html-api/class-wp-html-tag-processor.php';
