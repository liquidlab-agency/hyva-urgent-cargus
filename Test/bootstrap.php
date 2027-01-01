<?php

/**
 * Copyright © - LiquidLab Agency - All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

/*
 * Loads Magento's composer autoloader (MAGENTO_AUTOLOAD, else vendor/autoload.php when the module is installed
 * under vendor/liquidlab-agency) and maps the module namespace to this checkout, so the tests also run from a
 * clone outside vendor.
 */
$autoload = getenv('MAGENTO_AUTOLOAD') ?: dirname(__DIR__, 3) . '/autoload.php';
if (!is_file($autoload)) {
    throw new RuntimeException("Magento autoloader not found at $autoload; set MAGENTO_AUTOLOAD.");
}
require $autoload;

if (!function_exists('__')) {
    require_once dirname((string) (new ReflectionClass(\Magento\Framework\Phrase::class))->getFileName())
        . '/Phrase/__.php';
}

spl_autoload_register(static function (string $class): void {
    $prefix = 'Liquidlab\\HyvaCargus\\';
    if (strncmp($class, $prefix, strlen($prefix)) !== 0) {
        return;
    }
    $file = dirname(__DIR__) . '/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
    if (is_file($file)) {
        require $file;
    }
}, true, true);
