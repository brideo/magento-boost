<?php
/**
 * UpturnStudio_Boost
 */
declare(strict_types=1);

namespace UpturnStudio\Boost\Mcp\Tools\Core;

use Magento\Config\App\Config\Source\ModularConfigSource;
use Magento\Config\Model\Config\Backend\Encrypted;
use Magento\Config\Model\Config\Structure;
use Magento\Config\Model\Config\TypePool;
use Magento\Framework\App\Config\Initial;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\State;
use Magento\Framework\ObjectManagerInterface;
use UpturnStudio\Boost\Mcp\ToolContext;
use UpturnStudio\Boost\Support\Project;
use UpturnStudio\Boost\Support\Redactor;
use UpturnStudio\Boost\Support\ToolException;

/**
 * UpturnStudio_Boost
 *
 * A system configuration value with its provenance. For the requested scope it walks the same
 * fallback Magento uses (store view -> website -> default) and, at each level, the same source
 * priority as configShowSourceAggregated in Magento_Config's di.xml: CONFIG__* environment
 * variable > app/etc/env.php "system" > app/etc/config.php "system" > core_config_data >
 * config.xml default. The effective value comes from ScopeConfigInterface (cached), so a
 * difference between it and the computed winner means the config cache is stale.
 *
 * Secrets are masked: TypePool "sensitive" paths, Encrypted backend models (config.xml metadata
 * and system.xml), encrypted-looking values and credential-like path names.
 */
class ConfigGet extends CoreTool
{
    public function name(): string
    {
        return 'config-get';
    }

    public function description(): string
    {
        return 'Read a Magento system configuration value (Stores > Configuration path like "web/secure/base_url") at a scope, with where '
            . 'it comes from: config.xml default, core_config_data rows (default/website/store), app/etc/config.php or env.php lock, '
            . 'CONFIG__ environment variable; plus the admin field label, backend/source model and whether it is locked. Pass a '
            . 'section or group path ("catalog/search") to list the paths under it. Secrets are masked. Use config-search to find a path by its admin label.';
    }

    public function properties(): array
    {
        return [
            'path' => ['type' => 'string', 'description' => 'Config path "section/group/field", or "section/group" / "section" to list children.'],
            'scope' => ['type' => 'string', 'enum' => ['default', 'websites', 'stores'], 'description' => 'Scope type (default "default").'],
            'scope_code' => ['type' => 'string', 'description' => 'Website or store view code (or id) when scope is websites/stores, e.g. "base" or "default".'],
            'limit' => ['type' => 'integer', 'description' => 'List mode: max paths (default 100).'],
        ];
    }

    public function required(): array
    {
        return ['path'];
    }

