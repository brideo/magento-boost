<?php
/**
 * UpturnStudio_Boost
 */
declare(strict_types=1);

namespace UpturnStudio\Boost\Mcp\Tools\Core;

use UpturnStudio\Boost\Mcp\ToolContext;
use UpturnStudio\Boost\Support\Database;
use UpturnStudio\Boost\Support\ToolException;

/**
 * UpturnStudio_Boost
 *
 * EAV attributes for an entity type straight from the eav_* tables (PDO, no bootstrap, so it
 * is fast and not affected by a stale "eav" cache): backend type and value table, input, source/
 * backend models, scope, catalog/customer flags, attribute set/group membership and options.
 */
class EavAttributes extends CoreTool
{
    private const SCOPES = [0 => 'store', 1 => 'global', 2 => 'website'];

    public function name(): string
    {
        return 'eav-attributes';
    }

    public function description(): string
    {
        return 'List or inspect Magento EAV attributes (product, category, customer, customer_address) from the database: code, label, '
            . 'backend_type and the value table it is stored in, frontend input, source/backend model, scope (store/website/global), '
            . 'required, user-defined, catalog flags (searchable, filterable, used in listing, visible on front), attribute sets/groups '
            . 'and option values. Use it before adding an attribute, writing a data patch, or querying EAV values with SQL.';
    }

    public function properties(): array
    {
        return [
            'entity_type' => ['type' => 'string', 'description' => 'Entity type code (default "catalog_product"): catalog_product, catalog_category, customer, customer_address.'],
            'attribute_code' => ['type' => 'string', 'description' => 'Inspect one attribute in detail.'],
            'filter' => ['type' => 'string', 'description' => 'List mode: substring on code or label.'],
            'attribute_set' => ['type' => 'string', 'description' => 'List mode: only attributes in this attribute set (name or id), e.g. "Default".'],
            'user_defined_only' => ['type' => 'boolean', 'description' => 'List mode: only custom (user-defined) attributes (default false).'],
            'limit' => ['type' => 'integer', 'description' => 'List mode: max attributes (default 100).'],
        ];
    }

    public function handle(array $arguments, ToolContext $context): string|array
    {
        $db = $context->database();
        $typeCode = $this->string($arguments, 'entity_type', 'catalog_product');
        $types = $db->select('SELECT entity_type_id, entity_type_code, entity_table, additional_attribute_table, default_attribute_set_id FROM ' . $db->table('eav_entity_type'));
        $type = null;
        foreach ($types as $row) {
            if ($row['entity_type_code'] === $typeCode) {
                $type = $row;
            }
        }
        if ($type === null) {
            throw new ToolException("Unknown entity type \"{$typeCode}\". Known: " . implode(', ', array_column($types, 'entity_type_code')) . '.');
        }
        $code = $this->string($arguments, 'attribute_code');
        return $code !== null ? $this->one($db, $type, $code, $context) : $this->listAttributes($db, $type, $arguments);
    }

    private function extraTable(array $type): ?string
    {
        $table = (string) ($type['additional_attribute_table'] ?? '');
        return $table !== '' ? $table : null;
    }

    private function listAttributes(Database $db, array $type, array $arguments): array
    {
        $limit = $this->int($arguments, 'limit', 100, 1, 2000);
        $filter = $this->string($arguments, 'filter');
        $extra = $this->extraTable($type);
        $isCatalog = $extra === 'catalog_eav_attribute';
        $sql = 'SELECT a.attribute_id, a.attribute_code, a.frontend_label, a.backend_type, a.frontend_input, a.is_required, a.is_user_defined'
            . ($isCatalog ? ', x.is_global' : '')
            . ' FROM ' . $db->table('eav_attribute') . ' a'
            . ($extra !== null ? ' LEFT JOIN ' . $db->table($extra) . ' x ON x.attribute_id = a.attribute_id' : '')
            . ' WHERE a.entity_type_id = ?';
        $bind = [(int) $type['entity_type_id']];
        if ($this->bool($arguments, 'user_defined_only')) {
            $sql .= ' AND a.is_user_defined = 1';
        }
        if ($filter !== null) {
            $sql .= ' AND (a.attribute_code LIKE ? OR a.frontend_label LIKE ?)';
            $bind[] = '%' . $filter . '%';
            $bind[] = '%' . $filter . '%';
        }
        $set = $this->string($arguments, 'attribute_set');
        if ($set !== null) {
            $setRow = $db->select('SELECT attribute_set_id FROM ' . $db->table('eav_attribute_set') . ' WHERE entity_type_id = ? AND (attribute_set_name = ? OR attribute_set_id = ?)', [(int) $type['entity_type_id'], $set, ctype_digit($set) ? (int) $set : -1]);
            if ($setRow === []) {
                throw new ToolException("Unknown attribute set \"{$set}\" for {$type['entity_type_code']}.");
            }
            $sql .= ' AND a.attribute_id IN (SELECT attribute_id FROM ' . $db->table('eav_entity_attribute') . ' WHERE attribute_set_id = ?)';
            $bind[] = (int) $setRow[0]['attribute_set_id'];
        }
        $rows = $db->select($sql . ' ORDER BY a.attribute_code', $bind);
        $total = count($rows);
        $out = [];
        foreach (array_slice($rows, 0, $limit) as $r) {
            $out[] = trim(sprintf(
                '%s [%s/%s]%s%s%s %s',
                $r['attribute_code'],
                $r['backend_type'],
                $r['frontend_input'] ?? '-',
                $isCatalog ? ' ' . (self::SCOPES[(int) ($r['is_global'] ?? 1)] ?? '?') : '',
                (int) $r['is_required'] ? ' required' : '',
                (int) $r['is_user_defined'] ? ' custom' : '',
                $r['frontend_label'] !== null && $r['frontend_label'] !== '' ? '"' . $r['frontend_label'] . '"' : ''
            ));
        }
        return [
            'entity_type' => $type['entity_type_code'],
            'entity_table' => $type['entity_table'],
            'matched' => $total,
            'truncated' => $total > $limit,
            'format' => 'code [backend_type/frontend_input] scope flags "label"',
            'attributes' => $out,
            'note' => 'Values of non-static attributes live in ' . $type['entity_table'] . '_{backend_type} (store_id 0 = default). Pass attribute_code for details.',
        ];
    }

