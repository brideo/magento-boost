---
when: hyva
order: 51
description: Hyvä Themes rules (Alpine.js, Tailwind, ViewModels, compat modules, CSP)
---
# Hyvä Themes
- Hyvä {{ hyva_version }}: Alpine.js v3 plus Tailwind CSS, with no RequireJS, jQuery, Knockout or UI components. Never add `require([...])`, `x-magento-init`, `data-mage-init`, `data-bind` or `$.ajax` to Hyvä templates, because they do not run.
- Never copy Luma templates into a Hyvä theme. Start from the Hyvä default theme's version in `vendor/hyva-themes/magento2-default-theme`.
- Get ViewModels in templates with `$viewModels->require(Vendor\Module\ViewModel\X::class)`. They need no layout argument.
- Icons come from the icon ViewModels (`HeroiconsOutline`, `LucideIcons`), e.g. `$icons->userHtml('w-5 h-5', 20, 20)`. Don't paste raw SVG.
- Register Alpine components as named functions inside `alpine:init`, and follow each inline script with `$hyvaCsp->registerInlineScript()`:

```php
<div x-data="initAcmeToggle"><button type="button" @click="toggle" :aria-expanded="isOpen">…</button></div>
<script>
    function initAcmeToggle() { return { open: false, toggle() { this.open = !this.open; }, isOpen() { return this.open; } }; }
    window.addEventListener('alpine:init', () => Alpine.data('initAcmeToggle', initAcmeToggle), {once: true});
</script>
<?php $hyvaCsp->registerInlineScript() ?>
```

- Use `x-data="name"`, not `x-data="{ open: false }"` or `x-data="name()"`. Inline objects break CSP themes.
- Directives reference properties and methods only. Write `@click="toggle"`, not `@click="open = !open"`. Put negation, ternaries and calls with arguments in methods.
- Pass per-element values with `data-*` attributes and read them with `this.$el.dataset`. Use `:value` with `@input`, not `x-model`.
- Prefix component names with your vendor (`initAcme…`), because names are global.
- Pass server data as JSON in a data attribute: `escapeHtmlAttr(json_encode($data))`. Translate strings in PHP and use `hyva.str('%1 items', n)` for placeholders.
- Read customer data from `@private-content-loaded.window` (`event.detail.data.cart`). After an AJAX change, dispatch `reload-customer-section-data` on `window`.
- Make AJAX calls with `fetch()` and `form_key: hyva.getFormKey()`. Show messages with `window.dispatchMessages([...])`.
- Every handle gets a `hyva_` twin (e.g. `hyva_catalog_product_view`) that loads after it, only on Hyvä themes. In modules that also serve Luma, put Hyvä-only layout changes in `hyva_<handle>.xml`.
- A third-party module is Hyvä-ready only if it ships Hyvä templates or has a compat module. Name a compat module `Hyva_<Vendor><Module>` and register it with `Hyva\CompatModuleFallback\Model\CompatModuleRegistry` in `etc/frontend/di.xml`.
- Tailwind only emits classes it finds in scanned `.phtml` and `.xml` files. Write full class names (`bg-red-500`), not `'bg-' + color`.
- After changing templates or classes, run `npm run build` in `<theme>/web/tailwind` (`npm run watch` while developing). Never edit `web/css/styles.css` by hand.
- Run `{{ magento:hyva:config:generate }}` after installing or enabling a module with Tailwind sources.
@if(hyva>=1.4)
- Tailwind v4: config is CSS-first in `web/tailwind/tailwind-source.css` (`@source`, `@theme`) plus `hyva.config.json` (`tailwind.include`, `tailwind.exclude`, `tokens`). There is no `tailwind.config.js` content list.
- Write `@variant md { … }`, not `@screen md`. Tailwind v4 `@source` skips paths ignored by `.gitignore`.
- Modules register Tailwind sources with `view/frontend/tailwind/module.css`. Exclude modules that still ship Tailwind v3 CSS in `hyva.config.json`.
- Modals use native `<dialog>` with `x-htmldialog`, and sliders use `Hyva_Theme::elements/slider.phtml`.
@else
- Tailwind v3: add parent and module paths to `content` in `web/tailwind/tailwind.config.js`. Modules register with `view/frontend/tailwind/tailwind.config.js`.
@endif
@if(hyva-checkout)
- Hyvä Checkout is Magewire, server-rendered with `hyva_checkout_*` handles. Customise it with layout XML and Magewire components, not Luma checkout mixins, Knockout or GraphQL.
@endif
@if(mcp)
- Use `hyva-compat-coverage` to answer "is this extension Hyvä-ready?", and `frontend-build-info` for the Tailwind version and build commands.
@endif
@if(skills)
- Activate `hyva-theme-development` for Hyvä work in general, `hyva-compat-module` to make an extension Hyvä-compatible, `hyva-alpine` for interactive components, and `hyva-tailwind` when styles are missing or the build fails.
@endif
