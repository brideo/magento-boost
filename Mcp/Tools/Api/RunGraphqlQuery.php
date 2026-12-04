<?php
/**
 * UpturnStudio_Boost
 */
declare(strict_types=1);

namespace UpturnStudio\Boost\Mcp\Tools\Api;

use GraphQL\Language\AST\OperationDefinitionNode;
use Magento\Authorization\Model\UserContextInterface;
use UpturnStudio\Boost\Mcp\Tool;
use UpturnStudio\Boost\Mcp\ToolContext;
use UpturnStudio\Boost\Support\ToolException;

/**
 * UpturnStudio_Boost
 *
 * Executes a GraphQL operation in-process the same way Magento\GraphQl\Controller\GraphQl::dispatch()
 * does (QueryParser -> Query\Fields::setQuery -> SchemaGenerator -> ContextFactory -> QueryProcessor),
 * without HTTP, full page cache or Varnish.
 *
 * Mutations are refused unless boost.json has "graphql_mutations": true AND the call passes
 * allow_mutations=true; they then run inside a DB transaction that is always rolled back.
 */
class RunGraphqlQuery extends Tool
{
    private bool $mutationsEnabled = false;

    public function name(): string
    {
        return 'run-graphql-query';
    }

    public function description(): string
    {
        return 'Execute a GraphQL query in-process against this store (no HTTP/FPC), optionally as a customer (customer_email) and/or store view (store_code, like the Store: header). '
            . 'Returns data, errors (with debug message in developer mode), the context used and the cache identities of the top-level fields. '
            . 'Use to verify a resolver or schema change. Mutations are refused unless enabled in boost.json ("graphql_mutations": true) and allow_mutations=true; '
            . 'they are then always rolled back (DB only - emails, queues, search index and cache side effects are NOT undone).';
    }

    public function properties(): array
    {
        return [
            'query' => ['type' => 'string', 'description' => 'GraphQL document.'],
            'variables' => ['type' => 'object', 'description' => 'Variables object.'],
            'operation_name' => ['type' => 'string', 'description' => 'Operation to run when the document has several.'],
            'store_code' => ['type' => 'string', 'description' => 'Store view code (equivalent of the Store: header). Default store if omitted.'],
            'customer_email' => ['type' => 'string', 'description' => 'Run as this customer (equivalent of a customer bearer token). Looked up in the store\'s website.'],
            'allow_mutations' => ['type' => 'boolean', 'description' => 'Run a mutation inside a rolled-back DB transaction. Requires "graphql_mutations": true in boost.json.'],
            'max_length' => ['type' => 'integer', 'description' => 'Truncate the JSON response to this many characters (default 20000).'],
        ];
    }

    public function required(): array
    {
        return ['query'];
    }

    public function shouldRegister(ToolContext $context): bool
    {
        $this->mutationsEnabled = (bool) $context->config->get('graphql_mutations', false);
        return $context->project->moduleEnabled('Magento_GraphQl');
    }

    public function readOnly(): bool
    {
        return !$this->mutationsEnabled;
    }

