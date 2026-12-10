---
when: always
order: 30
description: Magento 2 backend architecture rules (DI, plugins, service contracts, schema, config, areas, caches)
---
# Magento core (backend)

## Dependency injection
- Inject dependencies through the constructor. Never call `ObjectManager::getInstance()` in module code.
- Type-hint interfaces (`Api\…Interface`, `@api`), not concrete models: `ProductRepositoryInterface`, not `ProductRepository`.
- Create objects with dependencies through the generated `…Factory` (`$this->thingFactory->create(['data' => $data])`), not `new`.
- Inject a `…\Proxy` through di.xml `<argument xsi:type="object">` for heavy, rarely used or circular dependencies, and for every CLI command dependency. Do not type-hint the Proxy.
- Keep constructors free of logic and I/O.
- Don't declare `final` or `readonly` classes that may get plugins or a Proxy: the generated subclass fatals. `readonly` promoted properties are fine.
- Put area-specific DI in `etc/<area>/di.xml` (`frontend`, `adminhtml`, `webapi_rest`, `graphql`, `crontab`). Use `etc/di.xml` only for config that applies everywhere.

## Extension mechanisms (prefer the first that works)
- DI configuration: change a constructor `<argument>`, add an `<item>` to an array argument, or declare a `<virtualType>`.
- Observer: react to an event that already fires. Observers implement `ObserverInterface`, stay thin and delegate to a service.
- Plugin: change the arguments or result of a public method. Prefer `before`/`after`; use `around` only to wrap or skip the call, and always call `$proceed(...)` unless skipping is the point.
- Plugins never run on `final`, `static`, `private` or `protected` methods, constructors, `parent::` or `self::` calls, or objects built with `new`. A `$this->method()` call on a public method does run plugins, because `$this` is the generated Interceptor.
- Give every plugin a unique snake_case `name` and an explicit `sortOrder`. Declare it on the interface to cover all implementations.
- Preference: only for your own interface's implementation, or as a last resort. Two modules cannot both rewrite one class.
- Name custom events and observers with a vendor prefix: `acme_export_order_sent`.
@if(mcp)
- Before extending a class, run `di-inspect` and `plugin-list` (with `method`) to see existing preferences, arguments and plugin order in each area. Run `event-observers` before adding an observer.
@endif

## Service contracts and data access
- Read and write entities through repositories and service interfaces, filtering lists with `SearchCriteriaBuilder` and setting a page size. Don't use deprecated `$model->load()` / `$model->save()`.
- New entities get the full stack: `Api/Data/ThingInterface`, `Api/ThingRepositoryInterface`, a model, a resource model, a collection, a repository, and di.xml preferences.
- Write SQL only in resource models, with `$this->getConnection()`, bound parameters and `$this->getTable('name')` (table prefixes). Never put SQL in templates, blocks, controllers, observers or plugins.
- Add fields to core entities with `extension_attributes.xml` plus repository plugins, not new columns on core tables.
- Pass the store id explicitly to repositories and config reads in CLI, cron and queue code. Store 0 is admin/default.
@if(mcp)
- Use `eav-attributes` to inspect EAV attributes (backend type, scope, source model, sets) instead of guessing.
@endif

## Database
- Declare tables in `etc/db_schema.xml`. Never write new `InstallSchema` / `UpgradeSchema` / `UpgradeData` scripts.
- After every db_schema.xml change, run `{{ magento:setup:db-declaration:generate-whitelist --module-name=Vendor_Module }}` and commit `etc/db_schema_whitelist.json`. Without it, column and index removals are silently skipped.
- Change data in data patches (`Setup/Patch/Data`, `DataPatchInterface`). Make them idempotent, and never edit a patch that has already been applied; write a new one.
- Apply schema and patches with `{{ magento:setup:upgrade }}`. Don't run it on shared or production environments without approval.

## Configuration, ACL, i18n, logging
- Defaults go in `etc/config.xml` and admin fields in `etc/adminhtml/system.xml`. Every section gets an ACL `resource` declared in `etc/acl.xml`.
- Read config through a small `Model/Config` class wrapping `ScopeConfigInterface` with typed getters and a scope argument, not scattered `getValue('a/b/c')` calls.
- Store secrets with `backend_model="Magento\Config\Model\Config\Backend\Encrypted"` and mark the path `sensitive` in di.xml (`Magento\Config\Model\Config\TypePool`).
- Set values with `{{ magento:config:set path value }}` (`--lock-env` for environment-specific values), never by editing `core_config_data`.
- Admin controllers define `public const ADMIN_RESOURCE`. Webapi routes reference an ACL resource. Use `anonymous` and `self` only deliberately.
- Wrap user-facing strings in `__('Text %1', $value)`.
- Log through an injected `Psr\Log\LoggerInterface` with context arrays: `$this->logger->error('Export failed', ['order' => $id, 'exception' => $e])`. Never use `var_dump`/`echo`/`die`.
@if(mcp)
- Use `config-search` to find a config path by its admin label and `config-get` to see the effective value and which layer set it (config.xml, DB scope, config.php/env.php lock, env var).
@endif

## Areas, CLI and cron
- CLI, cron and queue consumers start without an area. Code that needs one (prices, URLs, design, translations) fails with "Area code is not set". Call `State::setAreaCode()` once at the entry point.
- `State::emulateAreaCode()` only swaps the area code. It does not load that area's di.xml plugins, design or translations.
- For store-specific work outside requests, use `Magento\Store\Model\App\Emulation::startEnvironmentEmulation()`, and call `stopEnvironmentEmulation()` in `finally`.
- Register CLI commands in di.xml under `Magento\Framework\Console\CommandListInterface`. A throwing command constructor breaks all of `{{ magento }}`.
- Make cron jobs and queue consumers idempotent. Consumers keep old code in memory: restart them after deploys with `{{ magento:queue:consumers:restart }}`.
@if(mcp)
- Debug with `cron-jobs` (schedule, last runs, whether cron runs at all), `indexer-status` (stale data, backlog), `cache-status` and `routes`.
@endif

## Generated code and caches
- Factories, Proxies, Interceptors and `…Extension*` classes are generated into `generated/code`. Never create, edit or commit them.
- After changing a constructor signature, plugins or extension attributes, delete the affected `generated/code/<Vendor>/<Module>/…` files. In production mode, run `{{ magento:setup:di:compile }}`.
@if(package:creatuity/magento2-interceptors)
- This project uses compiled interceptors (`creatuity/magento2-interceptors`). Each plugin chain is baked into `generated/code/…/Interceptor.php` when it is generated, so a new, removed or re-ordered plugin does nothing, even in developer mode, until that Interceptor file is deleted. Then run `{{ magento:cache:clean config compiled_plugins }}`.
@if(mcp)
- `plugin-list` reports `interceptor.stale: true` when the baked plugins differ from di.xml.
@endif
@endif
- XML config (di, events, routes, system, acl, webapi, graphqls, extension attributes) is cached. After editing it, run `{{ magento:cache:clean config }}`. Clean specific types; don't run `cache:flush`.
@if(skills)
- Activate the `magento-module-development` skill when creating or changing a module (it has the full change-to-command table), `magento-plugins` for plugins and observers, `magento-declarative-schema` for tables, patches and EAV attributes, and `magento-cli-command` for console commands.
@endif
