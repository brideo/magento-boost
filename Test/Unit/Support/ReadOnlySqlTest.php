<?php
/**
 * UpturnStudio_Boost
 */
declare(strict_types=1);

namespace UpturnStudio\Boost\Test\Unit\Support;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use UpturnStudio\Boost\Support\ReadOnlySql;

class ReadOnlySqlTest extends TestCase
{
    public static function allowed(): array
    {
        return [
            ['SELECT * FROM store'],
            ['select entity_id, sku from catalog_product_entity where sku = "a;b" limit 5'],
            ["SELECT 'DROP TABLE x' AS text"],
            ['SHOW TABLES'],
            ['SHOW CREATE TABLE sales_order'],
            ['DESCRIBE core_config_data'],
            ['EXPLAIN SELECT * FROM sales_order WHERE customer_id = 1'],
            ['WITH recent AS (SELECT * FROM sales_order) SELECT COUNT(*) FROM recent'],
            ['SELECT 1;'],
            ['SELECT `update`, `delete` FROM some_table'],
            ['SELECT * FROM store -- trailing comment with DELETE'],
        ];
    }

    public static function refused(): array
    {
        return [
            ['DELETE FROM store'],
            ['UPDATE core_config_data SET value = 1'],
            ['INSERT INTO store VALUES (1)'],
            ['DROP TABLE store'],
            ['SELECT 1; DROP TABLE store'],
            ['SELECT * INTO OUTFILE "/tmp/x" FROM store'],
            ['WITH a AS (SELECT 1) DELETE FROM store'],
            ['/*! DROP TABLE x */ SELECT 1'],
            ['SELECT SLEEP(10)'],
            ['SELECT * FROM store FOR UPDATE'],
            ['SET GLOBAL read_only = 0'],
            ['CALL some_procedure()'],
            ['LOAD DATA INFILE "x" INTO TABLE store'],
            [''],
        ];
    }

    #[DataProvider('allowed')]
    public function testAllowsReadOnlyQueries(string $sql): void
    {
        $this->assertNull(ReadOnlySql::check($sql), $sql);
    }

    #[DataProvider('refused')]
    public function testRefusesWrites(string $sql): void
    {
        $this->assertNotNull(ReadOnlySql::check($sql), $sql);
    }
}
