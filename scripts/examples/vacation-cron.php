#!/usr/bin/env php
<?php

use PostfixAdmin\VirtualVacation\VacationCli;

if (PHP_SAPI !== 'cli') {
    exit(1);
}

// Keep existing cron jobs working with the shared expiration command.
require_once __DIR__ . '/../vacation.php';
array_splice($argv, 1, 0, ['--expire']);
exit((new VacationCli(projectRoot: dirname(__DIR__, 2)))->run($argv));
