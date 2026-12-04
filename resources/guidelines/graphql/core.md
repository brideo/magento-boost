---
when: graphql && file:app/code/*/*/etc/schema.graphqls
order: 60
description: Magento GraphQL schema and resolver conventions
---
# GraphQL
- Put GraphQL in a separate `Vendor_<Name>GraphQl` module. Its `module.xml` sequence lists `Magento_GraphQl` and the base module. Resolvers call the base module's service contracts; business logic does not live in resolvers.
- Declare the schema in `etc/schema.graphqls`. Add fields to core types with `extend type Query`, `extend type ProductInterface` and so on. Never copy or edit core schema files.
- Naming: snake_case fields, camelCase queries and mutations, `XInput` inputs, `XOutput` mutation results. A mutation takes one `input:` argument and returns an object.
- Give every type, field, argument and enum value `@doc(description: "...")`. Deprecate with `@deprecated(reason: "...")`; never remove a field.
- Bind resolvers with `@resolver(class: "Vendor\\NameGraphQl\\Model\\Resolver\\Foo")`, with doubled backslashes.
- Resolvers implement `Magento\Framework\GraphQl\Query\ResolverInterface::resolve(Field $field, $context, ResolveInfo $info, ?array $value = null, ?array $args = null)` and return arrays shaped like the schema type. Pass models to child resolvers under `'model'`.
- For fields resolved once per list item, implement `BatchResolverInterface` or use a deferred `ValueFactory` value. A repository call per item is an N+1.
- Read the customer and store from the context, never the session or StoreManager:
```php
if (false === $context->getExtensionAttributes()->getIsCustomer()) {
    throw new GraphQlAuthorizationException(__('The current customer isn\'t authorized.'));
}
$storeId = (int) $context->getExtensionAttributes()->getStore()->getId();
```
- Validate args beyond their schema types (ranges, formats, ownership). Throw `GraphQlInputException` for bad input, `GraphQlNoSuchEntityException` for missing entities and `GraphQlAuthorizationException` for access. Wrap service exceptions instead of letting a generic `\Exception` become "Internal server error".
- Check ownership of every ID in args. For carts use `Magento\QuoteGraphQl\Model\Cart\GetCartForUser::execute($maskedId, $context->getUserId(), $storeId)`.
- Expose IDs as `uid: ID!` via `Magento\Framework\GraphQl\Query\Uid`, not raw entity IDs. Carts use masked IDs.
- Caching:
  - Public query fields declare `@cache(cacheIdentity: "...Identity")`, where the identity implements `IdentityInterface::getIdentities()` and returns the same cache tags the entity model cleans.
  - Customer, cart or other per-user data declares `@cache(cacheable: false)`.
  - Mutations are never cached.
- After schema changes, run `{{ magento:cache:clean config }}`; the merged schema is cached in the config cache.
@if(mcp)
- Use `graphql-schema` to inspect types, resolvers, cache identities and the files that extend a type before you edit. Use `run-graphql-query` (with `customer_email` / `store_code`) to verify changes instead of curl.
@endif
@if(skills)
- Activate `magento-graphql-endpoint` when adding or changing a query, mutation or field.
@endif
