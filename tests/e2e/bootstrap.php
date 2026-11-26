<?php

declare(strict_types=1);

/**
 * Boots Magento for the bench scripts (run inside a shop container, as www-data).
 */

use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\State;
use Magento\Framework\ObjectManagerInterface;

require '/var/www/html/app/bootstrap.php';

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
