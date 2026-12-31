<?php

/**
 * SPDX-FileCopyrightText: 2026 Tony MageMEGA <https://magemega.com>
 * SPDX-License-Identifier: OSL-3.0
 */

declare(strict_types=1);

/*
 * Templates need the same rules as PHP sources, minus the four rules that
 * misbehave on files with inline HTML.
 */
$config = require __DIR__ . '/.php-cs-fixer.php';
$dirs = array_values(array_filter([
    __DIR__ . '/app',
    __DIR__ . '/lib',
    __DIR__ . '/public',
    __DIR__ . '/src',
], 'is_dir'));
return $config
    ->setRules([
        ...$config->getRules(),
        'no_break_comment' => false,
        'statement_indentation' => false,
        'blank_line_after_opening_tag' => false,
        'single_line_comment_spacing' => false,
    ])
    ->setCacheFile(__DIR__ . '/.php-cs-fixer.phtml.cache')
    ->setFinder(
        PhpCsFixer\Finder::create()
            ->in($dirs !== [] ? $dirs : [__DIR__])
            ->name('*.phtml')
            ->notName('*.php')
            ->ignoreDotFiles(true)
            ->ignoreVCS(true),
    );
