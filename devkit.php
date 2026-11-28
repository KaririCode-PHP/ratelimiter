<?php

declare(strict_types=1);

// KaririCode Devkit (kcode) installs the toolchain into .kcode/ and runs it
// with the configs committed at the root (ADR-008). Versions are exact, so
// every run uses the toolchain the gates were last verified with (§32).
// nyholm/psr7 is not a tool: the middleware tests need a PSR-7 and PSR-17
// implementation that shares psr/http-message and psr/http-factory with the
// runtime, so it stays in require-dev and resolves in the same tree.
return [
    'root_configs' => true,
    'tools' => [
        'phpunit' => '11.5.56',
        'phpstan' => '2.3.7',
        'psalm' => '6.19.1',
        'php-cs-fixer' => '3.95.27',
        'infection/infection' => '0.35.5',
        'tomasvotruba/cognitive-complexity' => '1.2.0',
    ],
];