    public function handle(array $arguments, ToolContext $context): string|array
    {
        $path = trim($this->requireString($arguments, 'path'), '/');
        $scope = $this->string($arguments, 'scope', 'default');
        if (!in_array($scope, ['default', 'websites', 'stores'], true)) {
            throw new ToolException('scope must be default, websites or stores.');
        }
        $chain = $this->scopeChain($context, $scope, $this->string($arguments, 'scope_code'));
        $om = $context->magento('global');

        if (substr_count($path, '/') < 2) {
            return $this->listChildren($om, $context, $path, $chain, $this->int($arguments, 'limit', 100, 1, 1000));
        }

        $secret = $this->isSecret($om, $path);
        $dbRows = $this->dbRows($context, $path, false);
        $layers = [];
        $winner = null;
        foreach ($chain as $level) {
            foreach ($this->sourcesAt($om, $context, $path, $level, $dbRows) as $layer => $value) {
                $row = ['scope' => $level['label'], 'source' => $layer, 'value' => $this->mask($value, $secret)];
                $layers[] = $row;
                if ($winner === null && $value !== null) {
                    $winner = $row + ['raw' => $value];
                }
            }
        }

        $effective = null;
        try {
            $requested = end($chain);
            $effective = $om->get(ScopeConfigInterface::class)->getValue($path, $requested['type'], $requested['type'] === 'default' ? null : $requested['code']);
        } catch (\Throwable $e) {
            $effective = 'error: ' . $e->getMessage();
        }

        $field = $this->field($om, $path);
        $result = [
            'path' => $path,
            'scope' => end($chain)['label'],
            'effective' => $this->mask(is_scalar($effective) || $effective === null ? $effective : json_encode($effective), $secret),
            'winning_layer' => $winner !== null ? $winner['scope'] . ' / ' . $winner['source'] : null,
            'layers' => array_values(array_filter($layers, static fn ($l) => $l['value'] !== null)),
            'locked' => $this->lockedBy($context, $path, $chain),
            'secret' => $secret ?: null,
            'field' => $field,
        ];
        if ($winner !== null && !$secret && is_scalar($effective) && (string) $effective !== (string) $winner['raw']
            && !str_contains((string) $winner['raw'], '{{')) {
            $result['stale_cache'] = 'The effective value differs from the stored one: the config cache is stale (clean the "config" cache type) or a plugin/processor changes it.';
        }
        $others = array_values(array_filter($dbRows, static fn ($r) => !in_array($r['label'], array_column($chain, 'label'), true)));
        if ($others !== []) {
            $result['set_at_other_scopes'] = array_map(fn ($r) => ['scope' => $r['label'], 'value' => $this->mask($r['value'], $secret)], array_slice($others, 0, 20));
        }
        if ($field === null) {
            $result['note'] = 'No system.xml field for this path (hidden/internal config, or a typo). The value is still read if set.';
        }
        return array_filter($result, static fn ($v) => $v !== null && $v !== []);
    }

    /** @return list<array{type: string, code: ?string, id: int, label: string}> default first, requested scope last */
    private function scopeChain(ToolContext $context, string $scope, ?string $code): array
    {
        $chain = [['type' => 'default', 'code' => null, 'id' => 0, 'label' => 'default']];
        if ($scope === 'default') {
            return $chain;
        }
        if ($code === null) {
            throw new ToolException("scope_code is required for scope {$scope}.");
        }
        $db = $context->database();
        if ($scope === 'websites') {
            $row = $db->select('SELECT website_id, code FROM ' . $db->table('store_website') . ' WHERE code = ? OR website_id = ?', [$code, ctype_digit($code) ? (int) $code : -1]);
            if ($row === []) {
                throw new ToolException("Unknown website \"{$code}\". Use store-scopes to list codes.");
            }
            $chain[] = ['type' => 'websites', 'code' => $row[0]['code'], 'id' => (int) $row[0]['website_id'], 'label' => 'websites/' . $row[0]['code']];
            return $chain;
        }
        $row = $db->select(
            'SELECT s.store_id, s.code, w.website_id, w.code AS website_code FROM ' . $db->table('store') . ' s JOIN ' . $db->table('store_website')
            . ' w ON w.website_id = s.website_id WHERE s.code = ? OR s.store_id = ?',
            [$code, ctype_digit($code) ? (int) $code : -1]
        );
        if ($row === []) {
            throw new ToolException("Unknown store view \"{$code}\". Use store-scopes to list codes.");
        }
        $chain[] = ['type' => 'websites', 'code' => $row[0]['website_code'], 'id' => (int) $row[0]['website_id'], 'label' => 'websites/' . $row[0]['website_code']];
        $chain[] = ['type' => 'stores', 'code' => $row[0]['code'], 'id' => (int) $row[0]['store_id'], 'label' => 'stores/' . $row[0]['code']];
        return $chain;
    }

