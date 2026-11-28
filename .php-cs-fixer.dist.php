<?php

declare(strict_types=1);

// Spec V4.3.3 §29.1 "composer cs-check": PER Coding Style. PHP-CS-Fixer ships
// no 3.1 set yet; the 3.0 set applies the 3.1 points E-045/E-046 name
// (`fn(` without a space, a blank line after the namespace, no hard limit).
return (new PhpCsFixer\Config())
    ->setRiskyAllowed(true)
    ->setRules([
        '@PER-CS3x0' => true,
        '@PER-CS3x0:risky' => true,
        'declare_strict_types' => true,
        'no_unused_imports' => true,
        'ordered_imports' => true,
    ])
    ->setFinder(PhpCsFixer\Finder::create()->in([__DIR__ . '/src', __DIR__ . '/tests', __DIR__ . '/tools'])->append([__FILE__, __DIR__ . '/devkit.php']));
