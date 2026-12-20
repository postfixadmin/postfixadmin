#!/usr/bin/env php
<?php

declare(strict_types=1);

use PostfixAdmin\VirtualVacation\VacationCli;

// Preserve the original installation path and its public PHP classes.
require_once dirname(__DIR__) . '/scripts/vacation.php';
foreach (glob(dirname(__DIR__) . '/model/Vacation/*.php') as $service) {
    require_once $service;
}
if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    if (PHP_SAPI !== 'cli') {
        exit(1);
    }
    exit((new VacationCli(projectRoot: dirname(__DIR__)))->run($argv));
}
