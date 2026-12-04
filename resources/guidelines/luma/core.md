---
when: luma
order: 51
description: Luma/Blank frontend rules (RequireJS, mixins, UI components, LESS, CSP, static content)
---
# Luma / Blank frontend
- All storefront JS is an AMD module loaded by RequireJS. Declare dependencies with `define([...])`. Never use global `jQuery`, and never add `<script src>` for libraries.
- Change core or third-party JS with a RequireJS mixin (`config.mixins` in `requirejs-config.js`). Don't copy the file, and don't use a `map` override unless a mixin cannot do the job.
- A mixin must `return` the wrapped function, the extended widget (`$.widget('mage.x', widget, {...})`) or `Component.extend({...})`, and should call `this._super()` / the original.
- Initialise components with `data-mage-init` or `<script type="text/x-magento-init">` JSON (CSP-safe), not inline JS.
- Render unavoidable inline JS with `$secureRenderer->renderTag('script', [], $js, false)` and event handlers with `renderEventListenerAsTag()`. Inline `<script>` and `onclick=` break under an enforced CSP.
- Configure UI components (checkout, minicart) through `jsLayout` in layout XML or a `LayoutProcessor` plugin. Never fork `checkout_index_index.xml` trees or Knockout templates wholesale.
- Override a Knockout template from the theme at `<theme>/<Module>/web/template/<path>.html`.
- Read private data with `Magento_Customer/js/customer-data` (`customerData.get('cart')` is an observable). Reload with `customerData.reload(['cart'], true)`.
- Translate JS with `mage/translate` (`$t('Text')`) and Knockout with `i18n: 'Text'`. The strings still go in `i18n/*.csv`.
- Add theme-wide styles in `web/css/source/_extend.less`, which extends the parent. `_theme.less` and `_module.less` replace the parent's file, so copy the parent's file first.
- Per-module theme styles go in `<theme>/<Module>/web/css/source/_extend.less`.
- Use UI library mixins and variables (`.lib-css()`, `@screen__m`, `.media-width()`), not hard-coded media queries. Never edit `styles-m.less` / `styles-l.less`.
- After JS, LESS or `requirejs-config.js` changes in developer mode, delete stale copies: `pub/static/frontend/<Vendor>/<theme>`, `var/view_preprocessed/pub/static/frontend/<Vendor>/<theme>` and `pub/static/_requirejs`.
- In production mode, frontend changes need `{{ magento:setup:static-content:deploy -f --theme <Vendor>/<theme> }}`. Ask the user before deploying static content or removing `pub/static`.
- Luma needs `unsafe-eval` in `script-src` for Knockout. Don't try to remove it.
@if(mcp)
- Use `resolve-view-file type=static` to find which JS or LESS file wins, `layout-block` for a block's `jsLayout` and template, and `frontend-build-info` for LESS, grunt and static-content commands.
@endif
@if(skills)
- Activate `luma-frontend-development` for Luma work in general, and `luma-requirejs-mixin` to change existing storefront JavaScript.
@endif
