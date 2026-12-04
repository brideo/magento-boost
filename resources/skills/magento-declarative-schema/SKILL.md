---
name: magento-declarative-schema
description: Create or change Magento 2 database tables, columns, indexes and foreign keys with declarative schema (db_schema.xml + db_schema_whitelist.json), and write data patches, schema patches and EAV attribute patches (product, category, customer attributes). Use when the user asks to add a table or column, change or drop schema, seed or migrate data, add a product/customer/category attribute, or mentions InstallSchema, UpgradeSchema, UpgradeData, setup_version or patch_list.
when: always
---
# Declarative schema and patches

## 1. Look before you change
@if(mcp)
- `database-schema` with `filter` set to your table: shows live columns, indexes, foreign keys and which modules declare the table. Check exact types before adding a foreign key, and avoid clashing with another module's column.
- `module-info` with `module`: lists the module's tables and whether each patch is applied.
- `eav-attributes` with `entity_type` and `attribute_code`: shows an existing attribute's backend type, value table, scope and sets.
@endif
- Never `ALTER TABLE` by hand. The next `setup:upgrade` will revert or fight it.

## 2. New table (`etc/db_schema.xml`)
```xml
<?xml version="1.0"?>
<schema xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance"
        xsi:noNamespaceSchemaLocation="urn:magento:framework:Setup/Declaration/Schema/etc/schema.xsd">
    <table name="vendor_module_export_log" resource="default" engine="innodb" comment="Export log">
        <column xsi:type="int" name="log_id" unsigned="true" nullable="false" identity="true" comment="Log ID"/>
        <column xsi:type="int" name="order_id" unsigned="true" nullable="false" comment="Order ID"/>
        <column xsi:type="varchar" name="status" length="32" nullable="false" default="pending" comment="Status"/>
        <column xsi:type="text" name="message" nullable="true" comment="Message"/>
        <column xsi:type="decimal" name="amount" precision="20" scale="4" nullable="true" comment="Amount"/>
        <column xsi:type="timestamp" name="created_at" nullable="false" default="CURRENT_TIMESTAMP" on_update="false" comment="Created"/>
        <column xsi:type="timestamp" name="updated_at" nullable="false" default="CURRENT_TIMESTAMP" on_update="true" comment="Updated"/>
        <constraint xsi:type="primary" referenceId="PRIMARY">
            <column name="log_id"/>
        </constraint>
        <constraint xsi:type="foreign" referenceId="VENDOR_MODULE_EXPORT_LOG_ORDER_ID_SALES_ORDER_ENTITY_ID"
                    table="vendor_module_export_log" column="order_id"
                    referenceTable="sales_order" referenceColumn="entity_id" onDelete="CASCADE"/>
        <constraint xsi:type="unique" referenceId="VENDOR_MODULE_EXPORT_LOG_ORDER_ID">
            <column name="order_id"/>
        </constraint>
        <index referenceId="VENDOR_MODULE_EXPORT_LOG_STATUS" indexType="btree">
            <column name="status"/>
        </index>
    </table>
</schema>
```
- Column types:
  - integers: `smallint`, `int`, `bigint`, `tinyint`
  - `boolean`, `decimal`, `float`, `double`
  - strings: `varchar` (needs `length`), `char`, `text`, `mediumtext`, `longtext`, `json`
  - binary: `blob`, `mediumblob`, `longblob`, `varbinary`
  - dates: `date`, `datetime`, `timestamp`
- A foreign key column must match the referenced column exactly: type, `unsigned` and size. On Adobe Commerce with staging, catalog, CMS and sales-rule tables link by `row_id`.
- Prefix tables with the vendor and module. Keep `referenceId` upper-case; Magento hashes long names.
- Always add a `comment` to tables and columns; the coding standard and admins rely on it.

## 3. Extend a core table
Declare only your additions, in your module, and add the owning module to `<sequence>`:
```xml
<table name="sales_order">
    <column xsi:type="varchar" name="vendor_erp_ref" length="64" nullable="true" comment="ERP reference"/>
</table>
```
- Prefer a separate table keyed by the entity id, or an extension attribute, over columns on hot core tables.
- A `sales_order` column only shows in the admin grid if it is also added to `sales_order_grid` and to the grid's di.xml `columns` mapping.

## 4. Whitelist (required)
```bash
{{ magento:setup:db-declaration:generate-whitelist --module-name=Vendor_Module }}
```
- Run it after every db_schema.xml change and commit `etc/db_schema_whitelist.json`.
- Magento only drops or renames columns, indexes and constraints that are listed in the module's whitelist. Without it, removals are silently ignored.