    /** @return array<string, mixed> source => value at one scope level, highest priority first */
    private function sourcesAt(ObjectManagerInterface $om, ToolContext $context, string $path, array $level, array $dbRows): array
    {
        $key = $level['type'] === 'default' ? 'default' : $level['type'] . '/' . $level['code'];
        $envVar = 'CONFIG__' . strtoupper(str_replace(['/', '-'], ['__', '_'], $key . '/' . $path));
        $env = getenv($envVar);
        $db = null;
        foreach ($dbRows as $row) {
            if ($row['label'] === $level['label']) {
                $db = $row['value'];
            }
        }
        $modular = null;
        try {
            $modular = $om->get(ModularConfigSource::class)->get($key . '/' . $path);
        } catch (\Throwable) {
        }
        return [
            'env_var ' . $envVar => $env === false ? null : $env,
            'app/etc/env.php' => self::scalar(Project::dig($context->project->env(), 'system/' . $key . '/' . $path)),
            'app/etc/config.php' => self::scalar(Project::dig($context->project->sharedConfig(), 'system/' . $key . '/' . $path)),
            'core_config_data' => $db,
            'config.xml' => self::scalar($modular),
        ];
    }

    private static function scalar(mixed $value): mixed
    {
        return is_array($value) ? null : $value;
    }

    /** @return list<array{label: string, value: ?string, path: string}> */
    private function dbRows(ToolContext $context, string $path, bool $prefix): array
    {
        try {
            $db = $context->database();
            $sql = 'SELECT c.path, c.scope, c.scope_id, c.value, COALESCE(w.code, s.code) AS code FROM ' . $db->table('core_config_data') . ' c'
                . ' LEFT JOIN ' . $db->table('store_website') . " w ON c.scope = 'websites' AND w.website_id = c.scope_id"
                . ' LEFT JOIN ' . $db->table('store') . " s ON c.scope = 'stores' AND s.store_id = c.scope_id"
                . ($prefix ? ' WHERE c.path LIKE ? ORDER BY c.path LIMIT 2000' : ' WHERE c.path = ?');
            $rows = $db->select($sql, [$prefix ? $path . '/%' : $path]);
        } catch (\Throwable) {
            return [];
        }
        return array_map(static fn ($r) => [
            'path' => $r['path'],
            'label' => $r['scope'] === 'default' ? 'default' : $r['scope'] . '/' . ($r['code'] ?? $r['scope_id']),
            'value' => $r['value'],
        ], $rows);
    }

    private function lockedBy(ToolContext $context, string $path, array $chain): ?string
    {
        foreach (array_reverse($chain) as $level) {
            $key = $level['type'] === 'default' ? 'default' : $level['type'] . '/' . $level['code'];
            if (Project::dig($context->project->env(), 'system/' . $key . '/' . $path) !== null) {
                return "app/etc/env.php ({$level['label']}) - the admin field is disabled; change it with config:set --lock-env";
            }
            if (Project::dig($context->project->sharedConfig(), 'system/' . $key . '/' . $path) !== null) {
                return "app/etc/config.php ({$level['label']}) - the admin field is disabled; change it with config:set --lock-config";
            }
        }
        return null;
    }

    private function isSecret(ObjectManagerInterface $om, string $path): bool
    {
        if (Redactor::isSecretConfigPath($path)) {
            return true;
        }
        try {
            if ($om->get(TypePool::class)->isPresent($path, TypePool::TYPE_SENSITIVE)) {
                return true;
            }
        } catch (\Throwable) {
        }
        try {
            $backend = $om->get(Initial::class)->getMetadata()[$path]['backendModel'] ?? null;
            if (is_string($backend) && is_a($backend, Encrypted::class, true)) {
                return true;
            }
        } catch (\Throwable) {
        }
        $field = $this->field($om, $path);
        return isset($field['backend_model']) && is_a($field['backend_model'], Encrypted::class, true);
    }

    private ?array $fieldCache = null;

