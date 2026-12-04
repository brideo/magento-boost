# Module XML files: location, schema URN, cache to clean

Copy the root element from a core file of the same type. Every file needs its `xsi:noNamespaceSchemaLocation`. A wrong or missing URN makes `setup:upgrade` fail with a validation error, or makes the file be ignored.

| File | Location | Root element / URN | Clean after editing |
|---|---|---|---|
| module.xml | `etc/` | `<config>` `urn:magento:framework:Module/etc/module.xsd` | `setup:upgrade` |
| di.xml | `etc/`, `etc/<area>/` | `<config>` `urn:magento:framework:ObjectManager/etc/config.xsd` | `config`, delete affected `generated/code`, `compiled_plugins` (compiled interceptors) |
| events.xml | `etc/`, `etc/<area>/` | `<config>` `urn:magento:framework:Event/etc/events.xsd` | `config` |
| routes.xml | `etc/frontend/`, `etc/adminhtml/` | `<config>` `urn:magento:framework:App/etc/routes.xsd` | `config` |
| crontab.xml | `etc/` | `<config>` `urn:magento:module:Magento_Cron:etc/crontab.xsd` | `config` |
| cron_groups.xml | `etc/` | `<config>` `urn:magento:module:Magento_Cron:etc/cron_groups.xsd` | `config` |
| config.xml | `etc/` | `<config>` `urn:magento:module:Magento_Store:etc/config.xsd` | `config` |
| system.xml | `etc/adminhtml/` | `<config>` `urn:magento:module:Magento_Config:etc/system_file.xsd` | `config` |
| acl.xml | `etc/` | `<config>` `urn:magento:framework:Acl/etc/acl.xsd` | `config` |
| menu.xml | `etc/adminhtml/` | `<config>` `urn:magento:module:Magento_Backend:etc/menu.xsd` | `config` |
| webapi.xml | `etc/` | `<routes>` `urn:magento:module:Magento_Webapi:etc/webapi.xsd` | `config`, `config_webservice` |
| extension_attributes.xml | `etc/` | `<config>` `urn:magento:framework:Api/etc/extension_attributes.xsd` | `config`, delete `generated/code/.../*Extension*` |
| db_schema.xml | `etc/` | `<schema>` `urn:magento:framework:Setup/Declaration/Schema/etc/schema.xsd` | whitelist + `setup:upgrade` |
| indexer.xml | `etc/` | `<config>` `urn:magento:framework:Indexer/etc/indexer.xsd` | `config`, `setup:upgrade` |
| mview.xml | `etc/` | `<config>` `urn:magento:framework:Mview/etc/mview.xsd` | `config`, `setup:upgrade` (triggers) |
| communication.xml | `etc/` | `<config>` `urn:magento:framework:Communication/etc/communication.xsd` | `config` |
| queue_publisher.xml | `etc/` | `<config>` `urn:magento:framework-message-queue:etc/publisher.xsd` | `config`, `setup:upgrade` (AMQP topology) |
| queue_consumer.xml | `etc/` | `<config>` `urn:magento:framework-message-queue:etc/consumer.xsd` | `config`, restart consumers |
| queue_topology.xml | `etc/` | `<config>` `urn:magento:framework-message-queue:etc/topology.xsd` | `config`, `setup:upgrade` |
| cache.xml | `etc/` | `<config>` `urn:magento:framework:Cache/etc/cache.xsd` | `config` |
| sections.xml | `etc/frontend/` | `<config>` `urn:magento:module:Magento_Customer:etc/sections.xsd` | `config` |
| csp_whitelist.xml | `etc/` | `<csp_whitelist>` `urn:magento:module:Magento_Csp:etc/csp_whitelist.xsd` | `config`, `full_page` |
| schema.graphqls | `etc/` | GraphQL SDL (no XSD) | `config`, `graphql_query_resolver_result` |

The area directories are `frontend`, `adminhtml`, `webapi_rest`, `webapi_soap`, `graphql` and `crontab`. A file in an area directory merges on top of the `etc/` file for that area only.
