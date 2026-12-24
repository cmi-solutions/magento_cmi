<?php

declare(strict_types=1);

/**
 * CMI payment module for Magento 2.
 *
 * @author    CMI
 * @license   https://opensource.org/licenses/AFL-3.0 Academic Free License 3.0 (AFL-3.0)
 */

namespace CMI\Payment\Model\Front;

use Magento\Framework\Controller\Result\Raw;
use Magento\Framework\Controller\Result\RawFactory;

/** Raw responses of the module's endpoints, never cached. */
class RawPage
{
    /** @var RawFactory */
    private $rawFactory;

    public function __construct(RawFactory $rawFactory)
    {
        $this->rawFactory = $rawFactory;
    }

    public function create(string $html, int $status = 200): Raw
    {
        return $this->make($html, 'text/html; charset=UTF-8', $status);
    }

    /** Plain-text answer read by CMI's server (ACTION=POSTAUTH, APPROVED, FAILURE). */
    public function text(string $text, int $status = 200): Raw
    {
        return $this->make($text, 'text/plain; charset=UTF-8', $status);
    }

    private function make(string $contents, string $type, int $status): Raw
    {
        $result = $this->rawFactory->create();
        $result->setHttpResponseCode($status);
        $result->setHeader('Content-Type', $type, true);
        $result->setHeader('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0', true);
        $result->setHeader('Pragma', 'no-cache', true);
        $result->setHeader('X-Robots-Tag', 'noindex, nofollow', true);
        // These pages carry order data: never sent on to another site in the Referer header.
        $result->setHeader('Referrer-Policy', 'no-referrer', true);
        $result->setContents($contents);

        return $result;
    }
}