    /** system.xml field metadata, read in the adminhtml config scope. */
    private function field(ObjectManagerInterface $om, string $path): ?array
    {
        if ($this->fieldCache !== null && array_key_exists($path, $this->fieldCache)) {
            return $this->fieldCache[$path];
        }
        $field = null;
        try {
            $field = $om->get(State::class)->emulateAreaCode('adminhtml', fn () => $this->inScope($om, 'adminhtml', function () use ($om, $path) {
                $structure = $om->get(Structure::class);
                $element = $structure->getElementByConfigPath($path);
                if (!$element instanceof Structure\Element\Field) {
                    // Fields with a config_path attribute live under a different structure path.
                    $byConfigPath = $structure->getFieldPathsByAttribute('config_path', $path);
                    $element = $byConfigPath !== [] ? $structure->getElementByConfigPath((string) reset($byConfigPath)) : null;
                }
                if (!$element instanceof Structure\Element\Field || $element->getLabel() === '' && $element->getPath() === '') {
                    return null;
                }
                $data = $element->getData();
                return array_filter([
                    'label' => (string) $element->getLabel(),
                    'structure_path' => $element->getPath(),
                    'type' => $data['type'] ?? null,
                    'backend_model' => $data['backend_model'] ?? null,
                    'source_model' => $data['source_model'] ?? null,
                    'show_in' => array_keys(array_filter(['default' => $element->showInDefault(), 'websites' => $element->showInWebsite(), 'stores' => $element->showInStore()])),
                    'comment' => isset($data['comment']) && is_string($data['comment']) ? mb_substr(strip_tags($data['comment']), 0, 200) : null,
                ], static fn ($v) => $v !== null && $v !== '' && $v !== []);
            }));
        } catch (\Throwable) {
            $field = null;
        }
        // getElementByConfigPath() returns an empty placeholder Field for unknown paths.
        if ($field !== null && ($field['label'] ?? '') === '' && !isset($field['backend_model']) && !isset($field['type'])) {
            $field = null;
        }
        $this->fieldCache[$path] = $field;
        return $field;
    }

    private function mask(mixed $value, bool $secret): mixed
    {
        if ($value === null || $value === '') {
            return $value;
        }
        if ($secret || Redactor::looksEncrypted($value)) {
            return Redactor::MASK;
        }
        return is_string($value) && strlen($value) > 500 ? substr($value, 0, 500) . '... (truncated)' : $value;
    }

    private function listChildren(ObjectManagerInterface $om, ToolContext $context, string $prefix, array $chain, int $limit): array
    {
        $values = [];
        $defaults = (array) Project::dig((array) $om->get(Initial::class)->getData('default'), $prefix, []);
        $flatten = static function (array $data, string $base) use (&$flatten, &$values): void {
            foreach ($data as $key => $value) {
                $p = $base . '/' . $key;
                if (is_array($value)) {
                    $flatten($value, $p);
                } else {
                    $values[$p]['config.xml'] = $value;
                }
            }
        };
        $flatten($defaults, $prefix);
        $labels = array_column($chain, 'label');
        foreach ($this->dbRows($context, $prefix, true) as $row) {
            if (in_array($row['label'], $labels, true)) {
                $values[$row['path']]['db ' . $row['label']] = $row['value'];
            } else {
                $values[$row['path']]['other_scopes'] = ($values[$row['path']]['other_scopes'] ?? 0) + 1;
            }
        }
        ksort($values);
        $total = count($values);
        $out = [];
        foreach (array_slice($values, 0, $limit, true) as $path => $sources) {
            $secret = Redactor::isSecretConfigPath($path);
            foreach ($sources as $source => $value) {
                if ($source !== 'other_scopes') {
                    $sources[$source] = $this->mask($value, $secret);
                }
            }
            $out[$path] = $sources;
        }
        if ($total === 0) {
            throw new ToolException("No config found under \"{$prefix}\". Use config-search to find the right path.");
        }
        return [
            'prefix' => $prefix,
            'scope' => end($chain)['label'],
            'paths' => $total,
            'truncated' => $total > $limit,
            'values' => $out,
            'note' => 'Raw stored values per source (no fallback/lock evaluation; masking here is name-based only). Call again with a full path for the effective value, provenance and field metadata.',
        ];
    }
}
