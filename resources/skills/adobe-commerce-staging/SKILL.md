---
name: adobe-commerce-staging
description: Write correct SQL, collections, repositories, data patches, imports and bulk updates for Adobe Commerce Content Staging entities — products, categories, CMS pages and blocks, catalog and cart price rules — handling row_id vs entity_id, sequence tables and created_in/updated_in versions, while staying portable to Magento Open Source and Mage-OS. Use when code joins EAV value tables, writes raw SQL against catalog_product_entity, catalog_category_entity, cms_page, cms_block, catalogrule or salesrule, bulk-updates attributes, or when data looks duplicated or "reverts" after a scheduled update.
when: edition:adobe-commerce
---
# Adobe Commerce Content Staging

## 1. Inspect the real structure
@if(mcp)
- `staging-entity-info` with `entity_type` and `id` (or `sku`) shows the link field, the sequence table, every row with `created_in`/`updated_in`, the staging update that owns each row, and which row is active. Add `attributes` to see values per `row_id`.
- `staging-entity-info` with `action: "updates"` lists scheduled updates and how many entities each one touches.
@else
- `DESCRIBE catalog_product_entity`: a `row_id` primary key plus `created_in`/`updated_in` columns means staging is on.
@endif
- If the table has no `row_id`, the link field is `entity_id` (or `page_id`/`block_id`/`rule_id`). Still write portable code (step 2).

## 2. Never hard-code the link field
```php
$meta      = $this->metadataPool->getMetadata(\Magento\Catalog\Api\Data\ProductInterface::class);
$linkField = $meta->getLinkField();   // row_id on Adobe Commerce, entity_id on Open Source and Mage-OS
$select->joinLeft(
    ['v' => $connection->getTableName('catalog_product_entity_varchar')],
    "v.{$linkField} = e.{$linkField} AND v.attribute_id = :attr AND v.store_id = 0",
    ['value']
);
```
Use the interface that matches the entity: `CategoryInterface`, `Magento\Cms\Api\Data\PageInterface`, `BlockInterface`, `Magento\CatalogRule\Api\Data\RuleInterface`, `Magento\SalesRule\Api\Data\RuleInterface`.

## 3. Pick the right version in raw SQL
- Current version: `e.created_in <= :v AND e.updated_in > :v`. In PHP, get `:v` from `Magento\Staging\Model\VersionManager::getCurrentVersion()->getId()`, guarded with `class_exists`. In SQL, use the newest `staging_update.id` whose `start_time <= NOW()`, or `1` if there is none.
- `created_in = 1` is the base version. `updated_in = 2147483647` means the row never ends.
- Collections and repositories add the version filter for you. Prefer them, and use raw SQL only for bulk work that justifies it.

## 4. Writes
- Create entities through repositories or the import framework. A staged row needs its `sequence_*` value first.
- Before a bulk update, ask the user whether scheduled (future) versions should change too. If yes, update every `row_id` of the entity. If no, update only the active row.
- Never `DELETE` from a staged entity table by `entity_id`. Delete through the repository: the sequence row cascades.
- In data patches, use repositories. Staging applies the change to the current version.
- Never cache `row_id`s: a save with a schedule creates a new row.

## 5. Verify
@if(mcp)
- Re-run `staging-entity-info`: the active row shows the new values, and future rows behave as agreed.
@endif
- `SELECT entity_id, COUNT(*) FROM catalog_product_entity GROUP BY entity_id HAVING COUNT(*) > 1` should match the expected scheduled versions.
- Reindex (`{{ magento:indexer:reindex catalog_product_attribute catalogsearch_fulltext }}`) or rely on Update by Schedule, then `{{ magento:cache:clean full_page }}`.

## Checklist
- [ ] no `entity_id` join to EAV value tables when staging is on
- [ ] no hard-coded `row_id` (breaks Open Source and Mage-OS)
- [ ] raw SELECT/UPDATE statements filter by version
- [ ] scheduled updates agreed with the user before any bulk change
