<?php

declare(strict_types=1);

/**
 * CMI payment module for Magento 2.
 *
 * @author    CMI
 * @license   https://opensource.org/licenses/AFL-3.0 Academic Free License 3.0 (AFL-3.0)
 */

namespace CMI\Payment\Controller\Payment;

use CMI\Payment\Model\Log;
use CMI\Payment\Model\Service\CallbackHandler;
use CMI\Payment\Model\Service\ResultLinks;
use Magento\Framework\App\Action\Action;
use Magento\Framework\App\Action\Context;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\App\CsrfAwareActionInterface;
use Magento\Framework\App\Request\Http;
use Magento\Framework\App\Request\InvalidRequestException;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Controller\ResultFactory;
use Magento\Framework\Controller\ResultInterface;
use Magento\Framework\Message\ManagerInterface;

/**
 * The customer comes back from CMI (okUrl / failUrl, a signed POST from CMI's site). This only
 * shows the result: CMI's server callback (or Check CMI, or the automatic checks) is what
 * updates the payment and the order.
 *
 * The POST carries no session cookie (it comes from CMI's site), so it is only verified and
 * redirected; the result page is shown on the following GET.
 */
class ReturnAction extends Action implements HttpPostActionInterface, HttpGetActionInterface, CsrfAwareActionInterface
{
    /** @var Http */
    private $request;
    /** @var CallbackHandler */
    private $handler;
    /** @var ResultLinks */
    private $links;
    /** @var ManagerInterface */
    private $messages;
    /** @var Log */
    private $log;

    public function __construct(
        Context $context,
        Http $request,
        CallbackHandler $handler,
        ResultLinks $links,
        ResultFactory $resultFactory,
        ManagerInterface $messages,
        Log $log
    ) {
        parent::__construct($context);
        $this->request = $request;
        $this->handler = $handler;
        $this->links = $links;
        $this->resultFactory = $resultFactory;
        $this->messages = $messages;
        $this->log = $log;
    }

    public function execute(): ResultInterface
    {
        $redirect = $this->resultFactory->create(ResultFactory::TYPE_REDIRECT);
        $fields = (array) $this->request->getPostValue();
        $order = null;
        if ($fields) {
            try {
                $result = $this->handler->handle($fields, false);
                $order = $result['valid'] ? $result['order'] : null;
            } catch (\Throwable $e) {
                $this->log->error('CMI browser return failed: ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine());
            }
        }
        if (!$order) {
            $this->messages->addErrorMessage(__('Your payment result could not be read. If you paid, your order will be updated shortly; otherwise please contact us.'));

            return $redirect->setPath('');
        }
        // What CMI told the cardholder, signed: only used to word the page while CMI's callback is on its way.
        $outcome = (string) ($fields['ProcReturnCode'] ?? '') === '00' ? 'approved' : 'declined';

        return $redirect->setUrl($this->links->resultUrl($order, $outcome));
    }

    public function createCsrfValidationException(RequestInterface $request): ?InvalidRequestException
    {
        return null;
    }

    public function validateForCsrf(RequestInterface $request): ?bool
    {
        return true;
    }
}
