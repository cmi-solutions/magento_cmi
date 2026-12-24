<?php

declare(strict_types=1);

/**
 * CMI payment module for Magento 2.
 *
 * @author    CMI
 * @license   https://opensource.org/licenses/AFL-3.0 Academic Free License 3.0 (AFL-3.0)
 */

namespace CMI\Payment\Controller\Index;

use CMI\Payment\Model\Front\RawPage;
use CMI\Payment\Model\Log;
use CMI\Payment\Model\Service\CallbackHandler;
use CMI\Payment\Model\Service\ResultLinks;
use Magento\Framework\App\Action\Action;
use Magento\Framework\App\Action\Context;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\App\CsrfAwareActionInterface;
use Magento\Framework\App\Request\Http;
use Magento\Framework\App\Request\InvalidRequestException;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Controller\ResultFactory;
use Magento\Framework\Controller\ResultInterface;

/**
 * Callback address of version 1.x (cmiecom/index/notify), for payments started before the
 * update. Version 1.x also sent customers' browsers here ("Redirection automatique"): those
 * posts only show the result, as the return of version 2 does.
 */
class Notify extends Action implements HttpPostActionInterface, CsrfAwareActionInterface
{
    /** @var Http */
    private $request;
    /** @var CallbackHandler */
    private $handler;
    /** @var RawPage */
    private $rawPage;
    /** @var ResultLinks */
    private $links;
    /** @var Log */
    private $log;

    public function __construct(
        Context $context,
        Http $request,
        CallbackHandler $handler,
        RawPage $rawPage,
        ResultLinks $links,
        ResultFactory $resultFactory,
        Log $log
    ) {
        parent::__construct($context);
        $this->request = $request;
        $this->handler = $handler;
        $this->rawPage = $rawPage;
        $this->links = $links;
        $this->resultFactory = $resultFactory;
        $this->log = $log;
    }

    public function execute(): ResultInterface
    {
        $fields = (array) $this->request->getPostValue();
        // Version 1.x sent both CMI's server callback and the customer's browser here, and on
        // CMI's platform both carry the same signed fields, callbackCall=true included (seen in
        // December 2026): the content cannot tell them apart. A browser's form post carries
        // Origin, Referer or Sec-Fetch-Mode; CMI's callback sends none of them. This only chooses
        // the answer (a page for the customer, or the text CMI reads) and keeps a browser from
        // being answered ACTION=POSTAUTH: it proves nothing, since anyone can post here without
        // those headers. The handler trusts a result only under CMI's signature and the stored form.
        $isServer = !$this->fromBrowser() && strcasecmp(trim((string) ($fields['callbackCall'] ?? '')), 'true') === 0;
        try {
            $result = $this->handler->handle($fields, $isServer);
        } catch (\Throwable $e) {
            $this->log->error('CMI callback (1.x address) failed: ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine());

            return $this->rawPage->text('ERROR', 500);
        }
        if ($isServer) {
            return $this->rawPage->text($result['answer'], $result['status']);
        }
        $redirect = $this->resultFactory->create(ResultFactory::TYPE_REDIRECT);
        if (!$result['valid'] || !$result['order']) {
            return $redirect->setPath('');
        }

        return $redirect->setUrl($this->links->resultUrl($result['order'], $result['outcome']));
    }

    /** Whether the post looks like a browser's form submission: headers CMI's callback never sends. */
    private function fromBrowser(): bool
    {
        foreach (['Origin', 'Referer', 'Sec-Fetch-Mode'] as $name) {
            if (trim((string) $this->request->getHeader($name)) !== '') {
                return true;
            }
        }

        return false;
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
