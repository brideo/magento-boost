---
name: luma-frontend-development
description: Entry point for storefront work on Luma, Blank or a child of them: layout XML, templates, RequireJS modules and mixins, jQuery widgets, KnockoutJS UI components and jsLayout, customer-data, LESS, CSP and static content deploy. Routes to focused skills and holds the reference details. Use when building or changing anything a shopper sees on a Luma-based store view (including the Hyvä Luma checkout fallback).
when: luma
---
# Luma frontend development

## 0. Orient
@if(mcp)
- Run `frontend-themes` to find the active theme per store view. If it is `Magento/luma` or `Magento/blank` under `vendor/`, create a child theme first (`magento-create-child-theme`).
- Run `resolve-view-file` (template or static) to find the file that wins, and `layout-block` / `layout-merged` for structure and `jsLayout`.
@endif

## 1. Pick the focused skill
| Task | Skill |
|---|---|
| Change behaviour of an existing JS module, widget or UI component | `luma-requirejs-mixin` |
| New theme / editing vendor theme | `magento-create-child-theme` |

## 2. JavaScript
- Declare aliases and mixins in `view/frontend/requirejs-config.js` (module) or `<theme>/requirejs-config.js`, using `map: {'*': {alias: 'Vendor_Module/js/file'}}` and `config: {mixins: {...}}`.
- Widget pattern: `define(['jquery', 'jquery-ui-modules/widget'], function ($) { $.widget('acme.faq', {options: {}, _create() {}}); return $.acme.faq; });`.
- Initialise from templates with JSON only, which is CSP-safe:
```php
<div data-mage-init='<?= $escaper->escapeHtmlAttr(json_encode(['Acme_Faq/js/faq' => ['openFirst' => true]])) ?>'></div>
<script type="text/x-magento-init">{"*": {"Acme_Faq/js/init": <?= /* @noEscape */ json_encode($block->getJsConfig()) ?>}}</script>
```
- URLs: `mage/url` → `url.build('acme/faq/list')`. Translations: `mage/translate` → `$t('Text')`. Form key: `$.mage.cookies.get('form_key')`.

## 3. UI components and Knockout
- A component is `Component.extend({defaults: {template: 'Acme_Faq/summary'}, initialize() { this._super(); return this; }})` with a Knockout template in `web/template/summary.html`.
- Wire components with `imports` / `exports` / `links` / `listens` in `defaults`. Avoid polling `registry.get()`.
- Checkout and minicart are configured through `jsLayout`. Patch them in layout XML (`checkout_index_index.xml`), or with a plugin on `Magento\Checkout\Block\Checkout\LayoutProcessor::process`. Change step JS with mixins on `Magento_Checkout/js/model/*` and `js/action/*`.

## 4. Private content
- `customerData.get('cart')` returns an observable. Reload with `customerData.reload(['cart'], true)`.
- A new section needs a `SectionSourceInterface` class registered in `etc/frontend/di.xml` (`sectionSourceMap` on `Magento\Customer\CustomerData\SectionPoolInterface`) and its invalidating actions in `etc/frontend/sections.xml`.
@if(mcp)
  Check the result with `customer-data-sections`.
@endif

## 5. Styles (LESS)
- `<theme>/web/css/source/_extend.less` extends the parent. `_theme.less` replaces the parent's variables file, so copy it first.
- Module styles: `<theme>/<Module>/web/css/source/_extend.less` extends, `_module.less` replaces. In your own module use `view/frontend/web/css/source/_module.less`.
- Breakpoints: `.media-width(@extremum, @break) when (@extremum = 'min') and (@break = @screen__m) { … }`. Use library mixins such as `.lib-button()` and `.lib-css()`.
- Fast iteration: `{{ magento:dev:source-theme:deploy --theme <Vendor/theme> --locale en_US css/styles-m css/styles-l }}`, then `grunt watch`. This needs `Gruntfile.js` and `package.json` copied from their `.sample` files, and the theme in `dev/tools/grunt/configs/local-themes.js`.
@if(mcp)
  `frontend-build-info` shows the current state.
@endif

## 6. CSP
- Render inline JS with `$secureRenderer->renderTag('script', [], $js, false)`, `renderEventListenerAsTag('onclick', $js, '#id')` and `renderStyleAsTag($css, '#id')`.
- Add external hosts to `etc/csp_whitelist.xml` (`<policy id="script-src"><values><value id="acme" type="host">https://cdn.acme.com</value></values></policy>`).
@if(mcp)
  Verify with `csp-policies host=acme`.
@endif

## 7. Caches and static files
- After layout or template changes: `{{ magento:cache:clean layout block_html full_page }}`.
- After JS, LESS or requirejs-config changes in developer mode: delete `pub/static/frontend/<Vendor>/<theme>`, `var/view_preprocessed/pub/static/frontend/<Vendor>/<theme>` and `pub/static/_requirejs`.
- In production mode: `{{ magento:setup:static-content:deploy -f en_US --theme <Vendor/theme> }}`. Ask first.
- To find which template renders something: `{{ magento:dev:template-hints:enable }}`. Disable it afterwards, and tell the user you changed config.
@if(browser_logs)
- Reload the page, then check `browser-logs`. `Script error for "Vendor_Module/js/x"` means a wrong path. `x is not a function` usually means a mixin that does not `return`.
@endif
