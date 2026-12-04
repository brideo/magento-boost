---
name: magento-graphql-endpoint
description: Add or change a Magento 2 / Mage-OS / Adobe Commerce GraphQL query, mutation or field end to end - schema.graphqls, resolver (single or batch), authorization, store scope, cache identity, errors, tests - and verify it in-process. Use when the user asks to expose data over GraphQL, add a query or mutation, add a field to ProductInterface/Cart/Customer, fix a GraphQL resolver or caching, or build a PWA/headless endpoint.
when: graphql
---
# GraphQL query, mutation or field

## 1. Explore first
@if(mcp)
- `graphql-schema` with `action: search` and a `filter` for the concept. Does something similar already exist?
- `graphql-schema` with `action: describe` on the type you will extend (`Query`, `Mutation`, `ProductInterface`, `Cart`, `Customer`). `declared_in` lists every schema.graphqls that declares or extends it.
- `graphql-schema` with `action: resolver` and `field: "Query.<similar>"`. Read that resolver, and copy its validation, auth and store handling.
@else
- `grep -rn "type Query\|extend type Query" vendor/*/module-*-graph-ql/etc/schema.graphqls app/code/*/*/etc/schema.graphqls` and read a similar core resolver.
@endif

## 2. Module
- Create or reuse `Vendor/<Name>GraphQl`. In `etc/module.xml`, add a `<sequence>` with `Magento_GraphQl`, the base module, and any GraphQl module whose types you extend (`Magento_QuoteGraphQl`, `Magento_CustomerGraphQl`, `Magento_CatalogGraphQl`). Mirror them in `composer.json`.
- Business logic stays in the base module's service contracts. The GraphQl module maps args to services and results to arrays.

## 3. Schema (`etc/schema.graphqls`)
```graphql
type Query {
    vendorLoyaltyBalance: LoyaltyBalance
        @resolver(class: "Vendor\\LoyaltyGraphQl\\Model\\Resolver\\Balance")
        @doc(description: "The current customer's loyalty balance.")
        @cache(cacheable: false)
}

type Mutation {
    redeemLoyaltyPoints(input: RedeemLoyaltyPointsInput! @doc(description: "Redemption details.")): RedeemLoyaltyPointsOutput
        @resolver(class: "Vendor\\LoyaltyGraphQl\\Model\\Resolver\\Redeem")
        @doc(description: "Apply loyalty points to a cart.")
}

input RedeemLoyaltyPointsInput @doc(description: "Input for redeemLoyaltyPoints.") {
    cart_id: String! @doc(description: "The masked cart ID.")
    points: Int! @doc(description: "Points to redeem.")
}

type RedeemLoyaltyPointsOutput @doc(description: "Result of redeemLoyaltyPoints.") {
    cart: Cart! @doc(description: "The updated cart.")
}

type LoyaltyBalance @doc(description: "A loyalty balance.") {
    points: Int! @doc(description: "Available points.")
}

extend type Customer {
    loyalty: LoyaltyBalance @resolver(class: "Vendor\\LoyaltyGraphQl\\Model\\Resolver\\CustomerLoyalty") @doc(description: "Loyalty balance.")
}
```
- Every type, field, argument and enum value gets `@doc`. Use snake_case fields, `XInput` inputs and `XOutput` outputs. Prefix new root fields with something project-specific to avoid future core clashes.
- Public data that is the same for every guest: `@cache(cacheIdentity: "...\\Identity")`. Customer, cart or session data: `@cache(cacheable: false)`.

