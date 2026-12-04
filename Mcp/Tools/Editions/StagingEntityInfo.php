<?php
/**
 * UpturnStudio_Boost
 */
declare(strict_types=1);

namespace UpturnStudio\Boost\Mcp\Tools\Editions;

use UpturnStudio\Boost\Mcp\ToolContext;
use UpturnStudio\Boost\Support\ToolException;

/**
 * UpturnStudio_Boost
 *
 * Content Staging storage for one entity, read with PDO (no bootstrap): every row of the
 * entity (row_id, created_in, updated_in), the staging_update that owns each version, which
 * row is active at a given time, and optional EAV attribute values per row_id.
 *
 * Verify on a real Adobe Commerce install: staging_update column names (id, start_time,
 * end_time, name, description, rollback_id, is_campaign, is_rollback, moved_to), the
 * sequence table names, and VersionManager::MAX_VERSION = 2147483647. The link field is read
 * from the table itself (row_id column present) so it also degrades correctly.
 */
class StagingEntityInfo extends EditionTool
{
    public const MAX_VERSION = 2147483647;

    /** entity type => [entity table, sequence table, eav value table prefix|null, extra columns] */
    public const ENTITIES = [
        'product' => ['catalog_product_entity', 'sequence_product', 'catalog_product_entity', ['sku', 'type_id', 'attribute_set_id']],
        'category' => ['catalog_category_entity', 'sequence_catalog_category', 'catalog_category_entity', ['path', 'level', 'parent_id']],
        'cms_page' => ['cms_page', 'sequence_cms_page', null, ['identifier', 'title', 'is_active']],
        'cms_block' => ['cms_block', 'sequence_cms_block', null, ['identifier', 'title', 'is_active']],
        'catalog_rule' => ['catalogrule', 'sequence_catalogrule', null, ['name', 'is_active']],
        'sales_rule' => ['salesrule', 'sequence_salesrule', null, ['name', 'is_active']],
    ];

    private const ID_COLUMNS = ['cms_page' => 'page_id', 'cms_block' => 'block_id', 'catalog_rule' => 'rule_id', 'sales_rule' => 'rule_id'];

    public function name(): string
    {
        return 'staging-entity-info';
    }

    public function description(): string
    {
        return 'Adobe Commerce Content Staging: show how one product/category/CMS page/CMS block/catalog rule/cart rule is stored - link field (row_id vs entity_id), sequence table, every version row with created_in/updated_in and its staging update (name, start/end), '
            . 'which row is active now (or at "at"), and attribute values per row_id. Use BEFORE writing SQL, joins, data patches or imports against staged entities, and when data "reverts" or looks duplicated after a scheduled update. '
            . 'Pass action "updates" to list scheduled staging updates in a time window instead.';
    }

