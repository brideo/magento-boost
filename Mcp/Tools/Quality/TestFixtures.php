<?php
/**
 * UpturnStudio_Boost
 */
declare(strict_types=1);

namespace UpturnStudio\Boost\Mcp\Tools\Quality;

use UpturnStudio\Boost\Mcp\ToolContext;
use UpturnStudio\Boost\Support\ToolException;

/**
 * UpturnStudio_Boost
 *
 * Lists the #[DataFixture] classes modules ship in Test/Fixture (Magento\Catalog\Test\Fixture\Product,
 * Magento\Quote\Test\Fixture\GuestCart, ...) by scanning files - no bootstrap - with their
 * DEFAULT_DATA keys, so integration tests reuse them instead of hand-rolled setup.
 */
class TestFixtures extends QualityTool
{
    public function name(): string
    {
        return 'test-fixtures';
    }

    public function description(): string
    {
        return 'List integration test DataFixture classes (Magento\\*\\Test\\Fixture\\*, plus your own modules\') with their default data keys and whether they are revertible, '
            . 'for #[DataFixture(Class::class, [...], as: \'alias\')]. Filter by search (e.g. "cart", "product") or module. Use before writing an integration or api-functional test.';
    }

    public function properties(): array
    {
        return [
            'search' => ['type' => 'string', 'description' => 'Substring of the fixture class name, e.g. "cart", "customer", "order".'],
            'module' => ['type' => 'string', 'description' => 'Only fixtures of this module, e.g. "Magento_Quote" or "Vendor_Module".'],
            'defaults' => ['type' => 'boolean', 'description' => 'Include DEFAULT_DATA keys (default true when 15 or fewer fixtures match).'],
            'limit' => ['type' => 'integer', 'description' => 'Maximum fixtures (default 100).'],
        ];
    }

    public function shouldRegister(ToolContext $context): bool
    {
        return is_dir($context->project->path('dev/tests/integration/framework/Magento/TestFramework/Fixture'));
    }

    public function handle(array $arguments, ToolContext $context): string|array
    {
        $search = $this->string($arguments, 'search');
        $module = $this->string($arguments, 'module');
        $limit = $this->int($arguments, 'limit', 100, 1, 1000);

        $files = array_merge(
            glob($context->project->vendorDir() . '/*/module-*/Test/Fixture/*.php') ?: [],
            glob($context->project->path('app/code/*/*/Test/Fixture/*.php')) ?: []
        );
        $matches = [];
        foreach ($files as $file) {
            $content = (string) file_get_contents($file);
            if (!preg_match('/^namespace\s+([^;]+);/m', $content, $ns) || !preg_match('/^(?:final\s+|abstract\s+)?class\s+(\w+)([^{]*)/m', $content, $cls)) {
                continue;
            }
            if (str_contains($cls[0], 'abstract ') || !preg_match('/DataFixtureInterface/', $cls[2])) {
                continue;
            }
            $class = $ns[1] . '\\' . $cls[1];
            $moduleName = preg_match('/^([^\\\\]+)\\\\([^\\\\]+)\\\\/', $class, $mm) ? $mm[1] . '_' . $mm[2] : '';
            if ($module !== null && strcasecmp($moduleName, $module) !== 0) {
                continue;
            }
            if ($search !== null && stripos($cls[1], $search) === false && stripos($moduleName, $search) === false) {
                continue;
            }
            $matches[] = [
                'class' => $class,
                'file' => $this->relative($file, $context),
                'revertible' => str_contains($cls[2], 'RevertibleDataFixtureInterface'),
                'content' => $content,
            ];
        }
        if ($matches === []) {
            throw new ToolException('No DataFixture classes matched.' . ($search !== null ? ' Try a broader search, e.g. "product" or "cart".' : ''));
        }
        usort($matches, static fn ($a, $b) => strcmp($a['class'], $b['class']));
        $withDefaults = $this->bool($arguments, 'defaults', count($matches) <= 15);
        $out = [];
        foreach (array_slice($matches, 0, $limit) as $match) {
            $entry = ['class' => $match['class'], 'file' => $match['file'], 'revertible' => $match['revertible']];
            if ($withDefaults) {
                $keys = $this->defaultKeys($match['content']);
                if ($keys !== null) {
                    $entry['defaults'] = $keys;
                }
            }
            $out[] = $entry;
        }
        return [
            'matched' => count($matches),
            'fixtures' => $out,
            'usage' => "#[DataFixture(ProductFixture::class, ['price' => 10], as: 'product')] then '\$product.id\$' in later fixtures and "
                . "DataFixtureStorageManager::getStorage()->get('product') in the test. %uniqid% in defaults keeps values unique.",
        ];
    }

    /**
     * Top-level keys (and scalar values) of the DEFAULT_DATA constant, read from source.
     *
     * @return array<string, mixed>|null
     */
    private function defaultKeys(string $content): ?array
    {
        if (!preg_match('/const\s+DEFAULT_DATA\s*=\s*\[/', $content, $m, PREG_OFFSET_CAPTURE)) {
            return null;
        }
        $start = $m[0][1] + strlen($m[0][0]);
        $depth = 1;
        $length = strlen($content);
        $body = '';
        for ($i = $start; $i < $length && $depth > 0; $i++) {
            $char = $content[$i];
            if ($char === '[') {
                $depth++;
            } elseif ($char === ']') {
                $depth--;
                if ($depth === 0) {
                    break;
                }
            }
            $body .= $depth === 1 ? $char : ($char === '[' && $depth === 2 ? '[' : '');
        }
        $keys = [];
        if (preg_match_all("/'([a-z0-9_]+)'\s*=>\s*([^,\n\[]*)(\[?)/i", $body, $pairs, PREG_SET_ORDER)) {
            foreach ($pairs as $pair) {
                $value = trim($pair[2]);
                $keys[$pair[1]] = $pair[3] === '[' || $value === '' ? '[...]' : trim($value, "'\"");
            }
        }
        return $keys;
    }
}
