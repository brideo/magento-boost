---
when: b2b
order: 42
description: Adobe Commerce B2B rules (companies, shared catalogs, quotes, purchase orders)
---
# Adobe Commerce B2B
- Each B2B feature (Company, Shared Catalog, Negotiable Quote, Quick Order, Requisition Lists, Purchase Orders) is switched on per website under `btob/website_configuration/*`. Check the setting. Never assume a feature is on.
- Shared catalogs control product visibility and price through customer groups and category permissions. Respect `Magento_SharedCatalog` and `Magento_CatalogPermissions`. Never filter products by company in custom code.
- Company users are customers linked through `company_advanced_customer_entity`. Authorise actions with `Magento\Company\Api\AuthorizationInterface::isAllowed('Magento_Company::…')`, not with your own role checks.
- Change negotiable quotes, purchase orders and company credit only through their management/repository APIs. Never set status columns directly: each has its own state machine and history.
- B2B GraphQL and REST APIs already exist (company, quotes, requisition lists, purchase orders). Search the docs before adding an endpoint.
- Keep B2B-dependent code in its own module, which declares its dependency on the B2B modules, so non-B2B installs still compile.
@if(mcp)
- Use `b2b-config` for enabled B2B modules, per-website feature flags and entity counts.
@endif
