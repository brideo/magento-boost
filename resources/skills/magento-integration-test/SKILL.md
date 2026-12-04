---
name: magento-integration-test
description: Write and run a Magento 2 / Mage-OS / Adobe Commerce PHPUnit integration test with DataFixture attributes (or legacy annotations), including first-time setup of the integration database and sandbox, TESTS_CLEANUP and troubleshooting. Use when the user asks for an integration test, wants to test a repository, plugin, observer, collection, di.xml wiring or data patch against a real database, or integration tests fail to bootstrap.
when: package:phpunit/phpunit
---
# Magento integration tests

## 1. Check the environment
@if(mcp)
- Call `test-runner-info`. Read `integration.configured`, `db_reachable`, `search_reachable`, `TESTS_CLEANUP` and `sandboxes`.
@else
- Check `dev/tests/integration/etc/install-config-mysql.php` exists and `dev/tests/integration/tmp/sandbox-*` for an existing install.
@endif
- If there is no `install-config-mysql.php`, stop and ask the user. **Do not invent credentials.** It needs:
  - a copy of `install-config-mysql.php.dist`;
  - a **dedicated, empty** database such as `magento_integration_tests`. It must never be the database in `app/etc/env.php`, because the bootstrap runs `setup:install` into it;
  - the same search engine host and port as the store ({{ search_engine }});
  - the `amqp-*` keys removed if RabbitMQ is not running.
  Offer to write the file once they give you the DB name, user and password. Creating the database is their call.
@if(env:warden || env:ddev || env:docker-magento || env:lando)
- In {{ environment }}, use the container hostnames for db-host and the search host, as in `app/etc/env.php`, not `localhost`.
@endif

## 2. Reuse fixtures
@if(mcp)
- `test-fixtures` with `search` (`product`, `cart`, `customer`, `category`, `order`) lists fixture classes and their default data.
@endif
- Common fixtures:
  - `Magento\Catalog\Test\Fixture\Product`, `Category`
  - `Magento\Customer\Test\Fixture\Customer` (password `password`)
  - `Magento\Quote\Test\Fixture\GuestCart`, `CustomerCart`, `AddProductToCart`
  - `Magento\Checkout\Test\Fixture\*`, `Magento\Sales\Test\Fixture\*`
- Own entity: create `Vendor/Module/Test/Fixture/Thing.php` implementing `Magento\TestFramework\Fixture\RevertibleDataFixtureInterface`. `apply(array $data = []): ?DataObject` saves through the repository; `revert(DataObject $data): void` deletes.

## 3. Write the test
Path: `app/code/<Vendor>/<Module>/Test/Integration/<sub-path>Test.php`.
@if(magento>=2.4.7)
```php
<?php
declare(strict_types=1);

namespace Vendor\Module\Test\Integration\Model;

use Magento\Catalog\Test\Fixture\Product as ProductFixture;
use Magento\Customer\Test\Fixture\Customer as CustomerFixture;
use Magento\Quote\Test\Fixture\AddProductToCart;
use Magento\Quote\Test\Fixture\CustomerCart;
use Magento\TestFramework\Fixture\AppArea;
use Magento\TestFramework\Fixture\Config;
use Magento\TestFramework\Fixture\DataFixture;
use Magento\TestFramework\Fixture\DataFixtureStorageManager;
use Magento\TestFramework\Fixture\DbIsolation;
use Magento\TestFramework\Helper\Bootstrap;
use PHPUnit\Framework\TestCase;
use Vendor\Module\Model\CartFee;

#[AppArea('frontend')]
#[DbIsolation(true)]
class CartFeeTest extends TestCase
{
    #[Config('vendor_module/general/enabled', 1, 'store', 'default')]
    #[DataFixture(ProductFixture::class, ['price' => 20], as: 'product')]
    #[DataFixture(CustomerFixture::class, as: 'customer')]
    #[DataFixture(CustomerCart::class, ['customer_id' => '$customer.id$'], as: 'cart')]
    #[DataFixture(AddProductToCart::class, ['cart_id' => '$cart.id$', 'product_id' => '$product.id$', 'qty' => 2])]
    public function testAddsFeeWhenEnabled(): void
    {
        $cart = DataFixtureStorageManager::getStorage()->get('cart');
        $fee = Bootstrap::getObjectManager()->get(CartFee::class);

        self::assertSame(2.0, $fee->calculate((int) $cart->getId()));
    }
}
```
- Attributes live in `Magento\TestFramework\Fixture\*`:
  - `DataFixture(type, data, as, scope, count)` and `DataFixtureBeforeTransaction`
  - `Config(path, value, scopeType, scopeValue)`
  - `AppArea('frontend'|'adminhtml'|'graphql'|'webapi_rest'|'crontab')`
  - `DbIsolation(bool)` and `AppIsolation(bool)` (slow; only when global state changes)
  - `Cache(type, bool)`, `IndexerDimensionMode`, `ComponentsDir`
@else
- Use docblock annotations on the test method:
  - `@magentoAppArea frontend`
  - `@magentoDbIsolation enabled`
  - `@magentoConfigFixture default_store vendor_module/general/enabled 1`
  - `@magentoDataFixture Magento/Catalog/_files/product_simple.php`, or a module fixture class where available
@endif
- Get services with `Bootstrap::getObjectManager()->get(Interface::class)`, or `->create()` for a fresh instance.
- Match `AppArea` to where the code runs: plugins on admin controllers use `adminhtml`, resolvers `graphql`, REST plugins `webapi_rest`.
- Never hard-code IDs or SKUs. Chain fixtures with `'$alias.field$'` and read them from fixture storage.
- Controllers: extend `Magento\TestFramework\TestCase\AbstractController` (`$this->dispatch('route/path')`), or `AbstractBackendController` for admin.

## 4. Run
- The first run installs Magento into `dev/tests/integration/tmp/sandbox-*`, which takes **10–30 minutes**. Tell the user before you start.
@if(mcp)
- `run-tests` with `suite: integration`, `confirm_integration: true`, `path: <file>` and `timeout: 2400` on the first run.
@endif
- Command: `cd dev/tests/integration && {{ php:-d memory_limit=-1 ../../../vendor/bin/phpunit -c phpunit.xml.dist ../../../app/code/Vendor/Module/Test/Integration/Model/CartFeeTest.php }}`
- Faster reruns: copy `phpunit.xml.dist` to `phpunit.xml` and set `<const name="TESTS_CLEANUP" value="disabled"/>`. Enable it again for one run after any change to `db_schema.xml`, data patches, `module.xml`, `di.xml`, plugins or `config.xml` defaults.
- Never run the whole integration suite; it takes hours.

## 5. Troubleshooting
- Install errors ("Could not connect", "No alive nodes", "default website"): the DB or search host in `install-config-mysql.php` is wrong or down.
- "Table doesn't exist" or a missing module or class after adding code: the sandbox is stale. Run once with `TESTS_CLEANUP=enabled`.
- Editing `install-config-mysql.php` creates a new sandbox, because its hash is part of the sandbox directory name.
- Data leaking between tests means `DbIsolation` is missing or a fixture is not revertible.
