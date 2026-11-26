<?php

declare(strict_types=1);

/**
 * CMI payment module for Magento 2.
 *
 * @author    CMI
 * @license   https://opensource.org/licenses/AFL-3.0 Academic Free License 3.0 (AFL-3.0)
 */

namespace CMI\Payment\Controller\Index;

use CMI\Payment\Controller\Payment\ReturnAction;

/**
 * Address of version 1.x (cmiecom/index/success): the customer's return from a payment
 * started before the update. Handled like the return of version 2.
 */
class Success extends ReturnAction
{
}