    public function properties(): array
    {
        return [
            'action' => ['type' => 'string', 'enum' => ['entity', 'updates'], 'description' => 'entity (default) or updates (list scheduled staging updates).'],
            'entity_type' => ['type' => 'string', 'enum' => array_keys(self::ENTITIES), 'description' => 'Staged entity type (action entity).'],
            'id' => ['type' => 'integer', 'description' => 'entity_id / page_id / block_id / rule_id (the sequence value, not row_id).'],
            'sku' => ['type' => 'string', 'description' => 'Product SKU instead of id.'],
            'at' => ['type' => 'string', 'description' => 'Datetime (e.g. "2026-12-24 00:00") to find the active row at that moment. Default now.'],
            'attributes' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'EAV attribute codes to resolve per row_id (products/categories, store 0).'],
            'from' => ['type' => 'string', 'description' => 'action updates: start of window (default now).'],
            'to' => ['type' => 'string', 'description' => 'action updates: end of window (default +90 days).'],
            'limit' => ['type' => 'integer', 'description' => 'Max rows (default 50).'],
        ];
    }

    public function shouldRegister(ToolContext $context): bool
    {
        return $context->project->isAdobeCommerce() && $context->project->moduleEnabled('Magento_Staging');
    }

    public function handle(array $arguments, ToolContext $context): string|array
    {
        if ($this->string($arguments, 'action', 'entity') === 'updates') {
            return $this->updates($arguments, $context);
        }
        $type = $this->requireString($arguments, 'entity_type');
        if (!isset(self::ENTITIES[$type])) {
            throw new ToolException('Unknown entity_type. Use one of: ' . implode(', ', array_keys(self::ENTITIES)));
        }
        [$tableName, $sequence, $eavPrefix, $extra] = self::ENTITIES[$type];
        $db = $context->database();
        $table = $db->table($tableName);
        $columns = array_column($db->select('SHOW COLUMNS FROM ' . $table), 'Field');
        $staged = in_array('row_id', $columns, true) && in_array('created_in', $columns, true);
        $idColumn = self::ID_COLUMNS[$type] ?? 'entity_id';
        $linkField = $staged ? 'row_id' : $idColumn;

        $id = isset($arguments['id']) && is_numeric($arguments['id']) ? (int) $arguments['id'] : null;
        $sku = $this->string($arguments, 'sku');
        if ($id === null && $sku !== null && $type === 'product') {
            $id = (int) ($db->select("SELECT entity_id FROM {$table} WHERE sku = ? LIMIT 1", [$sku])[0]['entity_id'] ?? 0) ?: null;
        }
        if ($id === null) {
            throw new ToolException('Pass "id" (or "sku" for products).');
        }

        $select = array_values(array_intersect(array_merge([$linkField, $idColumn, 'created_in', 'updated_in'], $extra), $columns));
        $rows = $db->select(
            'SELECT ' . implode(', ', array_map(static fn ($c) => "e.`{$c}`", array_unique($select))) . " FROM {$table} e WHERE e.`{$idColumn}` = ?"
            . ($staged ? ' ORDER BY e.created_in' : ''),
            [$id]
        );
        if ($rows === []) {
            throw new ToolException("No {$type} with {$idColumn} {$id}.");
        }

        $version = $staged ? $this->versionAt($context, $this->string($arguments, 'at')) : null;
        $updates = $staged ? $this->updatesById($context, array_merge(array_column($rows, 'created_in'), array_column($rows, 'updated_in'))) : [];
        foreach ($rows as &$row) {
            if ($staged) {
                $row['active'] = (int) $row['created_in'] <= $version && (int) $row['updated_in'] > $version;
                $row['created_by_update'] = (int) $row['created_in'] === 1 ? 'base (1)' : ($updates[(int) $row['created_in']] ?? 'missing staging_update ' . $row['created_in']);
                $row['ends_with_update'] = (int) $row['updated_in'] === self::MAX_VERSION ? 'never (MAX_VERSION)' : ($updates[(int) $row['updated_in']] ?? $row['updated_in']);
            }
        }
        unset($row);

        $attributes = $this->stringList($arguments, 'attributes');
        if ($attributes !== [] && $eavPrefix !== null) {
            $rows = $this->attachAttributes($context, $type, $eavPrefix, $linkField, $rows, $attributes);
        }

        return [
            'entity_type' => $type,
            'staged' => $staged,
            'entity_table' => $tableName,
            'sequence_table' => $staged && $this->tableExists($context, $sequence) ? $sequence : null,
            'identifier_field' => $idColumn,
            'link_field' => $linkField,
            'version_used' => $version,
            'rows' => $rows,
            'rules' => $staged ? [
                "Join EAV/value tables on {$linkField}, never {$idColumn}.",
                "Active row: created_in <= {$version} AND updated_in > {$version} (repositories/collections add this for you).",
                'Resolve the link field in code via MetadataPool::getMetadata(<Interface>::class)->getLinkField().',
            ] : ['This table is not staged; the link field is ' . $idColumn . '.'],
        ];
    }

    /** Version id active at a time: newest staging_update starting at or before it, else 1. */
    private function versionAt(ToolContext $context, ?string $at): int
    {
        if (!$this->tableExists($context, 'staging_update')) {
            return 1;
        }
        $time = $at !== null ? strtotime($at) : time();
        if ($time === false) {
            throw new ToolException('Could not parse "at" as a date/time.');
        }
        $db = $context->database();
        $rows = $db->select('SELECT MAX(id) AS v FROM ' . $db->table('staging_update') . ' WHERE start_time <= ?', [date('Y-m-d H:i:s', $time)]);
        return (int) ($rows[0]['v'] ?? 0) ?: 1;
    }

    /** @return array<int, string> */
    private function updatesById(ToolContext $context, array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn ($i) => $i > 1 && $i < self::MAX_VERSION)));
        if ($ids === [] || !$this->tableExists($context, 'staging_update')) {
            return [];
        }
        $db = $context->database();
        $rows = $db->select(
            'SELECT id, name, start_time, end_time FROM ' . $db->table('staging_update') . ' WHERE id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')',
            $ids
        );
        $out = [];
        foreach ($rows as $row) {
            $out[(int) $row['id']] = sprintf('#%d "%s" %s → %s', $row['id'], $row['name'], $row['start_time'], $row['end_time'] ?? 'open-ended');
        }
        return $out;
    }

    private function attachAttributes(ToolContext $context, string $type, string $prefix, string $linkField, array $rows, array $codes): array
    {
        $db = $context->database();
        $entityTypeCode = $type === 'product' ? 'catalog_product' : 'catalog_category';
        $attrs = $db->select(
            'SELECT a.attribute_id, a.attribute_code, a.backend_type FROM ' . $db->table('eav_attribute') . ' a JOIN ' . $db->table('eav_entity_type')
            . ' t ON t.entity_type_id = a.entity_type_id WHERE t.entity_type_code = ? AND a.attribute_code IN (' . implode(',', array_fill(0, count($codes), '?')) . ')',
            array_merge([$entityTypeCode], $codes)
        );
        foreach ($rows as &$row) {
            $row['attributes'] = [];
            foreach ($attrs as $attr) {
                if ($attr['backend_type'] === 'static') {
                    continue;
                }
                $value = $db->select(
                    'SELECT value FROM ' . $db->table($prefix . '_' . $attr['backend_type']) . " WHERE {$linkField} = ? AND attribute_id = ? AND store_id = 0",
                    [$row[$linkField], $attr['attribute_id']]
                );
                $text = $value[0]['value'] ?? null;
                $row['attributes'][$attr['attribute_code']] = is_string($text) && strlen($text) > 200 ? substr($text, 0, 200) . '…' : $text;
            }
        }
        unset($row);
        return $rows;
    }

    private function updates(array $arguments, ToolContext $context): array
    {
        if (!$this->tableExists($context, 'staging_update')) {
            throw new ToolException('No staging_update table: Content Staging is not installed.');
        }
        $from = strtotime($this->string($arguments, 'from', 'now') ?? 'now') ?: time();
        $to = strtotime($this->string($arguments, 'to', '+90 days') ?? '+90 days') ?: $from + 90 * 86400;
        $limit = $this->int($arguments, 'limit', 50, 1, 200);
        $db = $context->database();
        $updates = $db->select(
            'SELECT id, name, start_time, end_time, is_campaign, rollback_id FROM ' . $db->table('staging_update')
            . ' WHERE (end_time IS NULL OR end_time >= ?) AND start_time <= ? ORDER BY start_time LIMIT ' . $limit,
            [date('Y-m-d H:i:s', $from), date('Y-m-d H:i:s', $to)]
        );
        foreach ($updates as &$update) {
            $counts = [];
            foreach (self::ENTITIES as $type => [$table]) {
                try {
                    $n = (int) ($db->select('SELECT COUNT(*) AS c FROM ' . $db->table($table) . ' WHERE created_in = ?', [$update['id']])[0]['c'] ?? 0);
                } catch (\Throwable) {
                    continue;
                }
                if ($n > 0) {
                    $counts[$type] = $n;
                }
            }
            $update['entities'] = $counts;
        }
        unset($update);
        return ['window' => [date('c', $from), date('c', $to)], 'updates' => $updates];
    }
}
