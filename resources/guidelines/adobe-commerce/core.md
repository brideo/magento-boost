---
when: edition:adobe-commerce
order: 40
description: Adobe Commerce rules (Content Staging row_id, Adobe-only modules, SaaS services, out-of-process extensibility)
---
# Adobe Commerce
- This is Adobe Commerce {{ magento_version }}. Adobe-only modules and tables exist here, so code must stay correct on Adobe Commerce and must not assume Open Source behaviour.

## Content Staging
- Staged entities (products, categories, CMS pages/blocks, catalog and cart price rules) have several rows per entity. The primary key is `row_id`, and `entity_id` comes from a `sequence_*` table.
- Join EAV value tables on `row_id`, not `entity_id`. A join on `entity_id` silently duplicates or mixes versions.
- Never hard-code the link field. Resolve it: `$metadataPool->getMetadata(ProductInterface::class)->getLinkField()`.
- Prefer repositories and collections over raw SQL. They apply the `created_in <= version < updated_in` filter for you. Raw SQL must add that filter itself.
- Don't cache `row_id`s: saving with a scheduled update creates a new row.

## Adobe modules
- Before building a feature, check for an existing Adobe module (Customer Segments, Related Product Rules, Reward Points, Store Credit, Gift Cards, RMA, Dynamic Blocks, Visual Merchandiser, Scheduled Import/Export, Admin Action Log, Admin scope permissions). Reuse it through its `Api/` interfaces.
- Never edit `vendor/magento/*` or copy Adobe modules into `app/code/Magento`. Extend with plugins, observers, extension attributes and di.xml arguments. Use a preference only as a last resort, and never on Adobe `@api` interfaces.
- Don't publish Adobe Commerce source in public repos or Marketplace packages.

## SaaS services
- Live Search, Catalog Service, Product Recommendations and Payment Services depend on the Commerce Services Connector (API keys plus SaaS data space) and on data-export feeds.
- With Live Search, storefront search does not use OpenSearch. Debug feeds and the connector, not OpenSearch. Resync with `{{ magento:saas:resync --feed=products }}`.

## Out-of-process extensibility
- For ERP/PIM/OMS integrations and async reactions to Commerce events, recommend Adobe I/O Events with an App Builder action over a PHP module.
- For synchronous checkout or cart decisions by an external system (stock, price, address or shipping/payment filtering), use webhooks with a timeout and a fallback.
- Use API Mesh to combine several GraphQL/REST sources, and the Admin UI SDK for admin screens of App Builder apps.
- Stay in-process (PHP module) for core rendering changes, transactional work on Commerce data, and latency-critical catalog logic.
@if(mcp)
- Use `adobe-commerce-modules` to see the Adobe-only modules and app/code customisations that target them. Run `staging-entity-info` before writing SQL against staged entities. Use `commerce-services-status` for SaaS connector and feed health.
@endif
@if(skills)
- Activate `adobe-commerce-staging` for staged-entity SQL, patches or imports, and `adobe-commerce-io-events-webhooks` for events, webhooks or App Builder integrations.
@endif
