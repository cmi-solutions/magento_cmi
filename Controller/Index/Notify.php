<?php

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
use Magento\Framework\App\Request\Http;
use Magento\Framework\Controller\ResultFactory;
use Magento\Framework\Controller\ResultInterface;
use Magento\Framework\Exception\NotFoundException;

/**
 * Callback address of version 1.x (cmiecom/index/notify), for payments started before the
 * update. Version 1.x also sent customers' browsers here ("Redirection automatique"): those
 * posts only show the result, as the return of version 2 does.
 */
class Notify extends Action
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
        Log $log
    ) {
        parent::__construct($context);
        $this->request = $request;
        $this->handler = $handler;
        $this->rawPage = $rawPage;
        $this->links = $links;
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
        $fields = (array) $this->request->getPostValue();
        $isServer = in_array(strtolower((string) (isset($fields['CallbackResponse']) ? $fields['CallbackResponse'] : '')), ['1', 'true'], true);
        try {
            $result = $this->handler->handle($fields, $isServer);
        } catch (\Throwable $e) {
            $this->log->error('CMI callback (1.x address) failed: ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine());

            return $this->rawPage->text('ERROR', 500);
        } catch (\Exception $e) {
            $this->log->error('CMI callback (1.x address) failed: ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine());
            return $this->rawPage->text('ERROR', 500);
        }
        if ($isServer) {
            return $this->rawPage->text($result['answer'], $result['valid'] ? 200 : 400);
        }
        $redirect = $this->resultFactory->create(ResultFactory::TYPE_REDIRECT);
        if (!$result['valid'] || !$result['order']) {
            return $redirect->setPath('');
        }
        $outcome = (string) (isset($fields['ProcReturnCode']) ? $fields['ProcReturnCode'] : '') === '00' ? 'approved' : 'declined';

        return $redirect->setUrl($this->links->resultUrl($result['order'], $outcome));
    }
}
