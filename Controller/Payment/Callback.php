<?php

/**
 * CMI payment module for Magento 2.
 *
 * @author    CMI
 * @license   https://opensource.org/licenses/AFL-3.0 Academic Free License 3.0 (AFL-3.0)
 */

namespace CMI\Payment\Controller\Payment;

use CMI\Payment\Model\Front\RawPage;
use CMI\Payment\Model\Log;
use CMI\Payment\Model\Service\CallbackHandler;
use Magento\Framework\App\Action\Action;
use Magento\Framework\App\Action\Context;
use Magento\Framework\App\Request\Http;
use Magento\Framework\Controller\ResultInterface;
use Magento\Framework\Exception\NotFoundException;

/**
 * Server-to-server callback (callbackUrl): CMI posts the payment result here and reads the
 * answer: ACTION=POSTAUTH captures the payment, APPROVED keeps it pre-authorized.
 * Authenticated by CMI's signature (store key), not by Magento's form key.
 */
class Callback extends Action
{
    /** @var Http */
    private $request;
    /** @var CallbackHandler */
    private $handler;
    /** @var RawPage */
    private $rawPage;
    /** @var Log */
    private $log;

    public function __construct(Context $context, Http $request, CallbackHandler $handler, RawPage $rawPage, Log $log)
    {
        parent::__construct($context);
        $this->request = $request;
        $this->handler = $handler;
        $this->rawPage = $rawPage;
        $this->log = $log;
    }

    /**
     * @return \Magento\Framework\Controller\ResultInterface
     */
    public function execute()
    {
        // Magento 2.0 to 2.2 do not restrict actions to an HTTP method.
        if (!$this->getRequest()->isPost()) {
            throw new NotFoundException(__('Page not found.'));
        }
        try {
            $result = $this->handler->handle((array) $this->request->getPostValue(), true);
        } catch (\Throwable $e) {
            $this->log->error('CMI callback failed: ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine());

            return $this->rawPage->text('ERROR', 500);
        } catch (\Exception $e) {
            $this->log->error('CMI callback failed: ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine());
            return $this->rawPage->text('ERROR', 500);
        }

        $page = $this->rawPage->text($result['answer'], $result['status']);
        if ($result['status'] === 503) {
            // The payment was busy: nothing was processed, the callback may be sent again.
            $page->setHeader('Retry-After', '30', true);
        }

        return $page;
    }
}
