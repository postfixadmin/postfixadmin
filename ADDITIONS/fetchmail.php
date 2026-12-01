#!/usr/bin/env php
<?php

declare(strict_types=1);

namespace PostfixAdmin\Fetchmail;

require_once __DIR__ . '/fetchmail-runtime.php';

if (PHP_SAPI === 'cli' && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    exit(main($argv));
}
