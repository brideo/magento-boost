---
name: magento-unit-test
description: Write and run PHPUnit unit tests for Magento 2 / Mage-OS / Adobe Commerce classes (models, services, plugins, observers, resolvers, controllers) with mocked interfaces, PHPUnit 10-12 attributes and stubs. Use when the user asks for unit tests, test coverage for a class, a failing unit test fixed, or "add tests" to a module.
when: package:phpunit/phpunit
---
# Magento unit tests

## 1. Where and what
- The file goes in `app/code/<Vendor>/<Module>/Test/Unit/<same sub-path as the class>Test.php`, with namespace `<Vendor>\<Module>\Test\Unit\...`. Look at sibling tests in the module first and follow their style.
- One test class per production class. Test public behaviour, not private methods.
- If the class needs real DI, DB, config or layout to be meaningful (a repository, collection, plugin wiring or data patch), write an integration test instead.
@if(skills)
  Activate `magento-integration-test` for that.
@endif

## 2. Skeleton
```php
<?php
declare(strict_types=1);

namespace Vendor\Module\Test\Unit\Model;

use Magento\Catalog\Api\Data\ProductInterface;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Framework\Exception\NoSuchEntityException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Vendor\Module\Model\StockNotifier;

#[CoversClass(StockNotifier::class)]
class StockNotifierTest extends TestCase
{
    private ProductRepositoryInterface&MockObject $productRepository;
    private StockNotifier $subject;

    protected function setUp(): void
    {
        $this->productRepository = $this->createMock(ProductRepositoryInterface::class);
        $this->subject = new StockNotifier($this->productRepository, $this->createStub(LoggerInterface::class));
    }

    public function testNotifiesWhenOutOfStock(): void
    {
        $product = $this->createConfiguredStub(ProductInterface::class, ['getSku' => 'SKU1']);
        $this->productRepository->expects($this->once())->method('get')->with('SKU1')->willReturn($product);

        self::assertTrue($this->subject->notify('SKU1'));
    }

    public function testReturnsFalseForUnknownSku(): void
    {
        $this->productRepository->method('get')->willThrowException(new NoSuchEntityException(__('nope')));

        self::assertFalse($this->subject->notify('MISSING'));
    }

    #[DataProvider('thresholds')]
    public function testThreshold(float $qty, bool $expected): void
    {
        self::assertSame($expected, $this->subject->isLow($qty));
    }

    public static function thresholds(): array
    {
        return ['empty' => [0.0, true], 'plenty' => [50.0, false]];
    }
}
```

## 3. Rules
- Build the class under test with `new` and explicit doubles. Never use `ObjectManager::getInstance()` or the integration Bootstrap in unit tests. Use the legacy `Magento\Framework\TestFramework\Unit\Helper\ObjectManager` only when sibling tests already do.
- Mock **interfaces** (`*RepositoryInterface`, `ScopeConfigInterface`, `SerializerInterface`) rather than concrete classes.
- Generated `*Factory` classes can be mocked by name (`createMock(ProductFactory::class)`) because developer mode generates them on autoload. If generation fails, use `getMockBuilder(X::class)->disableOriginalConstructor()->onlyMethods(['create'])->getMock()`.
@if(package:phpunit/phpunit>=10)
- Put metadata in attributes: `#[DataProvider]`, `#[CoversClass]`, `#[Test]`, `#[Group]`. Docblock annotations are ignored. Providers are `public static`.
@endif
@if(package:phpunit/phpunit>=12)
- Use `createStub()`/`createConfiguredStub()` for doubles without `expects()`. A `createMock()` without expectations triggers a PHPUnit notice.
- `withConsecutive()` no longer exists. Use `willReturnOnConsecutiveCalls()`, or `willReturnCallback()` with a counter or `match`.
- `addMethods()` is removed. For magic `DataObject` getters, use a real `DataObject`/model instance with `setData()`, or mock the data interface.
@endif
- Plugins: call `afterX($subjectStub, $result, ...$args)` / `aroundX($subjectStub, $proceed, ...)` directly, with `$proceed = fn (...$a) => $expected`.
- Observers: build `new \Magento\Framework\Event\Observer(['event' => new \Magento\Framework\Event(['order' => $order])])`.
- GraphQL resolvers: stub `Magento\GraphQl\Model\Query\ContextInterface` and its `ContextExtensionInterface` (`getIsCustomer`, `getStore`) and `ResolveInfo`, and pass a `Field` stub.
- Assert outcomes (return values, calls to collaborators that are the point of the method). Don't assert every internal call.

## 4. Run
@if(mcp)
- `run-tests` with `path` = the test file (or the module's `Test/Unit` dir) and optional `filter`. It returns failures with `file:line` and the PHPUnit notices.
@endif
- Command: `{{ bin:phpunit -c dev/tests/unit/phpunit.xml.dist --no-extensions app/code/Vendor/Module/Test/Unit }}`. Add `--filter testNotifiesWhenOutOfStock` for one test. `--no-extensions` (or running from `dev/tests/unit`) avoids the Allure bootstrap failure.
- Fix all failures and notices you introduced. Never weaken an assertion just to pass; if the production code is wrong, say so.
