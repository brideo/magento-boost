<?php
/**
 * UpturnStudio_Boost
 */
declare(strict_types=1);

namespace UpturnStudio\Boost\Mcp\Tools\Core;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DataObject;
use Magento\Store\Model\StoreManagerInterface;
use UpturnStudio\Boost\Mcp\ToolContext;
use UpturnStudio\Boost\Support\ToolException;

/**
 * UpturnStudio_Boost
 *
 * The Magento "tinker": eval a PHP snippet inside the bootstrapped application, in a real area
 * (ToolContext::magento() sets the area code and loads that area's DI config - possible because
 * every tool call is its own process). Opt-in (boost.json "php_eval": true or BOOST_PHP_EVAL=1),
 * refused in production mode. Database writes made through the default connection are rolled
 * back by default, but this is NOT a sandbox: see the description.
 */
class PhpEval extends CoreTool
{
    public function name(): string
    {
        return 'php-eval';
    }

    public function description(): string
    {
        return 'Execute PHP code inside the bootstrapped Magento application (like Laravel tinker) and get the returned value, echoed '
            . 'output and any exception. Variables: $om (ObjectManager with the chosen area loaded), $area, $store. Use `return` to '
            . 'return a value. Use it to check what a service, repository or config call returns, e.g. '
            . '`return $om->get(\Magento\Catalog\Api\ProductRepositoryInterface::class)->get("24-MB01")->getPrice();`. Prefer the '
            . 'read-only tools (config-get, di-inspect, database-query) when they can answer. NOT A SANDBOX: the code runs with full '
            . 'application and filesystem access. DB writes on the default connection are rolled back by default, but search-index '
            . '(OpenSearch), cache/Redis, files, sent emails, HTTP calls, queue messages (AMQP) and DDL (implicit commit) are NOT '
            . 'undone. Never run destructive code. Refused in production mode.';
    }

    public function properties(): array
    {
        return [
            'code' => ['type' => 'string', 'description' => 'PHP code without the opening <?php tag. End with `return <value>;`.'],
            'area' => ['type' => 'string', 'enum' => ['global', 'frontend', 'adminhtml', 'webapi_rest', 'graphql', 'crontab'], 'description' => 'Area to load (default "global" = no area). Use frontend for storefront behaviour (prices, URLs, plugins in etc/frontend/di.xml).'],
            'store' => ['type' => 'string', 'description' => 'Store view code or id to make current (frontend/graphql).'],
            'rollback_db' => ['type' => 'boolean', 'description' => 'Wrap the code in a DB transaction on the default connection and roll it back (default true).'],
            'max_length' => ['type' => 'integer', 'description' => 'Truncate the output to this many characters (default 8000).'],
        ];
    }

    public function required(): array
    {
        return ['code'];
    }

    public function readOnly(): bool
    {
        return false;
    }

    public function destructive(): bool
    {
        return true;
    }

    public function shouldRegister(ToolContext $context): bool
    {
        return $context->config->phpEvalEnabled();
    }

