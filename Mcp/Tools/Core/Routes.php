<?php
/**
 * UpturnStudio_Boost
 */
declare(strict_types=1);

namespace UpturnStudio\Boost\Mcp\Tools\Core;

use Magento\Framework\App\Route\Config\Reader as RouteReader;
use Magento\Framework\App\Router\ActionList;
use Magento\Framework\App\RouterList;
use UpturnStudio\Boost\Mcp\ToolContext;
use UpturnStudio\Boost\Support\ToolException;

/**
 * UpturnStudio_Boost
 *
 * Storefront and admin routes from routes.xml (Magento\Framework\App\Route\Config\Reader, read
 * per area): front name -> route id -> modules in before/after order. Optionally resolves a
 * "front/controller/action" path to its controller class the way the standard router does
 * (ActionList::get() over each module of the route, first hit wins), and lists the area's
 * routers (RouterList routerList argument from the merged di.xml) with their sortOrder.
 */
class Routes extends CoreTool
{
    public function name(): string
    {
        return 'routes';
    }

    public function description(): string
    {
        return 'List Magento storefront (frontend) and admin (adminhtml) routes from routes.xml: frontName -> route id -> modules '
            . '(in load order). Pass "path" like "customer/account/login" (admin: "catalog/product/edit", without the admin '
            . 'frontName) to resolve the controller class, its HTTP verb interfaces and ACL resource. Set include_routers for the '
            . 'router chain (custom routers, CMS, URL rewrites). Use it before adding a route or to find which controller serves a URL. '
            . 'REST/GraphQL endpoints are not routes: use webapi-routes / graphql-schema.';
    }

    public function properties(): array
    {
        return [
            'area' => ['type' => 'string', 'enum' => ['frontend', 'adminhtml', 'all'], 'description' => 'Area (default all).'],
            'front_name' => ['type' => 'string', 'description' => 'Filter by front name or route id (substring or glob).'],
            'path' => ['type' => 'string', 'description' => 'Resolve "frontName/controller/action" to a controller class (needs a single area; default frontend).'],
            'include_routers' => ['type' => 'boolean', 'description' => 'Also list the area\'s routers with sortOrder (default false).'],
        ];
    }

    public function handle(array $arguments, ToolContext $context): string|array
    {
        $area = $this->string($arguments, 'area', 'all');
        if (!in_array($area, ['frontend', 'adminhtml', 'all'], true)) {
            throw new ToolException('area must be frontend, adminhtml or all.');
        }
        $om = $context->magento('global');
        $path = $this->string($arguments, 'path');
        if ($path !== null) {
            return $this->resolve($om, $context, $area === 'all' ? 'frontend' : $area, $path);
        }
        $filter = $this->string($arguments, 'front_name');
        $result = [];
        foreach ($area === 'all' ? ['frontend', 'adminhtml'] : [$area] as $areaCode) {
            $routers = $om->create(RouteReader::class)->read($areaCode);
            foreach ($routers as $routerId => $router) {
                foreach ((array) ($router['routes'] ?? []) as $routeId => $route) {
                    $front = (string) ($route['frontName'] ?? $routeId);
                    if (!self::matches($front, $filter) && !self::matches((string) $routeId, $filter)) {
                        continue;
                    }
                    $row = $front . ($routeId !== $front ? " (id {$routeId})" : '') . ' -> ' . implode(', ', (array) ($route['modules'] ?? []));
                    $result[$areaCode][$routerId][] = $row;
                }
            }
            if ($this->bool($arguments, 'include_routers')) {
                $result[$areaCode]['_routers'] = $this->routers($om, $areaCode);
            }
        }
        if ($result === []) {
            throw new ToolException('No routes match "' . $filter . '".');
        }
        $result['note'] = 'Storefront URL: /{frontName}/{controller}/{action} (defaults index/index). Admin URL: /{admin frontName from env.php backend/frontName}/{frontName}/{controller}/{action}. Router "standard" = frontend, "admin" = adminhtml.';
        return $result;
    }

    private function resolve($om, ToolContext $context, string $area, string $path): array
    {
        $parts = array_values(array_filter(explode('/', trim($path, '/')), static fn ($p) => $p !== ''));
        if ($area === 'adminhtml' && ($parts[0] ?? '') === (string) $context->project->envValue('backend/frontName')) {
            array_shift($parts);
        }
        $front = $parts[0] ?? '';
        $controller = $parts[1] ?? 'index';
        $action = $parts[2] ?? 'index';
        $routers = $om->create(RouteReader::class)->read($area);
        $modules = [];
        $routeId = null;
        foreach ($routers as $router) {
            foreach ((array) ($router['routes'] ?? []) as $id => $route) {
                if (($route['frontName'] ?? $id) === $front) {
                    $modules = (array) ($route['modules'] ?? []);
                    $routeId = $id;
                }
            }
        }
        if ($modules === []) {
            throw new ToolException("No {$area} route has frontName \"{$front}\". It may be served by a custom router, a URL rewrite or a CMS page - try include_routers, or query the url_rewrite table.");
        }
        $actionList = $om->get(ActionList::class);
        $tried = [];
        foreach ($modules as $module) {
            $class = $actionList->get($module, $area === 'adminhtml' ? 'adminhtml' : null, $controller, $action);
            $tried[] = $module;
            if ($class !== null) {
                $interfaces = array_values(array_filter(class_implements($class) ?: [], static fn ($i) => str_starts_with($i, 'Magento\\Framework\\App\\Action\\Http')));
                $acl = defined($class . '::ADMIN_RESOURCE') ? constant($class . '::ADMIN_RESOURCE') : null;
                return array_filter([
                    'path' => "{$front}/{$controller}/{$action}",
                    'area' => $area,
                    'route_id' => $routeId,
                    'full_action_name' => strtolower("{$routeId}_{$controller}_{$action}"),
                    'controller' => $class,
                    'file' => $this->relative($context, $this->classFile($class)),
                    'module' => $module,
                    'http_methods' => array_map(static fn ($i) => substr($i, strlen('Magento\\Framework\\App\\Action\\')), $interfaces) ?: ['none declared (legacy: any verb)'],
                    'admin_resource' => $acl,
                    'layout_handle' => strtolower("{$routeId}_{$controller}_{$action}"),
                    'modules_checked' => $tried,
                ], static fn ($v) => $v !== null && $v !== []);
            }
        }
        throw new ToolException("Route {$front} exists (modules: " . implode(', ', $modules) . ") but no controller class matches {$controller}/{$action}.");
    }

    private function routers($om, string $area): array
    {
        try {
            $list = (array) ($this->mergedDiConfig($om, $area)->getArguments(RouterList::class)['routerList'] ?? []);
        } catch (\Throwable $e) {
            return ['error' => $e->getMessage()];
        }
        $rows = [];
        foreach ($list as $id => $router) {
            if (!is_array($router)) {
                continue;
            }
            $rows[] = ['id' => $id, 'class' => $router['class'] ?? null, 'sortOrder' => (int) ($router['sortOrder'] ?? 0), 'disabled' => !empty($router['disable'])];
        }
        usort($rows, static fn ($a, $b) => $a['sortOrder'] <=> $b['sortOrder']);
        return array_map(static fn ($r) => $r['sortOrder'] . ' ' . $r['id'] . ' ' . $r['class'] . ($r['disabled'] ? ' (disabled)' : ''), $rows);
    }
}
