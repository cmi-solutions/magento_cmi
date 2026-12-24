<?php

/**
 * CMI payment module for Magento 2.
 *
 * @author    CMI
 * @license   https://opensource.org/licenses/AFL-3.0 Academic Free License 3.0 (AFL-3.0)
 */

namespace CMI\Payment\Model\Api;

use CMI\Payment\Model\Config\Settings;
use CMI\Payment\Model\Config\UrlPolicy;
use CMI\Payment\Model\Log;
use CMI\Payment\Model\Protocol\ApiException;
use CMI\Payment\Model\Protocol\ApiResponseParser;
use CMI\Payment\Model\Protocol\CmiProtocol;
use CMI\Payment\Model\Transaction;

/**
 * Sends XML requests to CMI's API (Complete Kit) for one payment.
 */
class ApiClient
{
    const TIMEOUT_SECONDS = 45;

    /** @var Settings */
    private $settings;
    /** @var Log */
    private $log;

    /** @var UrlPolicy */
    private $urlPolicy;

    public function __construct(Settings $settings, Log $log, UrlPolicy $urlPolicy)
    {
        $this->settings = $settings;
        $this->log = $log;
        $this->urlPolicy = $urlPolicy;
    }

    /**
     * @param string $type PostAuth, Void, Credit, ORDERSTATUS or ORDERHISTORY
     * @param string|null $total amount in the charged currency (partial PostAuth, Credit)
     *
     * @return array<string, mixed> parsed answer
     *
     * @throws ApiException
     * @param \CMI\Payment\Model\Transaction $transaction
     */
    public function request($type, Transaction $transaction, $total = null)
    {
        $storeId = $transaction->getStoreId();
        if (!$this->settings->isApiEnabled($storeId)) {
            throw new ApiException('not_configured', 'The CMI API is not configured (Complete Kit with API URL, username and password).');
        }
        $clientId = $transaction->text('client_id') !== '' ? $transaction->text('client_id') : $this->settings->clientId($storeId);
        $xml = CmiProtocol::xmlRequest(
            $type,
            $this->settings->apiUsername($storeId),
            $this->settings->apiPassword($storeId),
            $clientId,
            $transaction->getOid(),
            $total,
            $transaction->text('currency_num') ?: '504'
        );
        if ($xml === null) {
            throw new ApiException('unknown_type', 'Unknown CMI API request type.');
        }
        $url = $this->settings->apiUrl($storeId);
        // Checked again right before the credentials leave: only CMI's API (or an address the
        // deployment allows) ever receives them, and only over https.
        if (!preg_match('#^https://#i', $url) || !$this->urlPolicy->isAllowed($url)) {
            throw new ApiException('insecure_url', 'The CMI API URL must be an https:// address of CMI.');
        }

        $this->log->info(sprintf('CMI API %s request for OrderId %s', $type, $transaction->getOid()));

        return ApiResponseParser::parse($this->post($url, $xml));
    }

    /**
     * @throws ApiException
     * @param string $url
     * @param string $xml
     * @return string
     */
    protected function post($url, $xml)
    {
        if (!function_exists('curl_init')) {
            throw new ApiException('no_curl', 'The PHP cURL extension is required to call the CMI API.');
        }
        $curl = curl_init($url);
        curl_setopt_array($curl, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $xml,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => ['Content-Type: text/xml; charset=UTF-8', 'Accept: text/xml, application/xml'],
            CURLOPT_TIMEOUT => self::TIMEOUT_SECONDS,
            CURLOPT_CONNECTTIMEOUT => 15,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
        ]);
        $body = curl_exec($curl);
        $error = curl_error($curl);
        $status = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
        // No curl_close(): it does nothing since PHP 8.0 and is deprecated in PHP 8.5.

        if ($body === false) {
            $this->log->error('CMI API connection failed: ' . $error);
            throw new ApiException('connection_failed', 'Could not reach the CMI API: ' . $error);
        }
        if ($status < 200 || $status >= 300) {
            throw new ApiException('http_error', sprintf('The CMI API answered with HTTP error %d.', $status));
        }

        return (string) $body;
    }
}
