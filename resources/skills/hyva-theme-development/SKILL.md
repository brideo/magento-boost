---
name: hyva-theme-development
description: Entry point for any storefront work on a Hyvä theme: templates, ViewModels, Alpine.js components, private content and events, layout with hyva_ handles, Tailwind, Magewire / Hyvä Checkout, child themes and compat modules. It routes to the focused skills and holds the reference details. Use when building or changing anything a shopper sees on a Hyvä store view, or when unsure how something is done "the Hyvä way".
when: hyva
---
# Hyvä theme development

## 0. Orient (always)
@if(mcp)
- Run `frontend-themes` to find which store views use which Hyvä theme. Never edit a theme under `vendor/`.
- Run `frontend-build-info` for the Tailwind major version, the build dir and whether the CSS is stale.
- Run `resolve-view-file` to find the template that currently wins, and copy that one. Use `layout-block` and `layout-handle-files` to see what renders a part of the page.
@else
- Check `app/design/frontend/*/*/theme.xml` for the child theme, and `web/tailwind/package.json` for the Tailwind version.
@endif
- Read the Hyvä default theme's version of a template (`vendor/hyva-themes/magento2-default-theme/<Module>/templates/...`) before you write your own. Copy its patterns.

## 1. Pick the focused skill
| Task | Skill |
|---|---|
| New or changed interactive behaviour (toggle, modal, AJAX form) | `hyva-alpine` |
| Third-party extension broken or unstyled on Hyvä | `hyva-compat-module` |
| Classes missing after a change, build errors, include/exclude modules | `hyva-tailwind` |
| New theme / theme under vendor | `magento-create-child-theme` |

Hyvä publishes official agent skills in `hyva-themes/hyva-ai-tools` (`hyva-child-theme`, `hyva-alpine-component`, `hyva-create-module`, `hyva-ui-component`, `hyva-cms-component`, `hyva-compile-tailwind-css`, `hyva-tailwind-include-exclude`, `hyva-register-module-tailwind`, `hyva-playwright-test`). When one of them is installed in this project, prefer it for that task. It tracks Hyvä releases. Hyvä's docs index for LLMs is https://docs.hyva.io/llms.txt.

## 2. Templates and ViewModels
```php
<?php
declare(strict_types=1);

use Hyva\Theme\Model\ViewModelRegistry;
use Hyva\Theme\ViewModel\HeroiconsOutline;
use Magento\Framework\Escaper;
use Magento\Framework\View\Element\Template;

/** @var Template $block */
/** @var Escaper $escaper */
/** @var ViewModelRegistry $viewModels */
/** @var \Hyva\Theme\ViewModel\HyvaCsp $hyvaCsp */

$icons = $viewModels->require(HeroiconsOutline::class);
$faq = $viewModels->require(\Acme\Faq\ViewModel\FaqList::class);
?>
```
- Useful core ViewModels: `StoreConfig` (`getStoreConfig($path)`), `HeroiconsOutline` / `HeroiconsSolid` / `LucideIcons` (`<name>Html($classes, $w, $h, $attrs)`, `renderHtml('name', …)`), `SvgIcons` (the theme's `web/svg/*.svg`), `ProductPage`, `Navigation`, `Currency`, `Customer\LoginButton`.
- Your ViewModels implement `Magento\Framework\View\Element\Block\ArgumentInterface` and use constructor injection.
- Reuse the default theme's CSS component classes (`btn`, `btn-primary`, `form-input`, `card`, `container`) before you invent new ones.

## 3. Layout
- Each handle has a `hyva_<handle>` twin that loads after it, only on Hyvä store views. In a module that serves both Luma and Hyvä, Hyvä-only changes (template swaps, removing RequireJS blocks) go in `view/frontend/layout/hyva_<handle>.xml`. In a Hyvä-only child theme, plain handle files are fine.
- The base layout reset (`hyva-themes/magento2-base-layout-reset`) removes most Luma blocks. A "missing" block is usually removed there.
@if(mcp)
  Confirm with `layout-handle-files handle=default block=<name>`.
@endif

## 4. Client-side state, events and helpers
- Private data: `@private-content-loaded.window="receive"`, then read `event.detail.data.<section>`. Never render it server-side on cacheable pages.
- Refresh it after AJAX: `window.dispatchEvent(new CustomEvent('reload-customer-section-data'))`.
@if(mcp)
  Use `customer-data-sections` to see which actions invalidate which section.
@endif
- Messages: `window.dispatchMessages([{type: 'success', text: '…'}], 5000)`.
- Helpers: `hyva.getFormKey()`, `hyva.getCookie()` / `setCookie()`, `hyva.formatPrice()`, `hyva.str()`, `hyva.replaceDomElement()`, `hyva.trapFocus()`, `hyva.createBooleanObject()`, `hyva.getBrowserStorage()`.
- Talk between components with `$dispatch('acme-event', detail)` and `@acme-event.window`. Use the default theme's events (`toggle-cart`, `toggle-authentication`, `search-open`) rather than reaching into another component's DOM.

## 5. CSP
- On `Hyva/default-csp` (or any shop with an enforced CSP), every inline script needs `$hyvaCsp->registerInlineScript()` right after `</script>`, and Alpine must use the CSP build rules described in `hyva-alpine`. Write it this way on every Hyvä theme. It costs nothing and keeps a later CSP migration trivial.
@if(mcp)
- Use `csp-policies` to check hosts before loading third-party scripts.
@endif

## 6. Magewire and checkout
- Magewire is a Livewire port. A component class extending `Magewirephp\Magewire\Component` is bound to a block with `<argument name="magewire" xsi:type="object">Vendor\Module\Magewire\Form</argument>`. Public properties sync with `wire:model`, and public methods are actions (`wire:click="save"`, `wire:submit.prevent="save"`). Treat public properties as user input: validate and authorise in every action.
- Hyvä Checkout is Magewire plus the `hyva_checkout_*` layout handles. Customise its steps and components with layout XML and Magewire components, never with Luma checkout mixins or Knockout.
- Other checkouts: the Luma checkout fallback (`hyva-themes/magento2-luma-checkout`) renders checkout with a Luma theme, so Luma rules apply there. The legacy React checkout is GraphQL-based. Check which one is installed before you change checkout.

## 7. Finish
1. Build CSS (`hyva-tailwind`) when you changed classes or templates.
2. Run `{{ magento:cache:clean layout block_html full_page }}`.
@if(browser_logs)
3. Reload the page, then check `browser-logs`. `Alpine Expression Error`, `require is not defined` and CSP violations all show up there.
@endif
