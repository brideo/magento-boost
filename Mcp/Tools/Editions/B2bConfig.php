<?php
/**
 * UpturnStudio_Boost
 */
declare(strict_types=1);

namespace UpturnStudio\Boost\Mcp\Tools\Editions;

use UpturnStudio\Boost\Mcp\ToolContext;

/**
 * UpturnStudio_Boost
 *
 * Adobe Commerce B2B: which B2B modules are enabled, which B2B features are switched on per
 * scope (core_config_data btob/* plus env.php system overrides), and entity counts. PDO only.
 *
 * Verify on a real B2B install: the config paths below (btob/website_configuration/*_active,
 * purchaseorder_enabled, btob/default_b2b_payment_methods/*) and the table names.
 */
class B2bConfig extends EditionTool
{
    private const MODULES = [
        'Magento_B2b', 'Magento_Company', 'Magento_CompanyCredit', 'Magento_SharedCatalog', 'Magento_NegotiableQuote',
        'Magento_QuickOrder', 'Magento_RequisitionList', 'Magento_PurchaseOrder', 'Magento_PurchaseOrderRule', 'Magento_CompanyPayment', 'Magento_CompanyShipping',
    ];

    private const FEATURES = [
        'company' => 'btob/website_configuration/company_active',
        'shared_catalog' => 'btob/website_configuration/sharedcatalog_active',
        'negotiable_quote' => 'btob/website_configuration/negotiablequote_active',
        'quick_order' => 'btob/website_configuration/quickorder_active',
        'requisition_list' => 'btob/website_configuration/requisition_list_active',
        'purchase_order' => 'btob/website_configuration/purchaseorder_enabled',
    ];

    private const TABLES = [
        'companies' => 'company', 'company_users' => 'company_advanced_customer_entity', 'shared_catalogs' => 'shared_catalog',
        'negotiable_quotes' => 'negotiable_quote', 'purchase_orders' => 'purchase_order', 'requisition_lists' => 'requisition_list', 'company_credits' => 'company_credit',
    ];

    public function name(): string
    {
        return 'b2b-config';
    }

    public function description(): string
    {
        return 'Adobe Commerce B2B overview: enabled B2B modules, which B2B features (Company, Shared Catalog, Negotiable Quote, Quick Order, Requisition Lists, Purchase Orders) are switched on at default/website scope, '
            . 'B2B payment/shipping method settings, and counts of companies, company users, shared catalogs, quotes and purchase orders. Use before writing B2B code: features are enabled per website and code must not assume they are on.';
    }

    public function properties(): array
    {
        return ['include_counts' => ['type' => 'boolean', 'description' => 'Count B2B entities (default true).']];
    }

    public function shouldRegister(ToolContext $context): bool
    {
        return $context->project->isAdobeCommerce() && $context->project->hasB2B();
    }

    public function handle(array $arguments, ToolContext $context): string|array
    {
        $project = $context->project;
        $modules = [];
        foreach (self::MODULES as $module) {
            if (array_key_exists($module, $project->modules())) {
                $modules[$module] = $project->moduleEnabled($module);
            }
        }

        $config = $this->configRows($context, ['btob']);
        $websites = $this->websiteCodes($context);
        $features = [];
        foreach ($config['rows'] as $row) {
            $feature = array_search($row['path'], self::FEATURES, true);
            $scope = $row['scope'] === 'default' ? 'default' : ($row['scope'] === 'websites' ? 'website:' . ($websites[(int) $row['scope_id']] ?? $row['scope_id']) : $row['scope'] . ':' . $row['scope_id']);
            if ($feature !== false) {
                $features[$feature][$scope] = (bool) (int) $row['value'];
            }
        }
        foreach (array_keys(self::FEATURES) as $feature) {
            $features[$feature] ??= ['default' => false];
        }
        $other = array_values(array_filter($config['rows'], static fn ($r) => !in_array($r['path'], self::FEATURES, true)));

        $result = [
            'b2b_package' => $project->packageVersion('magento/extension-b2b'),
            'modules' => $modules,
            'features' => $features,
            'other_settings' => array_slice($other, 0, 40),
            'env_php_overrides' => $config['env_overrides'],
        ];
        if ($config['error'] !== null) {
            $result['database_error'] = $config['error'];
        }
        if ($this->bool($arguments, 'include_counts', true) && $config['error'] === null) {
            foreach (self::TABLES as $label => $table) {
                $count = $this->count($context, $table);
                if ($count !== null) {
                    $result['counts'][$label] = $count;
                }
            }
        }
        $result['note'] = 'Unset features default to off. A website-scope value overrides the default-scope value for that website.';
        return $result;
    }

    /** @return array<int, string> */
    private function websiteCodes(ToolContext $context): array
    {
        try {
            $db = $context->database();
            return array_column($db->select('SELECT website_id, code FROM ' . $db->table('store_website')), 'code', 'website_id');
        } catch (\Throwable) {
            return [];
        }
    }
}
