---
name: magento-plugins
description: Write Magento 2 plugins (interceptors) and choose correctly between a plugin, an observer, a DI argument and a preference - before/after/around signatures, sortOrder, area-specific di.xml, disabling or overriding a third-party plugin, and debugging a plugin that does not fire (wrong area, non-public method, stale or compiled Interceptor). Use when the user wants to change what a core or third-party method does or returns, "hook into", "intercept", "override", "extend" or "rewrite" a class, or asks why a plugin is not called.
when: always
---
# Magento plugins

## 1. Pick the mechanism
- **DI argument / virtual type**: the class already takes the behaviour as a constructor argument (pool, `array` of handlers, strategy). No PHP needed.
- **Observer**: an event fires at the right moment and you only react. You cannot change the caller's return value.
- **Plugin**: change the arguments or result of a **public** method of an ObjectManager-created object.
- **Preference**: only to implement your own interface, or as a last resort to replace a class. It conflicts with any other module preferring the same class and you inherit its maintenance.

A plugin is impossible for:
- `final` classes or methods, `static`, `private` or `protected` methods, and `__construct`
- objects created with `new`
- calls the class makes to itself (`$this->foo()` does not go through the Interceptor)

In those cases, plugin the public caller instead, or use a preference.

## 2. Inspect the target
@if(mcp)
- Run `plugin-list` with `type`, `method` and `area: "all"`:
  - `chain` shows the real execution order and any `around` plugin that may not call `$proceed`.
  - `sortOrder` values tell you where yours should go.
  - `resolved_preference` shows the concrete class behind an interface.
  - `interceptor.stale` flags a generated Interceptor that is out of date.
- Run `di-inspect` with `type` to confirm the preference and whether the class is a virtual type.
@else
- Search `vendor/*/*/etc/**/di.xml` for `<type name="Target\Class">` plugins, and check the preference for the interface.
@endif
- Prefer declaring on the **interface** (`Magento\Catalog\Api\ProductRepositoryInterface`): it covers every implementation and every caller. A plugin on a concrete class does not apply to other implementations of its interface.

## 3. Declare it in the narrowest area
`etc/di.xml` applies everywhere. Use `etc/frontend/di.xml`, `etc/adminhtml/di.xml`, `etc/webapi_rest/di.xml`, `etc/graphql/di.xml` or `etc/crontab/di.xml` when the change is area-specific. REST and GraphQL are separate areas from `frontend`.
```xml
<config xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance" xsi:noNamespaceSchemaLocation="urn:magento:framework:ObjectManager/etc/config.xsd">
    <type name="Magento\Catalog\Api\ProductRepositoryInterface">
        <plugin name="vendor_module_add_badge" type="Vendor\Module\Plugin\ProductRepositoryAddBadge" sortOrder="100"/>
    </type>
</config>
```
- `name` is unique per target type. Reusing an existing name **replaces** that plugin. Disable a third-party plugin like this (and `<sequence>` the module that declared it):
  ```xml
  <type name="Magento\Checkout\Model\Cart"><plugin name="their_plugin_name" disabled="true"/></type>
  ```
- `sortOrder`: lower runs first for `before` and for entering `around`, and also first for `after`. A missing sortOrder counts as 0; ties run in module load order.

## 4. Signatures
```php
<?php
declare(strict_types=1);

namespace Vendor\Module\Plugin;

use Magento\Catalog\Api\Data\ProductInterface;
use Magento\Catalog\Api\ProductRepositoryInterface;

class ProductRepositoryAddBadge
{
    public function __construct(private readonly \Vendor\Module\Model\BadgeResolver $badges)
    {
    }

    /** After: $result first, then (optionally) the original arguments in order. Return the same type. */
    public function afterGet(
        ProductRepositoryInterface $subject,
        ProductInterface $result,
        string $sku,
        bool $editMode = false,
        ?int $storeId = null
    ): ProductInterface {
        $result->getExtensionAttributes()->setVendorBadge($this->badges->forProduct($result, $storeId));
        return $result;
    }

    /** Before: return null (no change) or an array of ALL arguments, in order. */
    public function beforeSave(ProductRepositoryInterface $subject, ProductInterface $product, bool $saveOptions = false): ?array
    {
        $product->setSku(trim((string) $product->getSku()));
        return [$product, $saveOptions];
    }

    /** Around: only to wrap or skip. Forward every argument. */
    public function aroundDeleteById(ProductRepositoryInterface $subject, callable $proceed, string $sku): bool
    {
        if ($this->badges->isProtected($sku)) {
            throw new \Magento\Framework\Exception\LocalizedException(__('Product %1 is protected.', $sku));
        }
        return $proceed($sku);
    }
}
```
- Method name = `before|after|around` + the target method name with its first letter capitalised. The first parameter is `$subject`, typed to the declared type.
- Never return `null` from an `after` plugin of a method that returns a value. Never change the return type.
- Plugins are shared singletons: keep no per-call state in properties.
- Keep plugins thin and delegate to a service. No SQL, no ObjectManager.
- Avoid plugins on hot generic methods (`AbstractModel::getData`, collection `load`, `Escaper`, `UrlInterface::getUrl`); every call pays for them.

## 5. Make it take effect
```bash
{{ magento:cache:clean config }}
```
- Delete the target's generated Interceptor if the class's constructor changed: `generated/code/<Vendor>/<Module>/<Path>/<Class>/Interceptor.php`.
@if(package:creatuity/magento2-interceptors)
- **This project uses compiled interceptors** (`creatuity/magento2-interceptors`). The plugin chain is baked into the Interceptor file, so delete the target's (and, for an interface, the concrete class's) `generated/code/.../Interceptor.php` every time you add, remove, rename or re-order a plugin. Then run `{{ magento:cache:clean config compiled_plugins }}`.
@endif
- In production mode, or when `generated/metadata/global.php` exists, run `{{ magento:setup:di:compile }}`.

## 6. Verify and debug
@if(mcp)
- `plugin-list` with `type`, `method` and `area` should show your plugin in `chain` at the expected position, with `interceptor.stale: false`.
@if(php_eval)
- `php-eval` with the right `area` can call the method and show the result.
@endif
@endif
- Write an integration test with `#[AppArea('frontend')]` (or the `@magentoAppArea` annotation) for the behaviour.
- Plugin not called? Check in this order:
  1. Wrong area: the plugin is in `etc/frontend/di.xml` but the call comes from REST, GraphQL, cron or CLI.
  2. The method is not public, or is `final` or `static`, or is called through `parent::` or `self::`. A `$this->method()` call still runs plugins, because `$this` is the Interceptor.
  3. The object was created with `new`, or a different implementation of the interface is used.
  4. An earlier `around` plugin returns without calling `$proceed`.
  5. The Interceptor or config cache is stale (see step 5).
  6. Your module is disabled or loads before the module whose plugin you override (`<sequence>`).
