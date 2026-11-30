<?php

declare(strict_types=1);

use PhpCsFixer\{Config, Finder};

$finder = (new Finder())
    ->in(__DIR__)
    ->exclude([
        'tests/bootstrap',
    ]);

$rules = require __DIR__ . '/../.php-cs-fixer.rules.php';

return (new Config())
    ->setRiskyAllowed(false)
    ->setRules($rules)
    ->setFinder($finder);
