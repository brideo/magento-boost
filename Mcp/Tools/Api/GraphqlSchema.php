<?php
/**
 * UpturnStudio_Boost
 */
declare(strict_types=1);

namespace UpturnStudio\Boost\Mcp\Tools\Api;

use UpturnStudio\Boost\Mcp\Tool;
use UpturnStudio\Boost\Mcp\ToolContext;
use UpturnStudio\Boost\Support\ToolException;

/**
 * UpturnStudio_Boost
 *
 * Reads the merged GraphQL schema configuration (all schema.graphqls files stitched by
 * Magento\Framework\GraphQlSchemaStitching\GraphQlReader, cached in the "config" cache) from
 * the virtual type Magento\Framework\GraphQl\Config\Data in the graphql area.
 */
class GraphqlSchema extends Tool
{
    private const KINDS = [
        'graphql_type' => 'type',
        'graphql_input' => 'input',
        'graphql_enum' => 'enum',
        'graphql_interface' => 'interface',
        'graphql_union' => 'union',
    ];

    public function name(): string
    {
        return 'graphql-schema';
    }

    public function description(): string
    {
        return 'Inspect the merged Magento GraphQL schema. action=operations lists Query/Mutation fields with resolver class and cache identity; '
            . 'describe shows one type (fields, args, resolvers, @cache, deprecations, implementing/declaring schema.graphqls files); '
            . 'resolver finds the resolver class and file behind "Type.field"; search finds types/fields by name or description; types lists type names by kind. '
            . 'Use before adding or changing schema.graphqls or a resolver.';
    }

    public function properties(): array
    {
        return [
            'action' => ['type' => 'string', 'enum' => ['operations', 'describe', 'resolver', 'search', 'types'], 'description' => 'Default "operations".'],
            'operation' => ['type' => 'string', 'enum' => ['Query', 'Mutation', 'both'], 'description' => 'For action=operations. Default "both".'],
            'type' => ['type' => 'string', 'description' => 'Type name for action=describe, e.g. ProductInterface, Cart, CartItemInput.'],
            'field' => ['type' => 'string', 'description' => 'For action=resolver: "Type.field", e.g. "Query.products" or "Cart.items".'],
            'filter' => ['type' => 'string', 'description' => 'Case-insensitive substring filter on names (and descriptions for action=search).'],
            'kind' => ['type' => 'string', 'enum' => array_values(self::KINDS), 'description' => 'For action=types/search: only this kind.'],
            'source_files' => ['type' => 'boolean', 'description' => 'For action=describe: list the schema.graphqls files that declare or extend the type (default true).'],
            'limit' => ['type' => 'integer', 'description' => 'Maximum entries returned (default 200).'],
        ];
    }

    public function shouldRegister(ToolContext $context): bool
    {
        return $context->project->moduleEnabled('Magento_GraphQl');
    }

