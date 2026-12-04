<?php
/**
 * UpturnStudio_Boost
 */
declare(strict_types=1);

namespace UpturnStudio\Boost\Mcp\Tools\Core;

use Magento\Framework\UrlInterface;
use Magento\Store\Model\StoreManagerInterface;
use UpturnStudio\Boost\Mcp\ToolContext;
use UpturnStudio\Boost\Support\ToolException;

/**
 * UpturnStudio_Boost
 *
 * Builds an absolute storefront or admin URL with Magento's own URL builder (in the frontend or
 * adminhtml area, for a store view), so agents never guess the host, store code in URL, or admin
 * front name.
 */
class GetAbsoluteUrl extends CoreTool
{
    public function name(): string
    {
        return 'get-absolute-url';
    }

    public function description(): string
    {
        return 'Get the absolute URL for a Magento route or path in a store view, built by Magento\'s URL builder: storefront routes '
            . '("customer/account/login", "checkout/cart"), direct paths / URL rewrites ("gear/bags.html", direct=true), or admin routes '
            . '(area=adminhtml, e.g. "catalog/product/edit" with params {"id": 1}). Use it before opening a page in the browser or '
            . 'writing a link in an answer. Admin URLs are built without a secret key (log in first, or the admin redirects to the dashboard).';
    }

    public function properties(): array
    {
        return [
            'path' => ['type' => 'string', 'description' => 'Route path "front/controller/action", or a direct path when direct=true. Empty for the home page.'],
            'params' => ['type' => 'object', 'description' => 'Route params, e.g. {"id": 42}; "_query" for a query string.'],
            'store' => ['type' => 'string', 'description' => 'Store view code or id (default: default store view).'],
            'area' => ['type' => 'string', 'enum' => ['frontend', 'adminhtml'], 'description' => 'frontend (default) or adminhtml.'],
            'direct' => ['type' => 'boolean', 'description' => 'Treat path as a literal URL path (URL key / rewrite) instead of a route (default false).'],
        ];
    }

    public function handle(array $arguments, ToolContext $context): string|array
    {
        $area = $this->string($arguments, 'area', 'frontend');
        if (!in_array($area, ['frontend', 'adminhtml'], true)) {
            throw new ToolException('area must be frontend or adminhtml.');
        }
        $path = (string) ($this->string($arguments, 'path') ?? '');
        $params = is_array($arguments['params'] ?? null) ? $arguments['params'] : [];
        $om = $context->magento($area);

        $storeManager = $om->get(StoreManagerInterface::class);
        $storeArg = $this->string($arguments, 'store');
        try {
            $store = $storeArg !== null ? $storeManager->getStore(ctype_digit($storeArg) ? (int) $storeArg : $storeArg) : $storeManager->getDefaultStoreView();
        } catch (\Throwable) {
            throw new ToolException("Unknown store view \"{$storeArg}\". Use store-scopes to list codes.");
        }

        if ($area === 'adminhtml') {
            $builder = $om->get(\Magento\Backend\Model\UrlInterface::class);
            $builder->turnOffSecretKey();
            $url = $builder->getUrl($path === '' ? 'admin/dashboard' : $path, $params + ['_nosecret' => true]);
            return ['url' => $url, 'area' => 'adminhtml', 'note' => 'No secret key: log in to the admin first; Magento may redirect to the dashboard if "Add Secret Key to URLs" is enabled.'];
        }

        $storeManager->setCurrentStore($store->getId());
        $builder = $om->create(UrlInterface::class);
        $builder->setScope($store);
        if ($this->bool($arguments, 'direct')) {
            $url = $builder->getDirectUrl(ltrim($path, '/'), $params);
        } else {
            $url = $builder->getUrl($path === '' ? '' : $path, $params + ['_scope' => $store, '_nosid' => true]);
        }
        return [
            'url' => $url,
            'store' => $store->getCode(),
            'base_url' => $store->getBaseUrl(),
        ];
    }
}
