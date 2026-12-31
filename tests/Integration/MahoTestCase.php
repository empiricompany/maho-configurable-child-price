<?php

/**
 * Base class for tests that need a running Maho installation.
 *
 * The store is installed by tests/pest-with-test-db.php inside the package and
 * skipped when app/etc/local.xml is missing, so a plain "composer test" stays
 * green on a checkout without a test database.
 *
 * SPDX-FileCopyrightText: 2026 Tony MageMEGA <https://magemega.com>
 * SPDX-License-Identifier: OSL-3.0
 */

declare(strict_types=1);

namespace Empiricompany\ConfigurableChildPrice\Tests\Integration;

use Mage;
use Maho\Db\Adapter\AdapterInterface;
use PHPUnit\Framework\TestCase as BaseTestCase;

abstract class MahoTestCase extends BaseTestCase
{
    private bool $bootstrapped = false;

    private static bool $apiAutoloaderRegistered = false;

    protected function setUp(): void
    {
        parent::setUp();

        $root = dirname(__DIR__, 2);
        if (!is_file($root . '/app/etc/local.xml')) {
            self::markTestSkipped('No test store installed: run "composer test:db".');
        }

        if (!self::$apiAutoloaderRegistered) {
            $apiCodeDir = $root . '/vendor/mahocommerce/maho/app/code/core';
            spl_autoload_register(static function (string $class) use ($apiCodeDir): void {
                if (!preg_match('#^(Mage|Maho)\\\\[A-Za-z0-9_]+\\\\Api\\\\#', $class)) {
                    return;
                }
                $file = $apiCodeDir . '/' . str_replace('\\', '/', $class) . '.php';
                if (is_file($file)) {
                    require_once $file;
                }
            });
            self::$apiAutoloaderRegistered = true;
        }

        Mage::setRoot($root);
        Mage::register('isSecureArea', true);
        Mage::app('admin');
        Mage::app()->addEventArea(\Mage_Core_Model_App_Area::AREA_GLOBAL);
        Mage::app()->setCurrentStore(1);
        $this->bootstrapped = true;
    }

    protected function tearDown(): void
    {
        if ($this->bootstrapped) {
            Mage::unregister('isSecureArea');
            Mage::reset();
            restore_error_handler();
            restore_exception_handler();
        }

        parent::tearDown();
    }

    protected function adapter(): AdapterInterface
    {
        $adapter = Mage::getSingleton('core/resource')->getConnection('core_write');
        if (!$adapter instanceof AdapterInterface) {
            throw new \RuntimeException('Core write adapter is not available.');
        }
        return $adapter;
    }

    protected function table(string $alias): string
    {
        return Mage::getSingleton('core/resource')->getTableName($alias);
    }
}
