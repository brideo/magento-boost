---
name: magento-module-development
description: Create or change a Magento 2 / Mage-OS / Adobe Commerce module - registration.php, module.xml sequence, composer.json, DI (preferences, arguments, virtual types, proxies, factories), observers, cron jobs, admin config with ACL, service contracts - and know exactly which cache to clean or code to regenerate after each kind of change. Use when the user asks to create a module or extension, add a feature to an existing module, wire DI, add an observer, cron job or admin setting, or when "my change does nothing".
when: always
---
# Magento module development

Related skills: `magento-plugins` (plugins and observers in depth), `magento-declarative-schema` (tables, patches, EAV attributes), `magento-cli-command` (console commands). The XML file reference, with schema URNs, is in [rules/xml-files.md](rules/xml-files.md).

## 1. Explore first
@if(mcp)
- Run `module-info` with `filter` set to the project vendor prefix to see existing custom modules, then `module="Vendor_Module"` to see what one declares (plugins, observers, routes, cron jobs, tables, commands, patches).
- Run `module-info` on the core module you are extending to find its sequence and declared files.
- Run `di-inspect` and `plugin-list` on any class you will depend on or change.
@else
- List modules with `{{ magento:module:status }}` and read the module's `etc/` folder.
@endif
- Read sibling files in the same module (or a similar module) and copy their structure, naming and style.

## 2. Module skeleton
```
app/code/Vendor/Module/
  registration.php
  composer.json
  etc/module.xml
```
```php
<?php
declare(strict_types=1);

use Magento\Framework\Component\ComponentRegistrar;

ComponentRegistrar::register(ComponentRegistrar::MODULE, 'Vendor_Module', __DIR__);
```
```xml
<?xml version="1.0"?>
<config xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance" xsi:noNamespaceSchemaLocation="urn:magento:framework:Module/etc/module.xsd">
    <module name="Vendor_Module">
        <sequence>
            <module name="Magento_Sales"/>
        </sequence>
    </module>
</config>
```
```json
{
    "name": "vendor/module-module",
    "type": "magento2-module",
    "require": {"php": "~8.2.0||~8.3.0||~8.4.0||~8.5.0", "magento/framework": "*", "magento/module-sales": "*"},
    "autoload": {"files": ["registration.php"], "psr-4": {"Vendor\\Module\\": ""}}
}
```
- Folder names must equal the module name parts (`app/code/Vendor/Module` ↔ `Vendor_Module`).
- Omit `setup_version` in module.xml; schema and data come from db_schema.xml and patches.
- `<sequence>` controls config load order only. Add the modules whose di.xml, layout or config you override or plugin. Put code dependencies in composer.json `require`.
- Depend on `magento/*` package names. Mage-OS packages `replace` them, so the same composer.json works on every distribution.
- Enable and install:
  ```bash
  {{ magento:module:enable Vendor_Module }}
  {{ magento:setup:upgrade }}
  ```
  Commit the resulting `app/etc/config.php` change.

Directory conventions:
- `Api/` and `Api/Data/` for service contracts
- `Model/` and `Model/ResourceModel/` for implementations and DB access
- `Controller/` and `Controller/Adminhtml/` for controllers
- `ViewModel/`
- `Block/` only when a ViewModel can't do it
- `Observer/`, `Plugin/`, `Console/Command/`, `Cron/`
- `Setup/Patch/{Data,Schema}/`
- `view/{frontend,adminhtml,base}/`
- `i18n/`
- `Test/{Unit,Integration}/`

## 3. Dependency injection recipes (`etc/di.xml`)
```xml
<!-- Implementation for your interface -->
<preference for="Vendor\Module\Api\ThingRepositoryInterface" type="Vendor\Module\Model\ThingRepository"/>

<!-- Constructor argument override, Proxy for a heavy dependency -->
<type name="Vendor\Module\Model\Exporter">
    <arguments>
        <argument name="client" xsi:type="object">Vendor\Module\Model\Http\Client\Proxy</argument>
        <argument name="batchSize" xsi:type="number">200</argument>
        <argument name="handlers" xsi:type="array">
            <item name="order" xsi:type="object">Vendor\Module\Model\Handler\Order</item>
        </argument>
    </arguments>
</type>

<!-- Virtual type: a configured variant without a new PHP class -->
<virtualType name="Vendor\Module\Logger\Handler" type="Magento\Framework\Logger\Handler\Base">
    <arguments><argument name="fileName" xsi:type="string">/var/log/vendor_module.log</argument></arguments>
</virtualType>
<virtualType name="Vendor\Module\Logger" type="Magento\Framework\Logger\Monolog">
    <arguments>
        <argument name="name" xsi:type="string">vendor_module</argument>
        <argument name="handlers" xsi:type="array"><item name="file" xsi:type="object">Vendor\Module\Logger\Handler</item></argument>
    </arguments>
</virtualType>
<type name="Vendor\Module\Model\Exporter">
    <arguments><argument name="logger" xsi:type="object">Vendor\Module\Logger</argument></arguments>
</type>
```
- Array arguments merge across modules by `<item name>`. Use the same name to replace an item and a new name to add one.
- Argument `xsi:type` values: `object`, `string`, `boolean`, `number`, `const`, `init_parameter`, `array`, `null`.
- Use `shared="false"` on a `<type>` (or on an object argument) when every consumer needs a fresh instance.
@if(mcp)
- Verify with `di-inspect` (`type`, `area`). It shows the resolved class, configured arguments, and which di.xml won when several declare the same thing.
@endif

