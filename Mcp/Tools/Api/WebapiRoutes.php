<?php
/**
 * UpturnStudio_Boost
 */
declare(strict_types=1);

namespace UpturnStudio\Boost\Mcp\Tools\Api;

use UpturnStudio\Boost\Mcp\Tool;
use UpturnStudio\Boost\Mcp\ToolContext;

/**
 * UpturnStudio_Boost
 *
 * REST routes from the merged webapi.xml configuration (Magento\Webapi\Model\Config::getServices()),
 * with the declaring file per route and, on request, the service method signature from
 * Magento\Webapi\Model\ServiceMetadata (which is what the REST/SOAP (de)serializer uses).
 */
class WebapiRoutes extends Tool
{
    public function name(): string
    {
        return 'webapi-routes';
    }

    public function description(): string
    {
        return 'List REST (and SOAP) Web API routes from the merged webapi.xml: HTTP method, URL, service interface::method, ACL resources (anonymous/self/Magento_X::y), '
            . 'forced parameters (e.g. %customer_id%), declaring module, and optionally the input/output signature the serializer sees. '
            . 'Filter by url, method, service, resource or module. Use before adding a webapi.xml route or calling an endpoint.';
    }

    public function properties(): array
    {
        return [
            'url' => ['type' => 'string', 'description' => 'Substring of the route URL, e.g. "/V1/carts".'],
            'method' => ['type' => 'string', 'enum' => ['GET', 'POST', 'PUT', 'DELETE', 'PATCH']],
            'service' => ['type' => 'string', 'description' => 'Substring of the service interface or method, e.g. "ProductRepository".'],
            'resource' => ['type' => 'string', 'description' => 'ACL resource: "anonymous", "self" or e.g. "Magento_Catalog::products" (substring match).'],
            'module' => ['type' => 'string', 'description' => 'Only routes declared in this module\'s etc/webapi.xml, e.g. "Magento_Quote".'],
            'signature' => ['type' => 'boolean', 'description' => 'Include parameter and return types (default false; true automatically when 5 or fewer routes match).'],
            'limit' => ['type' => 'integer', 'description' => 'Maximum routes returned (default 100).'],
        ];
    }

    public function shouldRegister(ToolContext $context): bool
    {
        return $context->project->moduleEnabled('Magento_Webapi');
    }

    public function handle(array $arguments, ToolContext $context): string|array
    {
        $om = $context->magento();
        $services = $om->get(\Magento\Webapi\Model\Config::class)->getServices();
        $routes = (array) ($services['routes'] ?? []);

        $urlFilter = $this->string($arguments, 'url');
        $methodFilter = strtoupper((string) $this->string($arguments, 'method', ''));
        $serviceFilter = $this->string($arguments, 'service');
        $resourceFilter = $this->string($arguments, 'resource');
        $moduleFilter = $this->string($arguments, 'module');
        $limit = $this->int($arguments, 'limit', 100, 1, 1000);

        $declared = $this->declaringModules($om, $context);
        $async = $context->project->moduleEnabled('Magento_WebapiAsync');

        $matches = [];
        $total = 0;
        // An exact route URL ("/V1/products/:sku") matches only itself; anything else is a substring filter.
        $exactUrl = $urlFilter !== null && isset($routes[$urlFilter]);
        foreach ($routes as $url => $verbs) {
            foreach ((array) $verbs as $verb => $route) {
                $total++;
                $class = (string) ($route['service']['class'] ?? '');
                $method = (string) ($route['service']['method'] ?? '');
                $resources = array_keys((array) ($route['resources'] ?? []));
                $module = $declared[$verb . ' ' . $url] ?? null;
                if ($urlFilter !== null && ($exactUrl ? (string) $url !== $urlFilter : stripos((string) $url, $urlFilter) === false)) {
                    continue;
                }
                if ($methodFilter !== '' && $verb !== $methodFilter) {
                    continue;
                }
                if ($serviceFilter !== null && stripos($class . '::' . $method, $serviceFilter) === false) {
                    continue;
                }
                if ($resourceFilter !== null && !array_filter($resources, static fn ($r) => stripos($r, $resourceFilter) !== false)) {
                    continue;
                }
                if ($moduleFilter !== null && strcasecmp((string) ($module['module'] ?? ''), $moduleFilter) !== 0) {
                    continue;
                }
                $entry = [
                    'route' => $verb . ' ' . $url,
                    'service' => $class . '::' . $method,
                    'resources' => $resources,
                    'auth' => $this->auth($resources),
                ];
                $forced = [];
                foreach ((array) ($route['parameters'] ?? []) as $name => $parameter) {
                    if (!empty($parameter['force'])) {
                        $forced[$name] = $parameter['value'] ?? null;
                    }
                }
                if ($forced !== []) {
                    $entry['forced_parameters'] = $forced;
                }
                if (!empty($route['secure'])) {
                    $entry['secure'] = true;
                }
                if (!empty($route['input-array-size-limit'])) {
                    $entry['input_array_size_limit'] = (int) $route['input-array-size-limit'];
                }
                if ($module !== null) {
                    $entry['declared_in'] = $module['file'];
                }
                if ($async && $verb !== 'GET') {
                    $entry['async'] = '/async' . $url;
                }
                $matches[] = $entry;
            }
        }

        $signature = $this->bool($arguments, 'signature', count($matches) <= 5);
        $returned = array_slice($matches, 0, $limit);
        if ($signature) {
            $metadata = $om->get(\Magento\Webapi\Model\ServiceMetadata::class);
            foreach ($returned as &$entry) {
                [$class, $method] = explode('::', $entry['service']);
                $entry['signature'] = $this->signature($metadata, $class, $method);
                $entry['service_file'] = $this->classFile($class, $context);
            }
            unset($entry);
        }

        return [
            'total_routes' => $total,
            'matched' => count($matches),
            'returned' => count($returned),
            'routes' => $returned,
            'auth_legend' => 'anonymous = no token; self = customer token (forced params bind it to the caller); other = admin or integration token with that ACL resource',
        ];
    }