    public function handle(array $arguments, ToolContext $context): string|array
    {
        $om = $context->magento('graphql');
        /** @var \Magento\Framework\Config\DataInterface $data */
        $data = $om->get('Magento\Framework\GraphQl\Config\Data');
        $limit = $this->int($arguments, 'limit', 200, 1, 2000);
        $filter = $this->string($arguments, 'filter');
        $action = $this->string($arguments, 'action', 'operations');

        switch ($action) {
            case 'operations':
                $which = $this->string($arguments, 'operation', 'both');
                $result = [];
                foreach (['Query', 'Mutation'] as $root) {
                    if ($which !== 'both' && strcasecmp($which, $root) !== 0) {
                        continue;
                    }
                    $fields = (array) (($data->get($root) ?? [])['fields'] ?? []);
                    ksort($fields);
                    $lines = [];
                    foreach ($fields as $name => $field) {
                        if ($filter !== null && stripos((string) $name, $filter) === false) {
                            continue;
                        }
                        $lines[] = $this->fieldLine($field);
                        if (count($lines) >= $limit) {
                            break;
                        }
                    }
                    $result[$root] = ['total' => count($fields), 'fields' => $lines];
                }
                $result['format'] = 'name(args): Type -> Resolver [cache] {deprecated}';
                return $result;

            case 'describe':
                $name = $this->requireString($arguments, 'type');
                $type = $this->getType($data, $name);
                return $this->describe($type, $data, $context, $this->bool($arguments, 'source_files', true), $filter, $limit);

            case 'resolver':
                $spec = $this->requireString($arguments, 'field');
                if (!str_contains($spec, '.')) {
                    throw new ToolException('Use "Type.field", e.g. "Query.products".');
                }
                [$typeName, $fieldName] = explode('.', $spec, 2);
                $type = $this->getType($data, $typeName);
                $field = $type['fields'][$fieldName] ?? null;
                if ($field === null) {
                    $near = $this->closest($fieldName, array_keys((array) ($type['fields'] ?? [])));
                    throw new ToolException("{$typeName} has no field \"{$fieldName}\"." . ($near ? ' Did you mean: ' . implode(', ', $near) . '?' : ''));
                }
                $out = [
                    'field' => $typeName . '.' . $fieldName,
                    'signature' => $this->fieldLine($field),
                    'resolver' => null,
                ];
                $resolver = $this->resolverClass($field);
                if ($resolver !== null) {
                    $out['resolver'] = $resolver;
                    $out += $this->classInfo($resolver, $context);
                } else {
                    $out['note'] = "No @resolver: the value is read from the parent resolver's result array key \"{$fieldName}\".";
                }
                if (!empty($field['cache'])) {
                    $out['cache'] = $field['cache'];
                }
                $returnType = $data->get($field['itemType'] ?? $field['type'] ?? '');
                if (is_array($returnType) && !empty($returnType['typeResolver'])) {
                    $out['return_type_resolver'] = ltrim((string) $returnType['typeResolver'], '\\');
                }
                return $out;

            case 'search':
                if ($filter === null) {
                    throw new ToolException('action=search needs a "filter".');
                }
                $kind = $this->string($arguments, 'kind');
                $types = [];
                $fields = [];
                foreach ((array) $data->get(null) as $typeName => $type) {
                    if (!is_array($type) || !isset($type['type']) || ($kind !== null && (self::KINDS[$type['type']] ?? '') !== $kind)) {
                        continue;
                    }
                    if (stripos((string) $typeName, $filter) !== false || stripos((string) ($type['description'] ?? ''), $filter) !== false) {
                        $types[] = (self::KINDS[$type['type']] ?? $type['type']) . ' ' . $typeName;
                    }
                    foreach ((array) ($type['fields'] ?? []) as $fieldName => $field) {
                        if (stripos((string) $fieldName, $filter) !== false || stripos((string) ($field['description'] ?? ''), $filter) !== false) {
                            $fields[] = $typeName . '.' . $this->fieldLine($field);
                        }
                    }
                }
                return [
                    'types' => array_slice($types, 0, $limit),
                    'fields' => array_slice($fields, 0, $limit),
                    'truncated' => count($types) > $limit || count($fields) > $limit,
                ];

            case 'types':
                $kind = $this->string($arguments, 'kind');
                $byKind = [];
                foreach ((array) $data->get(null) as $typeName => $type) {
                    if (!is_array($type) || !isset($type['type'])) {
                        continue;
                    }
                    $k = self::KINDS[$type['type']] ?? $type['type'];
                    if (($kind !== null && $k !== $kind) || ($filter !== null && stripos((string) $typeName, $filter) === false)) {
                        continue;
                    }
                    $byKind[$k][] = (string) $typeName;
                }
                $out = [];
                foreach ($byKind as $k => $names) {
                    sort($names);
                    $out[$k] = ['total' => count($names), 'names' => array_slice($names, 0, $limit)];
                }
                return $out;
        }
        throw new ToolException("Unknown action \"{$action}\".");
    }

    private function getType(\Magento\Framework\Config\DataInterface $data, string $name): array
    {
        $type = $data->get($name);
        if (!is_array($type) || !isset($type['type'])) {
            $names = [];
            foreach ((array) $data->get(null) as $typeName => $t) {
                if (is_array($t) && isset($t['type'])) {
                    $names[] = (string) $typeName;
                }
            }
            $near = $this->closest($name, $names);
            throw new ToolException("GraphQL type \"{$name}\" is not declared." . ($near ? ' Did you mean: ' . implode(', ', $near) . '?' : ''));
        }
        return $type;
    }

    private function describe(array $type, \Magento\Framework\Config\DataInterface $data, ToolContext $context, bool $sources, ?string $filter, int $limit): array
    {
        $name = (string) $type['name'];
        $kind = self::KINDS[$type['type']] ?? $type['type'];
        $out = ['name' => $name, 'kind' => $kind];
        if (!empty($type['description'])) {
            $out['description'] = $type['description'];
        }
        foreach (['implements' => 'implements', 'typeResolver' => 'type_resolver', 'types' => 'union_of'] as $key => $label) {
            if (!empty($type[$key])) {
                $value = $type[$key];
                if (is_array($value)) {
                    $out[$label] = array_is_list($value) ? array_values(array_map('strval', $value)) : array_map('strval', array_keys($value));
                } else {
                    $out[$label] = ltrim((string) $value, '\\');
                }
            }
        }
        if ($kind === 'enum') {
            $values = [];
            foreach ((array) ($type['items'] ?? []) as $item) {
                $values[] = (string) ($item['_value'] ?? $item['name'] ?? '');
            }
            $out['values'] = array_slice($values, 0, $limit);
            $out['value_count'] = count($values);
        } else {
            $fields = (array) ($type['fields'] ?? []);
            $out['field_count'] = count($fields);
            $out['fields'] = [];
            foreach ($fields as $fieldName => $field) {
                if ($filter !== null && stripos((string) $fieldName, $filter) === false) {
                    continue;
                }
                $out['fields'][] = $this->fieldLine($field, true);
                if (count($out['fields']) >= $limit) {
                    $out['truncated'] = true;
                    break;
                }
            }
        }
        if ($kind === 'interface') {
            $implementors = [];
            foreach ((array) $data->get(null) as $typeName => $t) {
                if (is_array($t) && isset($t['implements'][$name])) {
                    $implementors[] = (string) $typeName;
                }
            }
            $out['implemented_by'] = $implementors;
        }
        if ($sources) {
            $out['declared_in'] = $this->sourceFiles($name, $context);
        }
        $out['format'] = 'name(args): Type -> Resolver [cache] {deprecated} # description';
        return $out;
    }

