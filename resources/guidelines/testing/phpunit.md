---
when: package:phpunit/phpunit
order: 70
description: Writing and running Magento unit and integration tests with PHPUnit
---
# PHPUnit
- Put unit tests in `<Module>/Test/Unit/<same path as class>Test.php` and integration tests in `<Module>/Test/Integration/...`. The phpunit configs only pick up those directories.
- Default to unit tests. Build the class under test with `new`, mock its **interfaces**, and never use the ObjectManager. Use integration tests for DI wiring, plugins, observers, repositories, collections and db_schema/patches.
@if(package:phpunit/phpunit>=10)
- PHPUnit 10+ reads metadata from attributes only: `#[DataProvider('cases')]`, `#[CoversClass(Foo::class)]`, `#[Test]`. Docblock `@dataProvider`/`@covers` are silently ignored. Data providers must be `public static`.
@endif
@if(package:phpunit/phpunit>=12)
- Use `createStub()` for collaborators you only configure, and keep `createMock()` for ones with `expects()`. Otherwise PHPUnit 12 reports a "No expectations were configured" notice per mock. Use `createConfiguredStub(Interface::class, ['getId' => 1])` for simple getters.
- `withConsecutive()` is gone. Use `willReturnOnConsecutiveCalls()` or `willReturnCallback()`.
@endif
- Run the narrowest selection, from the Magento root: `{{ bin:phpunit -c dev/tests/unit/phpunit.xml.dist --no-extensions app/code/Vendor/Module/Test/Unit }}`. Add `--filter testName` for one test. Without `--no-extensions` (or `cd dev/tests/unit`) the Allure extension fails to load.
@if(magento>=2.4.7)
- In integration tests, use fixture attributes, not legacy `_files` scripts: `#[DataFixture(ProductFixture::class, ['price' => 10], as: 'product')]`, `#[Config('path', 'value', 'store', 'default')]`, `#[AppArea('frontend')]`, `#[DbIsolation(true)]`. Reference earlier fixtures as `'$product.id$'`, and read them back with `DataFixtureStorageManager::getStorage()->get('product')`.
@else
- In integration tests, use `@magentoDataFixture`, `@magentoConfigFixture`, `@magentoAppArea` and `@magentoDbIsolation enabled` docblock annotations, and module fixture classes where they exist.
@endif
- Integration tests need `dev/tests/integration/etc/install-config-mysql.php` pointing at a **separate, empty** database. The bootstrap installs Magento into it (10–30 minutes the first time). Never point it at the store's database.
- Run integration tests from their directory, one file at a time: `cd dev/tests/integration && {{ php:-d memory_limit=-1 ../../../vendor/bin/phpunit -c phpunit.xml.dist ../../../app/code/Vendor/Module/Test/Integration/FooTest.php }}`. For faster iteration, copy the config to `phpunit.xml` with `TESTS_CLEANUP=disabled`, and re-enable it after schema, patch, di.xml or module changes.
- Assert on behaviour (return values, repository reads), not on hard-coded IDs or SKUs. Don't loosen or delete a failing assertion without asking.
@if(mcp)
- Use `test-runner-info` to see what is configured here, `run-tests` to run a file or directory and get parsed failures, and `test-fixtures` to find fixture classes and their defaults.
@endif
@if(skills)
- Activate `magento-unit-test` to write unit tests and `magento-integration-test` for integration tests or first-time setup of the integration database.
@endif
