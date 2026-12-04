---
name: luma-requirejs-mixin
description: Change the behaviour of a core or third-party JavaScript module on a Luma or Blank storefront without copying it, by writing a RequireJS mixin. Covers function modules (checkout actions), object modules (models), jQuery widgets and UI components. Use when the user wants to change Magento storefront JS such as add-to-cart, checkout, minicart, swatches or validation on a non-Hyvä theme.
when: luma
---
# Luma RequireJS mixin

## 1. Identify the target
1. Find the AMD module id, e.g. `Magento_Checkout/js/action/place-order`, `Magento_Catalog/js/catalog-add-to-cart` or `Magento_Swatches/js/swatch-renderer`.
@if(mcp)
   Run `resolve-view-file type=static file=Magento_Checkout::js/action/place-order.js` to see the file that wins. A theme may override it.
@endif
2. Look for existing mixins and `map` aliases on the target: grep `requirejs-config.js` files for the id. A mixin key must be the real module id, not an alias.
3. Read what the target returns: a function, an object, a widget (`$.mage.x`) or a `Component.extend` constructor.

## 2. Declare it
`view/frontend/requirejs-config.js`:
```js
var config = {
    config: { mixins: { 'Magento_Checkout/js/action/place-order': { 'Acme_Checkout/js/action/place-order-mixin': true } } }
};
```

## 3. Write it by export type
Function (actions):
```js
define(['mage/utils/wrapper'], function (wrapper) {
    'use strict';
    return function (placeOrder) {
        return wrapper.wrap(placeOrder, function (original, paymentData, messageContainer) {
            paymentData.extension_attributes = paymentData.extension_attributes || {};
            paymentData.extension_attributes.acme_note = window.acmeNote || '';
            return original(paymentData, messageContainer);
        });
    };
});
```
Object (models): wrap or add methods on `target`, then `return target;`. Use `wrapper.wrapSuper(target.method, function () { this._super(); })` to keep `_super`.

jQuery widget:
```js
define(['jquery'], function ($) {
    'use strict';
    return function (widget) {
        $.widget('mage.catalogAddToCart', widget, {
            ajaxSubmit: function (form) { /* before */ return this._super(form); }
        });
        return $.mage.catalogAddToCart;
    };
});
```
UI component: `return function (Component) { return Component.extend({ initialize: function () { this._super(); return this; } }); };`

Always return the target, the wrapper or the extended class, and call the original or `_super` unless you mean to replace the behaviour. A missing `return` is the most common bug.

## 4. Deploy and verify
1. In developer mode, delete `pub/static/frontend/<Vendor>/<theme>/*/requirejs-config.js`, `pub/static/_requirejs` and `var/view_preprocessed/pub/static`, then run `{{ magento:cache:clean full_page }}`. In production mode you need a static content deploy. Ask first.
2. In the browser console, `require.s.contexts._.config.config.mixins` must list your mixin. The network tab shows the `-mixin.js` file loading.
@if(browser_logs)
3. Check `browser-logs`: `Script error for "Acme_…"` means a wrong path or module id. `… is not a function` means a missing return.
@endif

## Don't
- Don't copy the original JS into a theme or module unless a mixin cannot work. If you must, use `map`, and tell the user it needs upkeep on upgrades.
- Mixins do nothing on Hyvä or Breeze store views (no RequireJS), so implement those stacks separately.
- Don't put validation only in JS. Enforce it server-side too, e.g. with a plugin on `Magento\Checkout\Api\PaymentInformationManagementInterface`.
