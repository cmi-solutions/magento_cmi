<?php

declare(strict_types=1);

/**
 * CMI payment module for Magento 2.
 *
 * @author    CMI
 * @license   https://opensource.org/licenses/AFL-3.0 Academic Free License 3.0 (AFL-3.0)
 */

namespace CMI\Payment\Setup\Patch\Data;

use CMI\Payment\Model\Config\Settings;
use CMI\Payment\Model\Config\UrlPolicy;
use CMI\Payment\Model\Log;
use Magento\Framework\Encryption\EncryptorInterface;
use Magento\Framework\Setup\ModuleDataSetupInterface;
use Magento\Framework\Setup\Patch\DataPatchInterface;

/**
 * Moves the settings of version 1.x (module cmi_cmiecom) to the new ones, for every scope
 * (default, websites, store views): the payment code "cmiecom" is the same, so they are
 * under payment/cmiecom/ already. The secrets, saved in plain text by 1.x, are encrypted, and
 * the settings 2.0 no longer uses are removed.
 */
class MigrateLegacySettings implements DataPatchInterface
{
    private const RENAMED = [
        'ClientId' => 'client_id',
        'Secretkey' => 'store_key',
        'Actionslk' => 'gateway_url',
        'apigateway' => 'api_url',
        'usernameapi' => 'api_username',
        'passwordapi' => 'api_password',
        'automatic_redirection' => 'auto_redirect',
    ];

    /** Settings of 1.x that 2.0 no longer has. */
    private const REMOVED = ['callback_mode', 'cardholder_authentication', 'mantener_carrito', 'facturar', 'tipo_transaccion', 'currency', 'debug', 'model'];

    private const SECRETS = ['store_key', 'api_password'];

    /** @var ModuleDataSetupInterface */
    private $setup;
    /** @var EncryptorInterface */
    private $encryptor;

    /** @var UrlPolicy */
    private $urlPolicy;
    /** @var Log */
    private $log;

    public function __construct(ModuleDataSetupInterface $setup, EncryptorInterface $encryptor, UrlPolicy $urlPolicy, Log $log)
    {
        $this->setup = $setup;
        $this->encryptor = $encryptor;
        $this->urlPolicy = $urlPolicy;
        $this->log = $log;
    }

    public function apply()
    {
        $db = $this->setup->getConnection();
        $table = $this->setup->getTable('core_config_data');
        $rows = $db->fetchAll($db->select()->from($table)->where('path LIKE ?', Settings::PATH . '%'));
        $scopes = [];
        foreach ($rows as $row) {
            $field = substr((string) $row['path'], strlen(Settings::PATH));
            $scopes[$row['scope'] . '|' . $row['scope_id']][$field] = $row;
        }
        if (!array_filter($scopes, static function (array $fields): bool {
            return (bool) array_intersect_key($fields, self::RENAMED + array_flip(self::REMOVED));
        })) {
            return $this; // A new installation, or already migrated.
        }

        $processingStatuses = $this->processingStatuses();
        $legacyFields = array_merge(array_keys(self::RENAMED), self::REMOVED);
        foreach ($scopes as $fields) {
            $first = reset($fields);
            $scope = (string) $first['scope'];
            $scopeId = (int) $first['scope_id'];
            $values = [];
            foreach (self::RENAMED as $old => $new) {
                if (isset($fields[$old]) && !isset($fields[$new])) {
                    $values[$new] = trim((string) $fields[$old]['value']);
                }
            }
            // 1.x: confirmation_mode 1 answered ACTION=POSTAUTH (captured at once), 0 kept a pre-authorization.
            if (isset($fields['confirmation_mode']) && in_array((string) $fields['confirmation_mode']['value'], ['0', '1'], true)) {
                $values['confirmation_mode'] = (string) $fields['confirmation_mode']['value'] === '1' ? Settings::MODE_AUTOMATIC : Settings::MODE_MANUAL;
            }
            // 1.x offered statuses of other states (complete, holded...): only Processing ones are kept.
            if (isset($fields['order_status']) && !in_array((string) $fields['order_status']['value'], $processingStatuses, true)) {
                $values['order_status'] = null;
            }
            $droppedGateway = false;
            foreach (['gateway_url' => 'gateway', 'api_url' => 'api'] as $field => $kind) {
                if (isset($values[$field])) {
                    $platform = Settings::environmentOfUrl($values[$field]);
                    if ($platform !== null && !isset($fields['environment'])) {
                        $values['environment'] = $platform;
                    }
                    // CMI's own address: the platform setting gives it now.
                    if ($platform !== null && rtrim(strtolower($values[$field]), '/') === strtolower(Settings::PLATFORM_URLS[$platform][$kind])) {
                        $values[$field] = null;
                    } elseif ($values[$field] !== null && $values[$field] !== '' && !$this->urlPolicy->isAllowed((string) $values[$field])) {
                        // Not CMI's, and not allowed by app/etc/env.php: never copied (the API
                        // credentials and the customers would go there). The platform's address is used.
                        $this->log->warning(sprintf('CMI 1.x migration: the %s address of scope %s %s was not kept, as it is not an address of CMI (cmi.co.ma). The CMI platform\'s address is used.', $kind === 'api' ? 'API' : 'payment page', $scope, (string) $scopeId));
                        $values[$field] = null;
                        $droppedGateway = $droppedGateway || $field === 'gateway_url';
                    }
                }
            }
            if ((isset($values['gateway_url']) || $droppedGateway) && !isset($values['environment']) && !isset($fields['environment']) && $scope === 'default') {
                // Another address than CMI's: keep the production platform, as 1.x had no test mode.
                $values['environment'] = Settings::ENV_PRODUCTION;
            }
            if (!isset($fields['kit']) && ($values['api_username'] ?? '') !== '' && ($values['api_password'] ?? '') !== '') {
                // Shops that had the API credentials start with the Complete Kit.
                $values['kit'] = Settings::KIT_COMPLETE;
            }
            foreach (self::SECRETS as $secret) {
                if (isset($values[$secret]) && $values[$secret] !== '') {
                    $values[$secret] = $this->encryptor->encrypt($values[$secret]);
                }
            }
            foreach ($values as $field => $value) {
                $where = ['path = ?' => Settings::PATH . $field, 'scope = ?' => $scope, 'scope_id = ?' => $scopeId];
                $db->delete($table, $where);
                if ($value !== null && $value !== '') {
                    $db->insert($table, ['scope' => $scope, 'scope_id' => $scopeId, 'path' => Settings::PATH . $field, 'value' => $value]);
                }
            }
            foreach ($legacyFields as $old) {
                if (isset($fields[$old])) {
                    $db->delete($table, ['config_id = ?' => (int) $fields[$old]['config_id']]);
                }
            }
        }
        // Shops updated from 1.x without any platform setting: production (1.x had no test mode).
        $default = $db->fetchOne($db->select()->from($table, ['config_id'])->where('path = ?', Settings::PATH . 'environment')->where('scope = ?', 'default'));
        if (!$default) {
            $db->insert($table, ['scope' => 'default', 'scope_id' => 0, 'path' => Settings::PATH . 'environment', 'value' => Settings::ENV_PRODUCTION]);
        }

        return $this;
    }

    /** @return string[] */
    private function processingStatuses(): array
    {
        $db = $this->setup->getConnection();

        return array_map('strval', $db->fetchCol(
            $db->select()->from($this->setup->getTable('sales_order_status_state'), ['status'])->where('state = ?', 'processing')
        ));
    }

    public static function getDependencies()
    {
        return [InstallOrderStatuses::class];
    }

    public function getAliases()
    {
        return [];
    }
}