    public function handle(array $arguments, ToolContext $context): string|array
    {
        $query = $this->requireString($arguments, 'query');
        $variables = $arguments['variables'] ?? [];
        if (is_string($variables)) {
            $variables = json_decode($variables, true);
        }
        if (!is_array($variables)) {
            throw new ToolException('"variables" must be a JSON object.');
        }
        $operationName = $this->string($arguments, 'operation_name');
        $allowMutations = $this->bool($arguments, 'allow_mutations');
        $mutationsEnabled = (bool) $context->config->get('graphql_mutations', false);

        $om = $context->magento('graphql');

        try {
            $document = $om->get(\Magento\Framework\GraphQl\Query\QueryParser::class)->parse($query);
        } catch (\Throwable $e) {
            throw new ToolException('GraphQL syntax error: ' . $e->getMessage());
        }

        $operations = [];
        $topFields = [];
        foreach ($document->definitions as $definition) {
            if (!$definition instanceof OperationDefinitionNode) {
                continue;
            }
            $name = $definition->name?->value;
            if ($operationName !== null && $name !== $operationName) {
                continue;
            }
            $operations[] = $definition->operation;
            foreach ($definition->selectionSet->selections as $selection) {
                if ($selection instanceof \GraphQL\Language\AST\FieldNode) {
                    $topFields[$definition->operation][] = [
                        'name' => $selection->name->value,
                        'alias' => $selection->alias?->value ?? $selection->name->value,
                    ];
                }
            }
        }
        if ($operations === []) {
            throw new ToolException('No operation found' . ($operationName !== null ? " named \"{$operationName}\"" : '') . '.');
        }
        $isMutation = in_array('mutation', $operations, true);
        if (in_array('subscription', $operations, true)) {
            throw new ToolException('Subscriptions are not supported by Magento GraphQL.');
        }
        if ($isMutation && !($mutationsEnabled && $allowMutations)) {
            throw new ToolException(
                $mutationsEnabled
                    ? 'This is a mutation: pass allow_mutations=true to run it inside a rolled-back transaction.'
                    : 'Mutations are disabled. Set "graphql_mutations": true in boost.json to allow them (they always run in a rolled-back DB transaction).'
            );
        }

        $storeManager = $om->get(\Magento\Store\Model\StoreManagerInterface::class);
        $storeCode = $this->string($arguments, 'store_code');
        if ($storeCode !== null) {
            try {
                $store = $storeManager->getStore($storeCode);
            } catch (\Throwable) {
                throw new ToolException("Unknown store code \"{$storeCode}\".");
            }
            $storeManager->setCurrentStore($store->getCode());
        }
        $store = $storeManager->getStore();

        $userContext = null;
        $email = $this->string($arguments, 'customer_email');
        if ($email !== null) {
            try {
                $customer = $om->get(\Magento\Customer\Api\CustomerRepositoryInterface::class)
                    ->get($email, (int) $store->getWebsiteId());
            } catch (\Throwable) {
                throw new ToolException("No customer {$email} in website " . $store->getWebsiteId() . '.');
            }
            $userContext = new class ((int) $customer->getId()) implements UserContextInterface {
                public function __construct(private readonly int $id)
                {
                }

                public function getUserId()
                {
                    return $this->id;
                }

                public function getUserType()
                {
                    return UserContextInterface::USER_TYPE_CUSTOMER;
                }
            };
        }

        $om->get(\Magento\Framework\GraphQl\Query\Fields::class)->setQuery($document, $variables);
        $schema = $om->get(\Magento\Framework\GraphQl\Schema\SchemaGeneratorInterface::class)->generate();
        $resolverContext = $om->get(\Magento\GraphQl\Model\Query\ContextFactoryInterface::class)->create($userContext);

        $connection = null;
        if ($isMutation) {
            $connection = $om->get(\Magento\Framework\App\ResourceConnection::class)->getConnection();
            $connection->beginTransaction();
        }
        $started = microtime(true);
        try {
            $result = $om->get(\Magento\Framework\GraphQl\Query\QueryProcessor::class)
                ->process($schema, $document, $resolverContext, $variables, $operationName);
        } catch (\Throwable $e) {
            $result = ['errors' => [['message' => $e->getMessage(), 'exception' => get_class($e)]]];
        } finally {
            if ($connection !== null) {
                while ($connection->getTransactionLevel() > 0) {
                    $connection->rollBack();
                }
            }
        }
        $duration = (int) round((microtime(true) - $started) * 1000);

        $extension = $resolverContext->getExtensionAttributes();
        $out = [
            'operation' => $isMutation ? 'mutation' : 'query',
            'data' => $result['data'] ?? null,
        ];
        if (!empty($result['errors'])) {
            $out['errors'] = array_map(static function ($error) {
                $error = (array) $error;
                if (isset($error['extensions']['trace'])) {
                    $error['extensions']['trace'] = array_slice((array) $error['extensions']['trace'], 0, 5);
                }
                return $error;
            }, (array) $result['errors']);
        }
        $out['context'] = [
            'store' => $store->getCode(),
            'is_customer' => $extension && method_exists($extension, 'getIsCustomer') ? (bool) $extension->getIsCustomer() : null,
            'customer_id' => $resolverContext->getUserId(),
        ];
        if ($isMutation) {
            $out['rolled_back'] = true;
            $out['side_effects_warning'] = 'DB writes were rolled back; emails, message queue, search index and cache changes were not.';
        } else {
            $out['cache'] = $this->cacheInfo($om, $topFields['query'] ?? [], $out['data']);
        }
        $out['duration_ms'] = $duration;

        $max = $this->int($arguments, 'max_length', 20000, 500, 1000000);
        $json = (string) json_encode($out, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        if (strlen($json) > $max) {
            $out['data'] = '[truncated: response is ' . strlen($json) . ' chars; select fewer fields or raise max_length]';
            $out['data_preview'] = substr((string) json_encode($result['data'] ?? null, JSON_UNESCAPED_SLASHES), 0, $max);
        }
        return $out;
    }

    /**
     * Cache identity and tags per top-level query field, as Magento\GraphQlCache would compute them.
     */
    private function cacheInfo(\Magento\Framework\ObjectManagerInterface $om, array $fields, mixed $data): array
    {
        /** @var \Magento\Framework\Config\DataInterface $config */
        $config = $om->get('Magento\Framework\GraphQl\Config\Data');
        $queryFields = (array) (($config->get('Query') ?? [])['fields'] ?? []);
        $info = [];
        $cacheable = true;
        foreach ($fields as $field) {
            $cache = (array) ($queryFields[$field['name']]['cache'] ?? []);
            $entry = ['field' => $field['alias']];
            if (array_key_exists('cacheable', $cache) && !filter_var($cache['cacheable'], FILTER_VALIDATE_BOOLEAN)) {
                $entry['cacheable'] = false;
                $cacheable = false;
            } elseif (!empty($cache['cacheIdentity'])) {
                $class = ltrim((string) $cache['cacheIdentity'], '\\');
                $entry['identity'] = $class;
                try {
                    $resolved = is_array($data) ? ($data[$field['alias']] ?? []) : [];
                    $tags = $om->get($class)->getIdentities(is_array($resolved) ? $resolved : []);
                    $entry['tags'] = array_slice(array_values($tags), 0, 20);
                    if (count($tags) > 20) {
                        $entry['tag_count'] = count($tags);
                    }
                } catch (\Throwable $e) {
                    $entry['identity_error'] = $e->getMessage();
                }
            } else {
                $entry['note'] = 'No @cache directive: cached by FPC on GET without entity tags.';
            }
            $info[] = $entry;
        }
        return ['cacheable_on_get' => $cacheable, 'fields' => $info];
    }
}
