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
 * Adobe Commerce SaaS services health from files and PDO (no bootstrap, no network): the
 * Commerce Services Connector settings (API keys masked, SaaS project / data space), which
 * service modules are installed/enabled (Live Search, Catalog Service, Product
 * Recommendations, Payment Services, Data Connection) and the state of the SaaS feed
 * indexers/tables.
 *
 * Verify on a real Adobe Commerce install with services: config paths under
 * services_connector/* (environment_id is documented; the api/private key paths are
 * inferred), the module names, the "*_feed" indexer ids and cde_*_feed table columns
 * (modified_at, is_deleted). Everything is read defensively, so unknown tables are skipped.
 */
class CommerceServicesStatus extends EditionTool
{
    private const SERVICES = [
        'services_connector' => ['Magento_ServicesConnector', 'Magento_ServicesId'],
        'live_search' => ['Magento_LiveSearch', 'Magento_LiveSearchAdapter', 'Magento_LiveSearchStorefrontPopover'],
        'catalog_service' => ['Magento_CatalogServiceInstaller', 'Magento_CatalogDataExporter'],
        'product_recommendations' => ['Magento_ProductRecommendationsAdmin', 'Magento_ProductRecommendationsLayout'],
        'payment_services' => ['Magento_PaymentServicesPaypal', 'Magento_PaymentServicesBase'],
        'data_connection' => ['Magento_DataServices'],
        'saas_export' => ['Magento_SaaSCommon', 'Magento_SaaSCatalog', 'Magento_DataExporter'],
    ];

    public function name(): string
    {
        return 'commerce-services-status';
    }

    public function description(): string
    {
        return 'Adobe Commerce SaaS services status: Commerce Services Connector configuration (production/sandbox API keys present - masked, SaaS project and data space/environment id), installed and enabled services (Live Search, Catalog Service, Product Recommendations, Payment Services, Data Connection), '
            . 'and SaaS data-export feed indexers/tables (rows, last change, deleted). Use when Live Search/recommendations/catalog service data is missing or stale, before debugging OpenSearch on a Live Search store, or before running saas:resync.';
    }

    public function properties(): array
    {
        return ['feeds' => ['type' => 'boolean', 'description' => 'Include feed table statistics (default true).']];
    }

    public function shouldRegister(ToolContext $context): bool
    {
        $p = $context->project;
        return $p->isAdobeCommerce() && ($p->moduleEnabled('Magento_ServicesConnector') || $p->hasPackage('magento/services-connector'));
    }

    public function handle(array $arguments, ToolContext $context): string|array
    {
        $project = $context->project;
        $services = [];
        foreach (self::SERVICES as $service => $modules) {
            $present = array_values(array_filter($modules, static fn ($m) => array_key_exists($m, $project->modules())));
            $services[$service] = [
                'installed' => $present !== [],
                'enabled' => $present !== [] && array_filter($present, [$project, 'moduleEnabled']) !== [],
                'modules' => array_combine($present, array_map([$project, 'moduleEnabled'], $present)) ?: [],
            ];
        }

        $config = $this->configRows($context, ['services_connector'], true);
        $connector = [];
        foreach ($config['rows'] as $row) {
            $key = substr((string) $row['path'], strlen('services_connector/'));
            $isId = (bool) preg_match('/(environment_id|project_id|environment_name|project_name|environment$)/', $key);
            $connector[$key . ($row['scope'] !== 'default' ? "@{$row['scope']}:{$row['scope_id']}" : '')] = $isId ? $this->unmasked($context, (string) $row['path'], $row) : $row['value'];
        }
        $hasKeys = (bool) array_filter(array_keys($connector), static fn ($k) => str_contains($k, 'api_key'));

        $result = [
            'services' => $services,
            'connector' => $connector === [] ? 'not configured (System > Services > Commerce Services Connector)' : $connector,
            'connector_has_api_keys' => $hasKeys,
            'env_php_overrides' => $config['env_overrides'],
        ];
        if ($config['error'] !== null) {
            $result['database_error'] = $config['error'];
            return $result;
        }
        if ($this->bool($arguments, 'feeds', true)) {
            $result['feed_indexers'] = $this->feedIndexers($context);
            $result['feed_tables'] = $this->feedTables($context);
        }
        $result['hints'] = [
            'Resync a feed: ' . $project->environment()->magentoCommand('saas:resync --feed=<products|productattributes|categories|prices|...>'),
            'Live Search replaces OpenSearch for storefront search/category results: debug feeds and the connector, not OpenSearch.',
        ];
        return $result;
    }

    /** Project/environment ids are not secrets; return the raw value for them. */
    private function unmasked(ToolContext $context, string $path, array $row): mixed
    {
        try {
            $db = $context->database();
            $rows = $db->select('SELECT value FROM ' . $db->table('core_config_data') . ' WHERE path = ? AND scope = ? AND scope_id = ?', [$path, $row['scope'], $row['scope_id']]);
            $value = $rows[0]['value'] ?? null;
            return is_string($value) && !preg_match('/^\d:\d:/', $value) ? $value : $row['value'];
        } catch (\Throwable) {
            return $row['value'];
        }
    }

    private function feedIndexers(ToolContext $context): array
    {
        $out = [];
        try {
            $db = $context->database();
            foreach ($db->select('SELECT indexer_id, status, updated FROM ' . $db->table('indexer_state') . " WHERE indexer_id LIKE '%feed%' OR indexer_id LIKE '%data_exporter%' ORDER BY indexer_id") as $row) {
                $out[$row['indexer_id']] = ['status' => $row['status'], 'updated' => $row['updated']];
            }
            if ($this->tableExists($context, 'mview_state')) {
                foreach ($db->select('SELECT view_id, mode, status, version_id FROM ' . $db->table('mview_state') . " WHERE view_id LIKE '%feed%' OR view_id LIKE '%data_exporter%'") as $row) {
                    $out[$row['view_id']]['mview'] = ['mode' => $row['mode'], 'status' => $row['status'], 'version_id' => $row['version_id']];
                }
            }
        } catch (\Throwable $e) {
            return ['error' => $e->getMessage()];
        }
        return $out;
    }

    private function feedTables(ToolContext $context): array
    {
        $out = [];
        try {
            $db = $context->database();
            $prefix = $db->table('');
            $tables = array_merge(
                array_column($db->select('SHOW TABLES LIKE ?', [$prefix . 'cde\\_%\\_feed']), null),
                array_column($db->select('SHOW TABLES LIKE ?', [$prefix . 'catalog\\_data\\_exporter\\_%']), null)
            );
            foreach (array_slice($tables, 0, 30) as $tableRow) {
                $table = (string) array_values((array) $tableRow)[0];
                $columns = array_column($db->select('SHOW COLUMNS FROM `' . $table . '`'), 'Field');
                $select = ['COUNT(*) AS rows_total'];
                if (in_array('modified_at', $columns, true)) {
                    $select[] = 'MAX(modified_at) AS last_modified';
                }
                if (in_array('is_deleted', $columns, true)) {
                    $select[] = 'SUM(is_deleted) AS deleted';
                }
                $out[$table] = $db->select('SELECT ' . implode(', ', $select) . ' FROM `' . $table . '`')[0] ?? [];
            }
        } catch (\Throwable $e) {
            return ['error' => $e->getMessage()];
        }
        return $out;
    }
}