    private function fieldLine(array $field, bool $withDescription = false): string
    {
        $line = (string) ($field['name'] ?? '?');
        $args = [];
        foreach ((array) ($field['arguments'] ?? []) as $arg) {
            if (!is_array($arg)) {
                continue;
            }
            $a = $arg['name'] . ': ' . $this->typeString($arg);
            if (array_key_exists('defaultValue', $arg)) {
                $a .= ' = ' . json_encode($arg['defaultValue'], JSON_UNESCAPED_SLASHES);
            }
            $args[] = $a;
        }
        if ($args !== []) {
            $line .= '(' . implode(', ', $args) . ')';
        }
        $line .= ': ' . $this->typeString($field);
        $resolver = $this->resolverClass($field);
        if ($resolver !== null) {
            $line .= ' -> ' . $resolver;
        }
        $cache = (array) ($field['cache'] ?? []);
        if (isset($cache['cacheIdentity'])) {
            $line .= ' [cacheIdentity: ' . ltrim((string) $cache['cacheIdentity'], '\\') . ']';
        } elseif (array_key_exists('cacheable', $cache)) {
            $line .= ' [cacheable: ' . var_export(filter_var($cache['cacheable'], FILTER_VALIDATE_BOOLEAN), true) . ']';
        }
        if (!empty($field['deprecated'])) {
            $line .= ' {deprecated: ' . (string) ($field['deprecated']['reason'] ?? 'yes') . '}';
        }
        if ($withDescription && !empty($field['description'])) {
            $description = (string) $field['description'];
            $line .= ' # ' . (strlen($description) > 140 ? substr($description, 0, 137) . '...' : $description);
        }
        return $line;
    }

    private function typeString(array $node): string
    {
        if (!empty($node['itemType'])) {
            $type = '[' . $node['itemType'] . (!empty($node['itemsRequired']) ? '!' : '') . ']';
        } else {
            $type = (string) ($node['type'] ?? '?');
        }
        return $type . (!empty($node['required']) ? '!' : '');
    }

    private function resolverClass(array $field): ?string
    {
        $resolver = ltrim((string) ($field['resolver'] ?? ''), '\\');
        return $resolver === '' ? null : $resolver;
    }

    private function classInfo(string $class, ToolContext $context): array
    {
        if (!class_exists($class)) {
            return ['resolver_error' => 'Class not found (typo in @resolver, or module disabled).'];
        }
        $reflection = new \ReflectionClass($class);
        $kind = [];
        foreach ([
            'Magento\Framework\GraphQl\Query\ResolverInterface' => 'ResolverInterface',
            'Magento\Framework\GraphQl\Query\Resolver\BatchResolverInterface' => 'BatchResolverInterface',
            'Magento\Framework\GraphQl\Query\Resolver\BatchServiceContractResolverInterface' => 'BatchServiceContractResolverInterface',
        ] as $interface => $label) {
            if (interface_exists($interface) && $reflection->implementsInterface($interface)) {
                $kind[] = $label;
            }
        }
        return [
            'resolver_file' => $this->relative((string) $reflection->getFileName(), $context),
            'resolver_kind' => implode(', ', $kind),
        ];
    }

    /** @return string[] */
    private function sourceFiles(string $name, ToolContext $context): array
    {
        $om = $context->magento('graphql');
        $reader = $om->get(\Magento\Framework\Module\Dir\Reader::class);
        $quoted = preg_quote($name, '/');
        $pattern = '/^\s*(extend\s+)?(type|interface|input|enum|union)\s+' . $quoted . '\b/m';
        $files = [];
        foreach ($reader->getConfigurationFiles('schema.graphqls') as $path => $content) {
            if (preg_match_all($pattern, (string) $content, $matches, PREG_SET_ORDER)) {
                foreach ($matches as $m) {
                    $files[] = $this->relative((string) $path, $context) . (trim($m[1]) !== '' ? ' (extend)' : ' (declare)');
                }
            }
        }
        return array_values(array_unique($files));
    }

    private function relative(string $path, ToolContext $context): string
    {
        $root = rtrim($context->project->root(), '/') . '/';
        return str_starts_with($path, $root) ? substr($path, strlen($root)) : $path;
    }

    /** @param string[] $candidates @return string[] */
    private function closest(string $needle, array $candidates): array
    {
        $scored = [];
        foreach ($candidates as $candidate) {
            if (stripos($candidate, $needle) !== false) {
                $scored[$candidate] = 0;
                continue;
            }
            $scored[$candidate] = levenshtein(strtolower($needle), strtolower($candidate));
        }
        asort($scored);
        return array_slice(array_keys(array_filter($scored, static fn ($d) => $d <= 4)), 0, 5);
    }
}