## 4. Resolver
```php
class Redeem implements \Magento\Framework\GraphQl\Query\ResolverInterface
{
    public function __construct(
        private readonly \Magento\QuoteGraphQl\Model\Cart\GetCartForUser $getCartForUser,
        private readonly \Vendor\Loyalty\Api\RedeemInterface $redeem
    ) {
    }

    public function resolve(Field $field, $context, ResolveInfo $info, ?array $value = null, ?array $args = null)
    {
        if (false === $context->getExtensionAttributes()->getIsCustomer()) {
            throw new GraphQlAuthorizationException(__('The current customer isn\'t authorized.'));
        }
        $input = $args['input'] ?? [];
        if (empty($input['cart_id']) || (int) ($input['points'] ?? 0) < 1) {
            throw new GraphQlInputException(__('"cart_id" and a positive "points" value are required.'));
        }
        $storeId = (int) $context->getExtensionAttributes()->getStore()->getId();
        $cart = $this->getCartForUser->execute($input['cart_id'], $context->getUserId(), $storeId);
        try {
            $this->redeem->execute((int) $cart->getId(), (int) $input['points']);
        } catch (\Magento\Framework\Exception\NoSuchEntityException $e) {
            throw new GraphQlNoSuchEntityException(__($e->getMessage()), $e);
        } catch (\Magento\Framework\Exception\LocalizedException $e) {
            throw new GraphQlInputException(__($e->getMessage()), $e);
        }
        return ['cart' => ['model' => $cart]];
    }
}
```
- The return array mirrors the output type. Core `Cart` child resolvers expect `['model' => $quote]`.
- For a field on a list item (products, cart items, orders), implement `Magento\Framework\GraphQl\Query\Resolver\BatchResolverInterface`:
  - `resolve(ContextInterface $context, Field $field, array $requests): BatchResponse`
  - Collect IDs from each `$request->getValue()`, load them in one query, then call `$response->addResponse($request, $data)` for each request.
- Use `$info->getFieldSelection(1)` to skip expensive work for fields that weren't requested.
- Cache identity for cacheable fields: implement `Magento\Framework\GraphQl\Query\Resolver\IdentityInterface::getIdentities(array $resolvedData): array`. It must return the entity's real cache tags (`Product::CACHE_TAG . '_' . $id`, `cat_c_<id>`) so saves purge the cached responses.

## 5. Apply and verify
- New module: `{{ magento:setup:upgrade }}` (ask first). Schema change only: `{{ magento:cache:clean config }}`.
@if(mcp)
- `graphql-schema` with `action: resolver` on your new field. It should show the right class, the `ResolverInterface` kind and the cache settings.
- `run-graphql-query`:
  - as a guest: expect a `graphql-authorization` error for customer-only data;
  - with `customer_email` set to a test customer: expect data;
  - with bad input: expect a `graphql-input` error;
  - with `store_code`: expect store-scoped values;
  - check `cache.fields` for the tags you expect.
- Mutations: `run-graphql-query` with `allow_mutations: true` when boost.json enables `graphql_mutations`. The DB is rolled back, but emails and queues are not, so prefer the unit test.
@else
- `curl -s -X POST https://<store>/graphql -H 'Content-Type: application/json' -H 'Store: default' -d '{"query":"{ vendorLoyaltyBalance { points } }"}'`. Add `-H "Authorization: Bearer <customer token>"` for customer data.
@endif

## 6. Tests
- Unit test the resolver with stubs:
```php
$extension = $this->createConfiguredStub(\Magento\GraphQl\Model\Query\ContextExtensionInterface::class, [
    'getIsCustomer' => true,
    'getStore' => $this->createConfiguredStub(\Magento\Store\Api\Data\StoreInterface::class, ['getId' => 1]),
]);
$context = $this->createConfiguredStub(\Magento\GraphQl\Model\Query\ContextInterface::class, [
    'getExtensionAttributes' => $extension,
    'getUserId' => 5,
]);
```
- API-functional test, when that suite is configured: extend `Magento\TestFramework\TestCase\GraphQlAbstract`, add `#[DataFixture]`, and call `$this->graphQlQuery($query, [], '', ['Authorization' => 'Bearer ' . $token])`. Get the token from `Magento\Integration\Api\CustomerTokenServiceInterface::createCustomerAccessToken($email, 'password')`.
- Run phpcs on the module with `.graphqls` included. The Magento2 GraphQL sniffs check naming.
