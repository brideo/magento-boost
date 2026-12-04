---
when: always
order: 20
description: PHP style for Magento code
---
# PHP
- Start every PHP file with `declare(strict_types=1);`.
- Always use curly braces for control structures, even single-line bodies.
- Use explicit parameter and return types, typed properties, and `?Type` for nullable values: `public function getBySku(string $sku, ?int $storeId = null): ProductInterface`.
- Use constructor property promotion with `private readonly` for injected dependencies, unless sibling classes in the module don't — then match them. Never pass the ObjectManager in.
- Use PHPDoc for array shapes and generics (`@param array<string, int> $qtyBySku`) and `@throws` for checked exceptions; skip PHPDoc that only repeats the native types.
- Prefer early returns over nested conditionals. Prefer `match` over `switch` for value mapping.
- Throw specific exceptions (`NoSuchEntityException`, `LocalizedException`, `InputException`) with translatable messages: `throw new LocalizedException(__('Cart %1 is not active.', $cartId));`.
- Don't use PHP features newer than the lowest PHP version the project or module supports (check `composer.json` `require.php`).