    private function auth(array $resources): string
    {
        if (in_array('anonymous', $resources, true)) {
            return 'anonymous';
        }
        if (in_array('self', $resources, true)) {
            return 'self';
        }
        return 'admin/integration';
    }

    /** @return array<string, array{module: string, file: string}> "VERB /url" => declaring module */
    private function declaringModules(\Magento\Framework\ObjectManagerInterface $om, ToolContext $context): array
    {
        $map = [];
        $root = rtrim($context->project->root(), '/') . '/';
        $registrar = new \Magento\Framework\Component\ComponentRegistrar();
        $modulePaths = $registrar->getPaths(\Magento\Framework\Component\ComponentRegistrar::MODULE);
        $files = $om->get(\Magento\Framework\Module\Dir\Reader::class)->getConfigurationFiles('webapi.xml');
        foreach ($files as $path => $content) {
            $module = '';
            foreach ($modulePaths as $name => $modulePath) {
                if (str_starts_with((string) $path, rtrim($modulePath, '/') . '/')) {
                    $module = $name;
                    break;
                }
            }
            $relative = str_starts_with((string) $path, $root) ? substr((string) $path, strlen($root)) : (string) $path;
            $previous = libxml_use_internal_errors(true);
            $xml = simplexml_load_string((string) $content);
            libxml_use_internal_errors($previous);
            if ($xml === false) {
                continue;
            }
            foreach ($xml->route as $route) {
                $key = strtoupper((string) $route['method']) . ' ' . (string) $route['url'];
                $map[$key] = ['module' => $module, 'file' => $relative];
            }
        }
        return $map;
    }

    private function signature(\Magento\Webapi\Model\ServiceMetadata $metadata, string $class, string $method): array
    {
        try {
            $serviceName = $metadata->getServiceName($class, $this->version($class));
            $data = $metadata->getServiceMetadata($serviceName);
        } catch (\Throwable $e) {
            return ['error' => $e->getMessage()];
        }
        $methodData = $data['methods'][$method] ?? null;
        if ($methodData === null) {
            return ['error' => "Method {$method} not found in service metadata."];
        }
        $in = [];
        foreach ((array) ($methodData['interface']['in']['parameters'] ?? []) as $name => $param) {
            $in[$name] = ($param['type'] ?? '?') . (!empty($param['required']) ? '' : ' (optional)');
        }
        $out = $methodData['interface']['out'] ?? [];
        return array_filter([
            'in' => $in,
            'out' => $out['parameters']['result']['type'] ?? null,
            'throws' => $out['throws'] ?? null,
            'doc' => $methodData['documentation'] ?? null,
        ], static fn ($v) => $v !== null && $v !== '' && $v !== []);
    }

    private function version(string $class): string
    {
        return preg_match('/\\\\(V\d+)\\\\/', $class, $m) ? $m[1] : 'V1';
    }

    private function classFile(string $class, ToolContext $context): ?string
    {
        if (!interface_exists($class) && !class_exists($class)) {
            return null;
        }
        $file = (string) (new \ReflectionClass($class))->getFileName();
        $root = rtrim($context->project->root(), '/') . '/';
        return str_starts_with($file, $root) ? substr($file, strlen($root)) : $file;
    }
}