    public function handle(array $arguments, ToolContext $context): string|array
    {
        if (!$context->config->phpEvalEnabled()) {
            throw new ToolException('php-eval is disabled. Enable it with "php_eval": true in boost.json (or BOOST_PHP_EVAL=1).');
        }
        if ($context->project->mode() === 'production') {
            throw new ToolException('php-eval is refused in production mode.');
        }
        $code = trim($this->requireString($arguments, 'code'));
        $code = (string) preg_replace('/^<\?(php)?\s*/i', '', $code);
        $code = (string) preg_replace('/\?>\s*$/', '', $code);
        $area = $this->string($arguments, 'area', 'global');
        if (!in_array($area, ['global', 'frontend', 'adminhtml', 'webapi_rest', 'graphql', 'crontab'], true)) {
            throw new ToolException("Unknown area \"{$area}\".");
        }
        $rollback = $this->bool($arguments, 'rollback_db', true);
        $max = $this->int($arguments, 'max_length', 8000, 200, 200000);

        $om = $context->magento($area);
        $store = null;
        $storeArg = $this->string($arguments, 'store');
        if ($storeArg !== null) {
            try {
                $storeManager = $om->get(StoreManagerInterface::class);
                $store = $storeManager->getStore(ctype_digit($storeArg) ? (int) $storeArg : $storeArg);
                $storeManager->setCurrentStore($store->getId());
            } catch (\Throwable) {
                throw new ToolException("Unknown store view \"{$storeArg}\".");
            }
        }

        $connection = null;
        if ($rollback) {
            $connection = $om->get(ResourceConnection::class)->getConnection();
            $connection->beginTransaction();
        }

        $started = microtime(true);
        $exception = null;
        $returned = null;
        $level = ob_get_level();
        ob_start();
        try {
            $returned = (static function (\Magento\Framework\ObjectManagerInterface $om, string $area, $store, string $__code) {
                return eval($__code);
            })($om, $area, $store, $code);
        } catch (\Throwable $e) {
            $exception = $e;
        } finally {
            $output = '';
            while (ob_get_level() > $level) {
                $output = (string) ob_get_clean() . $output;
            }
            if ($connection !== null) {
                try {
                    while ($connection->getTransactionLevel() > 0) {
                        $connection->rollBack();
                    }
                } catch (\Throwable) {
                    // DDL inside the snippet ends the transaction implicitly: nothing left to roll back.
                }
            }
        }

        $result = [
            'area' => $area,
            'store' => $store?->getCode(),
            'elapsed_ms' => (int) round((microtime(true) - $started) * 1000),
            'db_rolled_back' => $rollback,
        ];
        if ($output !== '') {
            $result['output'] = mb_substr($output, 0, $max);
        }
        if ($exception !== null) {
            // Drop the Boost harness frames (eval closure, executor, console) from the trace.
            $frames = [];
            foreach ($exception->getTrace() as $frame) {
                if (str_contains((string) ($frame['file'] ?? ''), 'UpturnStudio/Boost/Mcp/Tools/Core/PhpEval.php')) {
                    break;
                }
                $frames[] = $frame;
            }
            $result['exception'] = [
                'class' => get_class($exception),
                'message' => $exception->getMessage(),
                'at' => $this->relative($context, $exception->getFile()) . ':' . $exception->getLine(),
                'trace' => array_slice(array_map(fn ($f) => ($f['class'] ?? '') . ($f['type'] ?? '') . ($f['function'] ?? '') . '()'
                    . (isset($f['file']) ? ' ' . $this->relative($context, $f['file']) . ':' . ($f['line'] ?? '?') : ''), $frames), 0, 15),
            ];
            if ($exception instanceof \ParseError) {
                $result['hint'] = 'Parse error in the snippet: omit <?php, end statements with ";" and use `return` for the value.';
            }
        } else {
            $exported = self::export($returned);
            $json = json_encode($exported, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR);
            $result['type'] = get_debug_type($returned);
            $result['return'] = strlen((string) $json) > $max ? mb_substr((string) $json, 0, $max) . '... (truncated)' : $exported;
        }
        return array_filter($result, static fn ($v) => $v !== null);
    }

    /** JSON-friendly view of a value: DataObjects via toArray(), collections as size + first items. */
    private static function export(mixed $value, int $depth = 0): mixed
    {
        if ($value === null || is_scalar($value)) {
            return $value;
        }
        if ($depth > 3) {
            return is_object($value) ? get_class($value) : '[array]';
        }
        if (is_array($value)) {
            $out = [];
            $i = 0;
            foreach ($value as $k => $v) {
                if ($i++ >= 50) {
                    $out['...'] = (count($value) - 50) . ' more';
                    break;
                }
                $out[$k] = self::export($v, $depth + 1);
            }
            return $out;
        }
        if ($value instanceof \Magento\Framework\Data\Collection) {
            $items = [];
            foreach (array_slice($value->getItems(), 0, 10) as $item) {
                $items[] = self::export($item, $depth + 1);
            }
            return ['class' => get_class($value), 'size' => $value->getSize(), 'first_items' => $items];
        }
        if ($value instanceof DataObject) {
            return ['class' => get_class($value)] + (array) self::export($value->toArray(), $depth + 1);
        }
        if ($value instanceof \JsonSerializable) {
            return self::export($value->jsonSerialize(), $depth + 1);
        }
        if ($value instanceof \Stringable) {
            return (string) $value;
        }
        if ($value instanceof \DateTimeInterface) {
            return $value->format(DATE_ATOM);
        }
        return ['class' => get_class($value), 'public' => self::export(get_object_vars($value), $depth + 1)];
    }
}