## 5. Change, rename, remove
- **Remove a column or index:** delete it from db_schema.xml and keep it in the whitelist; the whitelist entry is what authorises the drop.
- **Rename a column and keep its data:** `<column name="new_name" onCreate="migrateDataFrom(old_name)" …/>`, then remove the old column.
- **Rename a table:** `<table name="new_name" onCreate="migrateDataFromAnotherTable(old_name)">`.
- **Remove an element declared by another module:** `disabled="true"` on that element in your db_schema.xml. Use with care.
- **Preview:** `{{ magento:setup:upgrade --dry-run=1 }}` writes the SQL it would run to `var/log/dry-run-installation.log`. `--safe-mode=1` dumps data from destructive changes to `var/declarative_dumps_csv/`.

## 6. Data patch (`Setup/Patch/Data/*.php`)
```php
<?php
declare(strict_types=1);

namespace Vendor\Module\Setup\Patch\Data;

use Magento\Framework\Setup\ModuleDataSetupInterface;
use Magento\Framework\Setup\Patch\DataPatchInterface;

class AddDefaultExportStatuses implements DataPatchInterface
{
    public function __construct(private readonly ModuleDataSetupInterface $moduleDataSetup)
    {
    }

    public function apply(): self
    {
        $connection = $this->moduleDataSetup->getConnection();
        $connection->startSetup();
        $connection->insertOnDuplicate(
            $this->moduleDataSetup->getTable('vendor_module_export_status'),
            [['code' => 'pending', 'label' => 'Pending'], ['code' => 'sent', 'label' => 'Sent']],
            ['label']
        );
        $connection->endSetup();
        return $this;
    }

    public static function getDependencies(): array
    {
        return [];
    }

    public function getAliases(): array
    {
        return [];
    }
}
```
- A patch runs once and is recorded in `patch_list` by class name.
  - Never edit an applied patch; add a new one.
  - Renaming the class makes it run again unless the old name is in `getAliases()`.
- List patches that must run first in `getDependencies()`.
- Make patches idempotent (`insertOnDuplicate`, existence checks). They also run on fresh installs and on databases that already have the data.
- Use services or repositories when the entity has business logic: CMS blocks and pages via their repositories, config via `Magento\Framework\App\Config\Storage\WriterInterface`. Raw inserts are fine for your own tables.
- Implement `PatchRevertableInterface::revert()` only if the module must be uninstallable.
- Schema patches (`Setup/Patch/Schema`, `SchemaPatchInterface`) are only for DDL that db_schema.xml cannot express, such as triggers or data-dependent changes.

## 7. EAV attribute patch
```php
use Magento\Catalog\Model\Product;
use Magento\Eav\Model\Entity\Attribute\ScopedAttributeInterface;
use Magento\Eav\Setup\EavSetupFactory;

// constructor: ModuleDataSetupInterface $moduleDataSetup, EavSetupFactory $eavSetupFactory
public function apply(): self
{
    $eavSetup = $this->eavSetupFactory->create(['setup' => $this->moduleDataSetup]);
    $eavSetup->addAttribute(Product::ENTITY, 'vendor_erp_code', [
        'type' => 'varchar',            // backend type: static|varchar|int|decimal|text|datetime
        'label' => 'ERP Code',
        'input' => 'text',              // text|textarea|select|multiselect|boolean|date|price|media_image
        'required' => false,
        'global' => ScopedAttributeInterface::SCOPE_GLOBAL,  // SCOPE_STORE | SCOPE_WEBSITE
        'visible' => true,
        'user_defined' => true,
        'searchable' => false,
        'filterable' => false,
        'visible_on_front' => false,
        'used_in_product_listing' => false,
        'group' => 'General',          // added to this group in every attribute set
        'sort_order' => 200,
    ]);
    return $this;
}
```
- Select attributes: add `'source' => Vendor\Module\Model\Source\Thing::class` (implements `getAllOptions()`), or `'option' => ['values' => ['Red', 'Blue']]` for options stored in the DB.
- Category attributes use `Magento\Catalog\Model\Category::ENTITY`. The admin form also needs a `view/adminhtml/ui_component/category_form.xml` field.
- Customer and address attributes:
  - Use `Magento\Customer\Setup\CustomerSetupFactory` and the `customer` / `customer_address` entity.
  - Then add the attribute to the default attribute set and group.
  - Set `used_in_forms` (`adminhtml_customer`, `customer_account_create`, `customer_account_edit`) on `$customerSetup->getEavConfig()->getAttribute(...)` and save it.
- Remove an attribute with `$eavSetup->removeAttribute(Product::ENTITY, 'code')` in a new patch.
- Then `{{ magento:cache:clean eav }}`, and reindex affected indexers if the attribute is searchable or filterable.

## 8. Apply and verify
```bash
{{ magento:setup:db-declaration:generate-whitelist --module-name=Vendor_Module }}
{{ magento:setup:upgrade }}
```
- Ask before running `setup:upgrade` outside a local environment. Add `--keep-generated` in production pipelines.
@if(mcp)
- `database-schema` should show your columns and indexes. `module-info` should show every patch with `applied: true`. `eav-attributes` should show the new attribute.
@endif
- "Cannot add foreign key constraint" means the column types or unsigned flags differ, or existing rows violate the key. Clean the data in a patch that runs first (`getDependencies`).
