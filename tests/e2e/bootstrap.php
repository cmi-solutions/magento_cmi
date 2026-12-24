<?php

declare(strict_types=1);

/**
 * Boots Magento for the bench scripts (run inside a shop container, as www-data).
 */

use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\State;
use Magento\Framework\ObjectManagerInterface;

require '/var/www/html/app/bootstrap.php';

/** Addresses of the mock CMI that the bench's app/etc/env.php allows (see UrlPolicy). */
const BENCH_ALLOWED_HOSTS = ['cmi.test', 'http://localhost:8090'];

/**
 * Write a value of app/etc/env.php (as bin/magento config:set --lock-env would) and reload it.
 * A top-level key ($path without "/") is replaced as a whole.
 *
 * @param mixed $value null removes it
 */
function deploymentSetting(string $path, $value): void
{
    $keys = explode('/', $path);
    $data = $value;
    foreach (array_reverse($keys) as $key) {
        $data = [$key => $data];
    }
    get(\Magento\Framework\App\DeploymentConfig\Writer::class)->saveConfig([\Magento\Framework\Config\File\ConfigFilePool::APP_ENV => $data], count($keys) === 1);
    get(\Magento\Framework\App\DeploymentConfig::class)->resetData();
}

function bench(): ObjectManagerInterface
{
    static $objectManager = null;
    if ($objectManager === null) {
        $bootstrap = Bootstrap::create(BP, $_SERVER);
        $objectManager = $bootstrap->getObjectManager();
        $state = $objectManager->get(State::class);
        try {
            $state->setAreaCode('frontend');
        } catch (\Exception $e) {
            // Already set.
        }
        $objectManager->configure($objectManager->get(\Magento\Framework\ObjectManager\ConfigLoaderInterface::class)->load('frontend'));
    }

    return $objectManager;
}

/** @template T @param class-string<T> $class @return T */
function get(string $class)
{
    return bench()->get($class);
}

/** @template T @param class-string<T> $class @return T */
function make(string $class, array $arguments = [])
{
    return bench()->create($class, $arguments);
}
