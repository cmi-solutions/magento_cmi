<?php

/**
 * CMI payment module for Magento 2.
 *
 * @author    CMI
 * @license   https://opensource.org/licenses/AFL-3.0 Academic Free License 3.0 (AFL-3.0)
 */

namespace CMI\Payment\Block;

use CMI\Payment\Model\Source\PaymentStateOptions;
use CMI\Payment\Model\TransactionRepository;
use Magento\Framework\App\Area;
use Magento\Framework\View\Element\Template\Context;
use Magento\Payment\Block\Info as PaymentInfo;

/**
 * Payment information of a CMI order (order page, invoices, e-mails): the CMI OrderId and
 * the card; for the merchant, also the payment state and the test platform.
 */
class Info extends PaymentInfo
{
    /** @var TransactionRepository */
    private $repository;
    /** @var PaymentStateOptions */
    private $states;

    public function __construct(Context $context, TransactionRepository $repository, PaymentStateOptions $states, array $data = [])
    {
        parent::__construct($context, $data);
        $this->repository = $repository;
        $this->states = $states;
    }

    protected function _prepareSpecificInformation($transport = null)
    {
        $transport = parent::_prepareSpecificInformation($transport);
        $info = $this->getInfo();
        $orderId = $info && method_exists($info, 'getParentId') ? (int) $info->getParentId() : 0;
        $transaction = $orderId ? $this->repository->findByOrderId($orderId) : null;
        if (!$transaction) {
            return $transport;
        }
        $data = [(string) __('CMI OrderId') => $transaction->getOid()];
        if ($transaction->cardLastDigits() !== '') {
            $data[(string) __('Card')] = trim($transaction->cardBrand() . ' **** ' . $transaction->cardLastDigits());
        }
        if ($this->isMerchantView()) {
            $data[(string) __('CMI payment')] = $this->states->label(PaymentStateOptions::displayState($transaction));
            if ($transaction->text('environment') === 'test') {
                $data[(string) __('CMI platform')] = (string) __('Test (no real payment)');
            }
        }

        return $transport->addData($data);
    }

    /**
     * @return bool
     */
    private function isMerchantView()
    {
        return $this->_appState->getAreaCode() === Area::AREA_ADMINHTML && !$this->getIsSecureMode();
    }
}