    private function one(Database $db, array $type, string $code, ToolContext $context): array
    {
        $rows = $db->select('SELECT * FROM ' . $db->table('eav_attribute') . ' WHERE entity_type_id = ? AND attribute_code = ?', [(int) $type['entity_type_id'], $code]);
        if ($rows === []) {
            $similar = $db->select('SELECT attribute_code FROM ' . $db->table('eav_attribute') . ' WHERE entity_type_id = ? AND attribute_code LIKE ? LIMIT 10', [(int) $type['entity_type_id'], '%' . $code . '%']);
            throw new ToolException("No {$type['entity_type_code']} attribute \"{$code}\"." . ($similar ? ' Similar: ' . implode(', ', array_column($similar, 'attribute_code')) : ''));
        }
        $a = $rows[0];
        $id = (int) $a['attribute_id'];
        $result = [
            'entity_type' => $type['entity_type_code'],
            'attribute_id' => $id,
            'attribute_code' => $a['attribute_code'],
            'label' => $a['frontend_label'],
            'backend_type' => $a['backend_type'],
            'value_table' => $a['backend_type'] === 'static' ? $type['entity_table'] . ' (column ' . $a['attribute_code'] . ')' : ($a['backend_table'] ?: $type['entity_table'] . '_' . $a['backend_type']),
            'frontend_input' => $a['frontend_input'],
            'source_model' => $a['source_model'] ?: null,
            'backend_model' => $a['backend_model'] ?: null,
            'frontend_model' => $a['frontend_model'] ?: null,
            'is_required' => (bool) $a['is_required'],
            'is_user_defined' => (bool) $a['is_user_defined'],
            'is_unique' => (bool) $a['is_unique'],
            'default_value' => $a['default_value'],
        ];
        $extra = $this->extraTable($type);
        if ($extra !== null) {
            $x = $db->select('SELECT * FROM ' . $db->table($extra) . ' WHERE attribute_id = ?', [$id])[0] ?? [];
            unset($x['attribute_id']);
            if (isset($x['is_global'])) {
                $result['scope'] = self::SCOPES[(int) $x['is_global']] ?? $x['is_global'];
                unset($x['is_global']);
            }
            $flags = [];
            foreach ($x as $k => $v) {
                if ($v !== null && $v !== '' && $v !== '0') {
                    $flags[$k] = is_numeric($v) && (string) (int) $v === (string) $v ? (int) $v : $v;
                }
            }
            $result['flags'] = $flags;
        }
        if (str_starts_with($type['entity_type_code'], 'customer')) {
            $forms = $db->select('SELECT form_code FROM ' . $db->table('customer_form_attribute') . ' WHERE attribute_id = ?', [$id]);
            $result['used_in_forms'] = array_column($forms, 'form_code');
        }
        $result['store_labels'] = array_column($db->select('SELECT l.store_id, l.value FROM ' . $db->table('eav_attribute_label') . ' l WHERE l.attribute_id = ?', [$id]), 'value', 'store_id');
        $sets = $db->select(
            'SELECT s.attribute_set_name, g.attribute_group_name FROM ' . $db->table('eav_entity_attribute') . ' ea'
            . ' JOIN ' . $db->table('eav_attribute_set') . ' s ON s.attribute_set_id = ea.attribute_set_id'
            . ' JOIN ' . $db->table('eav_attribute_group') . ' g ON g.attribute_group_id = ea.attribute_group_id'
            . ' WHERE ea.attribute_id = ? ORDER BY s.attribute_set_name LIMIT 100',
            [$id]
        );
        $result['attribute_sets'] = array_map(static fn ($r) => $r['attribute_set_name'] . ' > ' . $r['attribute_group_name'], $sets);
        if (in_array($a['frontend_input'], ['select', 'multiselect', 'swatch_visual', 'swatch_text'], true) || $a['source_model'] === 'Magento\\Eav\\Model\\Entity\\Attribute\\Source\\Table') {
            $options = $db->select(
                'SELECT o.option_id, v.value FROM ' . $db->table('eav_attribute_option') . ' o LEFT JOIN ' . $db->table('eav_attribute_option_value')
                . ' v ON v.option_id = o.option_id AND v.store_id = 0 WHERE o.attribute_id = ? ORDER BY o.sort_order, o.option_id LIMIT 51',
                [$id]
            );
            if ($options !== []) {
                $result['options'] = array_column(array_slice($options, 0, 50), 'value', 'option_id');
                if (count($options) > 50) {
                    $result['options_truncated'] = true;
                }
            } elseif ($a['source_model']) {
                $result['options'] = 'provided by source model ' . $a['source_model'] . ' (not stored in eav_attribute_option)';
            }
        }
        return array_filter($result, static fn ($v) => $v !== null && $v !== []);
    }
}
