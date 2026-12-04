---
name: magento-rest-endpoint
description: Add a Magento 2 / Mage-OS / Adobe Commerce REST (and SOAP) Web API endpoint backed by a service contract - Api and Data interfaces, di.xml preferences, webapi.xml route, acl.xml resource, "mine" customer routes, extension attributes on core entities - and verify route, ACL and signature. Use when the user asks for a REST API, a webapi.xml route, an endpoint for an ERP/PIM/integration, extension attributes on orders/products/customers, or a broken REST response.
when: module:Magento_Webapi
---
# REST endpoint on a service contract

## 1. Explore
@if(mcp)
- `webapi-routes` with `url` set to the path you plan. Check for a clash or an existing endpoint, and see how core shapes similar routes. An exact URL also returns the method signature.
- `webapi-routes` with `service` set to a similar core repository, to copy its patterns.
- `acl-resources` with a `search` to choose the parent resource.
- To add data to an existing response (order, product, customer), use `extension-attributes` with `interface` set to the core data interface, then go to step 5.
@else
- Read `vendor/*/module-<similar>/etc/webapi.xml` and the matching `Api/*Interface.php`.
@endif

## 2. Service contract (base module)
- `Api/ThingRepositoryInterface.php`:
  - methods `getById(int $id)`, `getList(SearchCriteriaInterface $criteria)`, `save(ThingInterface $thing)`, `deleteById(int $id)`;
  - **full docblocks** on each: FQCN `@param` and `@return` (`\Vendor\M\Api\Data\ThingInterface[]` for lists) and `@throws`. The serializer reads them.
- `Api/Data/ThingInterface.php`:
  - extends `\Magento\Framework\Api\ExtensibleDataInterface`;
  - has key constants and a getter/setter pair per field;
  - has `getExtensionAttributes(): ?ThingExtensionInterface` and `setExtensionAttributes(ThingExtensionInterface $a): static`;
  - do not create `ThingExtensionInterface`; it is generated.
- `Api/Data/ThingSearchResultsInterface.php` extends `SearchResultsInterface`, with `@return \Vendor\M\Api\Data\ThingInterface[]` on `getItems()`.
- `etc/di.xml`: add a `<preference>` for each interface. The model extends `AbstractExtensibleModel`. The repository uses `CollectionProcessorInterface` for `getList` and throws `NoSuchEntityException`/`CouldNotSaveException`.

## 3. ACL (`etc/acl.xml`)
```xml
<acl><resources><resource id="Magento_Backend::admin">
    <resource id="Vendor_Module::things" title="Things" sortOrder="80"/>
</resource></resources></acl>
```

## 4. Routes (`etc/webapi.xml`)
```xml
<routes xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance" xsi:noNamespaceSchemaLocation="urn:magento:module:Magento_Webapi:etc/webapi.xsd">
    <route url="/V1/vendor-things/mine" method="GET">
        <service class="Vendor\Module\Api\ThingRepositoryInterface" method="getByCustomerId"/>
        <resources><resource ref="self"/></resources>
        <data><parameter name="customerId" force="true">%customer_id%</parameter></data>
    </route>
    <route url="/V1/vendor-things/:id" method="GET">
        <service class="Vendor\Module\Api\ThingRepositoryInterface" method="getById"/>
        <resources><resource ref="Vendor_Module::things"/></resources>
    </route>
    <route url="/V1/vendor-things" method="GET">
        <service class="Vendor\Module\Api\ThingRepositoryInterface" method="getList"/>
        <resources><resource ref="Vendor_Module::things"/></resources>
    </route>
    <route url="/V1/vendor-things" method="POST">
        <service class="Vendor\Module\Api\ThingRepositoryInterface" method="save"/>
        <resources><resource ref="Vendor_Module::things"/></resources>
    </route>
</routes>
```
- `:id` binds to the method parameter of the same name. A POST/PUT body is keyed by the parameter name: `{"thing": {...}}`.
- `self` routes must force `%customer_id%` (or `customer.id`), so a customer can never pass another customer's ID.
- Ask the user before making anything `anonymous`. Anonymous is only acceptable for public read-only data.

## 5. Extension attributes on core entities
- `etc/extension_attributes.xml`: `<extension_attributes for="Magento\Sales\Api\Data\OrderInterface"><attribute code="vendor_points" type="int"/></extension_attributes>`.
- Store the values in your own table (`db_schema.xml` plus `db_schema_whitelist.json`).
- Add plugins on the repository:
  - `afterGet` and `afterGetList` set them via `getExtensionAttributes()->setVendorPoints()`;
  - `afterSave` persists them.
- Then remove the stale generated classes (`generated/code/Magento/Sales/Api/Data/OrderExtension*`) and clean the caches below.

## 6. Apply and verify
- New module or schema: `{{ magento:setup:upgrade }}` (ask first). Config only: `{{ magento:cache:clean config config_webservice config_integration_api reflection }}`.
@if(mcp)
- `webapi-routes` with the exact `url`. Confirm the service, `resources`, `forced_parameters` and the `signature`. A missing or `?` type means a broken docblock.
@endif
- Call it with a token. Ask the user for credentials; never guess them.
```bash
TOKEN=$(curl -s -X POST https://<store>/rest/V1/integration/admin/token -H 'Content-Type: application/json' -d '{"username":"<user>","password":"<pass>"}' | tr -d '"')
curl -s https://<store>/rest/default/V1/vendor-things/1 -H "Authorization: Bearer $TOKEN"
```
- Expect 401 without a token, 404 for a missing ID and 400 for invalid input.
- Tests:
  - unit test the repository with mocked collection/resource dependencies;
  - integration test the save/get round trip with `#[DataFixture]`;
  - write an api-functional `WebapiAbstract` test when that suite is configured.

## Checklist
- [ ] Every API method has FQCN docblock types. No `array`/`mixed`/`AbstractModel`.
- [ ] Every data field has a getter and a setter.
- [ ] `self` routes force the customer ID.
- [ ] The ACL id exists in `acl.xml`.
- [ ] Errors are Magento exceptions, never `false`/`null`.
- [ ] phpcs is clean on the module.
