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
use CMI\Payment\Model\Payment\TransactionGuard;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Setup\ModuleDataSetupInterface;
use Magento\Framework\Setup\Patch\DataPatchInterface;

/**
 * A random Order ID prefix (e.g. "MG7F3A-"), so this shop's OrderIds never collide with another
 * website using the same CMI account. Kept when the module is uninstalled and reinstalled.
 */
class GenerateOidPrefix implements DataPatchInterface
{
    /** @var ModuleDataSetupInterface */
    private $setup;

    public function __construct(ModuleDataSetupInterface $setup)
    {
        $this->setup = $setup;
    }

    public function apply()
    {
        $db = $this->setup->getConnection();
        $table = $this->setup->getTable('core_config_data');
        $path = Settings::PATH . 'oid_prefix';
        $exists = $db->fetchOne($db->select()->from($table, ['config_id'])->where('path = ?', $path)->where('scope = ?', ScopeConfigInterface::SCOPE_TYPE_DEFAULT));
        if (!$exists) {
            $db->insert($table, ['scope' => ScopeConfigInterface::SCOPE_TYPE_DEFAULT, 'scope_id' => 0, 'path' => $path, 'value' => TransactionGuard::generateOidPrefix()]);
        }

        return $this;
    }

    public static function getDependencies()
    {
        return [MigrateLegacySettings::class];
    }

    public function getAliases()
    {
        return [];
    }
}
