<?php

/**
 * Boots Magento for the bench scripts (run inside a shop container, as www-data).
 */

use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\State;
use Magento\Framework\ObjectManagerInterface;

require '/var/www/html/app/bootstrap.php';

// As in Magento's web requests (its error handler), recoverable PHP errors become exceptions:
// on PHP 5.6, Magento 2.0's credit memo service otherwise stops the script when a refund fails.
set_error_handler(function ($severity, $message, $file, $line) {
    throw new \ErrorException($message, 0, $severity, $file, $line);
}, E_RECOVERABLE_ERROR);

/**
 * @return \Magento\Framework\ObjectManagerInterface
 */
function bench()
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

/**
 * @template T @param class-string<T> $class @return T
 * @param string $class
 */
function get($class)
{
    $class = (string) $class;
    return bench()->get($class);
}

/**
 * @template T @param class-string<T> $class @return T
 * @param string $class
 */
function make($class, array $arguments = [])
{
    $class = (string) $class;
    return bench()->create($class, $arguments);
}

/**
 * $array[$key], or null when it is missing: PHP 5.6's isset() only takes variables, not the
 * array a function returns.
 *
 * @param mixed $array
 * @param string|int $key
 * @return mixed
 */
function at($array, $key)
{
    return is_array($array) && isset($array[$key]) ? $array[$key] : null;
}
