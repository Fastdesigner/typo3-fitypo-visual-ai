<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

// UD Media invokes a PHP file by absolute path. Run TYPO3's regular command.
$root = dirname(__DIR__, 3);
if (!chdir($root) || !is_file('vendor/bin/typo3')) {
    exit(1);
}
$_SERVER['argv'] = $GLOBALS['argv'] = [$_SERVER['argv'][0], 'ficms-media:work'];
$_SERVER['argc'] = $GLOBALS['argc'] = 2;
require 'vendor/bin/typo3';
