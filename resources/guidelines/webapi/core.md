---
when: module:Magento_Webapi && file:app/code/*/*/etc/webapi.xml
order: 60
description: Service contracts, webapi.xml, ACL and extension attributes
---
# Web API (REST/SOAP)
- Expose **service contracts** (`Api/*Interface`, `Api/Data/*Interface`), never controllers or models. Bind each one with a `<preference>` in `etc/di.xml`.
- The REST/SOAP serializer reads **docblocks**. Every API method needs FQCN `@param`/`@return` types (`\Vendor\Module\Api\Data\ItemInterface[]` for lists) and `@throws`. `array`, `mixed`, unions and `AbstractModel` types break or leak.
- Data interfaces extend `ExtensibleDataInterface` and need a getter **and** setter per field: the input processor hydrates through setters. JSON keys are the snake_case of the getter (`getQtyOrdered()` maps to `qty_ordered`).
- Never write `*ExtensionInterface` or `*Extension` classes; they are generated. After changing `extension_attributes.xml`, remove the stale generated files and run `{{ magento:cache:clean config reflection }}`.
- Extension attributes are not loaded or saved automatically. Populate them in repository plugins (`afterGet`, `afterGetList`) and persist them in `afterSave` to your own table.
- Signal errors with exceptions, not `false` or `null`: `NoSuchEntityException` (404), `InputException`/`LocalizedException` (400), `AuthorizationException` (401/403).
- `webapi.xml` resources:
  - `Vendor_Module::resource` for admin or integration tokens. The id must exist in `etc/acl.xml`.
  - `self` for the calling customer. **Always** add `<parameter name="customerId" force="true">%customer_id%</parameter>`.
  - `anonymous` only for public, read-only data.
```xml
<route url="/V1/vendor-points/mine" method="GET">
    <service class="Vendor\Points\Api\PointsRepositoryInterface" method="getByCustomerId"/>
    <resources><resource ref="self"/></resources>
    <data><parameter name="customerId" force="true">%customer_id%</parameter></data>
</route>
```
- Version URLs as `/V1/...`. Declare `/mine` routes before `/:id` routes on the same path. Use GET to read, POST to create, PUT to replace and DELETE to remove.
- After `webapi.xml`/`acl.xml` changes, run `{{ magento:cache:clean config config_webservice config_integration_api }}`.
- Get test tokens from `POST /rest/V1/integration/admin/token` or `/rest/V1/integration/customer/token`. Integration tokens only work as bearer tokens with `oauth/consumer/enable_integration_as_bearer` = 1. Ask for credentials; never guess them.
@if(mcp)
- Use `webapi-routes` (with an exact `url` you also get the method signature) before adding or calling a route, `acl-resources` to choose an ACL id, and `extension-attributes` before adding or reading extension attributes.
@endif
@if(skills)
- Activate `magento-rest-endpoint` when adding an endpoint or extension attributes.
@endif