## 4. Observers (`etc/events.xml` or `etc/<area>/events.xml`)
```xml
<config xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance" xsi:noNamespaceSchemaLocation="urn:magento:framework:Event/etc/events.xsd">
    <event name="sales_order_place_after">
        <observer name="vendor_module_export_order" instance="Vendor\Module\Observer\ExportOrder"/>
    </event>
</config>
```
```php
class ExportOrder implements \Magento\Framework\Event\ObserverInterface
{
    public function __construct(private readonly \Vendor\Module\Model\Exporter $exporter) {}

    public function execute(\Magento\Framework\Event\Observer $observer): void
    {
        $this->exporter->queue($observer->getEvent()->getData('order'));
    }
}
```
- Keep observers thin and fast, and never throw from them unless aborting the action is intended. Slow work goes to a message queue.
- Model events are `{_eventPrefix}_save_before|save_after|load_after|delete_after` (e.g. `catalog_product_save_after`). Controller events are `controller_action_predispatch_{route}_{controller}_{action}`.
@if(mcp)
- `event-observers` (`event`, with `find_dispatchers: true`) confirms that the event exists, shows what already listens and where it is dispatched.
@endif

## 5. Cron jobs (`etc/crontab.xml`)
```xml
<config xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance" xsi:noNamespaceSchemaLocation="urn:magento:module:Magento_Cron:etc/crontab.xsd">
    <group id="default">
        <job name="vendor_module_export_orders" instance="Vendor\Module\Cron\ExportOrders" method="execute">
            <schedule>*/15 * * * *</schedule>
            <!-- or <config_path>vendor_module/export/cron_expr</config_path> to make it admin-configurable -->
        </job>
    </group>
</config>
```
- Use a custom group (`etc/cron_groups.xml`, `use_separate_process=1`) for long jobs so they don't block `default`.
- Make jobs idempotent and safe to overlap. Use `LockManagerInterface` when they are not.
- Cron runs in the `crontab` area. Test with `{{ magento:cron:run --group=default }}`.
@if(mcp)
- `cron-jobs` (`job`) shows the effective schedule, recent runs with error messages, and whether cron runs at all.
@endif

## 6. Admin configuration and ACL
- `etc/acl.xml` declares `Vendor_Module::config` under `Magento_Backend::admin` > `Magento_Backend::stores` > `Magento_Backend::stores_settings` > `Magento_Config::config`.
- `etc/adminhtml/system.xml` declares a `<section>` with `<resource>Vendor_Module::config</resource>`, then groups and fields with `showInDefault/showInWebsite/showInStore`, `source_model` and `backend_model`.
- `etc/config.xml` holds the defaults under `<default><section><group><field>`.
- Secrets: `<field type="obscure">` with `backend_model="Magento\Config\Model\Config\Backend\Encrypted"`, plus a di.xml `TypePool` `sensitive` item.
- Read config through `Model/Config`, using `$this->scopeConfig->getValue(self::XML_PATH_X, ScopeInterface::SCOPE_STORE, $storeId)`.
@if(mcp)
- `config-search` finds existing paths by label. `config-get` shows the effective value per scope and which layer set it.
@endif

## 7. After a change: what to run
| You changed | Run |
|---|---|
| New module, module.xml, db_schema.xml, patch, indexer/mview/queue topology | `{{ magento:setup:upgrade }}` |
| db_schema.xml | first `{{ magento:setup:db-declaration:generate-whitelist --module-name=Vendor_Module }}` |
| di.xml preference/argument/virtual type | `{{ magento:cache:clean config }}` |
| Constructor signature of a class with plugins, or of a Factory/Proxy target | delete `generated/code/<Vendor>/<Module>/<Class>/` (Interceptor/Proxy) and `<Class>Factory.php` |
| Plugin added, removed or re-ordered | `{{ magento:cache:clean config }}`; on compiled interceptors also delete the target's `generated/code/.../Interceptor.php` and clean `compiled_plugins` |
| extension_attributes.xml | `{{ magento:cache:clean config }}` + delete the target interface's generated `…Extension.php` / `…ExtensionInterface.php` (e.g. `generated/code/Magento/Sales/Api/Data/OrderExtension*.php`) |
| events.xml, routes.xml, crontab.xml, config.xml, system.xml, acl.xml, menu.xml | `{{ magento:cache:clean config }}` |
| webapi.xml | `{{ magento:cache:clean config config_webservice }}` |
| schema.graphqls / resolvers | `{{ magento:cache:clean config graphql_query_resolver_result }}` |
| Layout XML, templates, ViewModel output | `{{ magento:cache:clean layout block_html full_page }}` |
| i18n CSV | `{{ magento:cache:clean translate full_page }}` |
| EAV attribute definition | `{{ magento:cache:clean eav }}` |
| Queue consumer code | `{{ magento:queue:consumers:restart }}` |
| Anything, production mode or `generated/metadata/global.php` present | `{{ magento:setup:di:compile }}` (+ `setup:static-content:deploy` for frontend assets) |

- Use `cache:clean <types>`, never `cache:flush` (it can wipe a shared Redis).
- Ask before running `setup:upgrade`, `setup:di:compile` or `deploy:mode:set` on anything but a local environment.
@if(mcp)
- `cache-status` lists invalidated types, and `plugin-list` reports a stale compiled Interceptor.
@endif

## 8. Done checklist
- `{{ magento:module:status Vendor_Module }}` shows the module enabled, and `app/etc/config.php` is committed.
- Every XML file validates (setup:upgrade or cache clean raises no XSD errors).
@if(mcp)
- `last-error` shows no new exception.
@endif
- PHPDoc on public methods, `declare(strict_types=1);`, and a passing coding standard check: `{{ bin:phpcs --standard=Magento2 app/code/Vendor/Module }}`.
- Unit or integration tests exist for the new behaviour.
