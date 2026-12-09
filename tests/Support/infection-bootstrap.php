<?php

declare(strict_types=1);

// Bootstrap of the Infection process itself, set in infection.json5.dist.
//
// Infection reflects every class of src/ while it generates mutants, outside WordPress, and the
// anonymous class of Internal\Tags::emptyPosition() extends WP_HTML_Tag_Processor. The class is
// loaded on demand from the WordPress install the test bootstrap sets up, which the initial test
// run has done by the time the mutants are generated.
spl_autoload_register(static function (string $class): void {
    if ($class !== 'WP_HTML_Tag_Processor') {
        return;
    }

    $file = dirname(__DIR__, 2) . '/tmp/wordpress/wp-includes/html-api/class-wp-html-tag-processor.php';
    if (is_file($file)) {
        require_once $file;
    }
});
