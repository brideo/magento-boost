---
name: hyva-alpine
description: Build or change an interactive storefront component on a Hyvä theme with Alpine.js v3 in a .phtml template. It uses CSP-safe registration (Alpine.data inside alpine:init plus $hyvaCsp->registerInlineScript()), passes server data through data attributes, reacts to private-content-loaded, and makes AJAX calls with fetch and the form key. Use when adding toggles, modals, tabs, sliders, AJAX forms or any other JavaScript behaviour on a Hyvä store view.
when: hyva
---
# Hyvä Alpine component

If Hyvä's official `hyva-alpine-component` skill (from `hyva-themes/hyva-ai-tools`) is installed, follow it. It tracks the current Hyvä release. This skill is the Boost fallback.

## Steps
1. Find or create the host template. Put data access in a ViewModel, loaded with `$viewModels->require()`.
@if(mcp)
   Use `layout-block` / `resolve-view-file` to find the template that renders the area.
@endif
2. Write the markup, then the constructor function, then `Alpine.data()` inside `alpine:init`, then `$hyvaCsp->registerInlineScript()`.
3. Run the CSS build if you used new Tailwind classes (`hyva-tailwind`), and clean `block_html full_page`.
@if(browser_logs)
4. Reload the page and check `browser-logs`.
@endif

## Template
```php
<?php
declare(strict_types=1);
/** @var \Magento\Framework\View\Element\Template $block */
/** @var \Magento\Framework\Escaper $escaper */
/** @var \Hyva\Theme\Model\ViewModelRegistry $viewModels */
/** @var \Hyva\Theme\ViewModel\HyvaCsp $hyvaCsp */
$stock = $viewModels->require(\Acme\Stock\ViewModel\StockNotice::class);
$config = ['sku' => $stock->getSku(), 'url' => $block->getUrl('acme_stock/notify/subscribe')];
?>
<div x-data="initAcmeStockNotify"
     data-config="<?= $escaper->escapeHtmlAttr(json_encode($config)) ?>"
     @private-content-loaded.window="onPrivateContent">
    <form x-show="canSubscribe" @submit.prevent="submit" class="flex gap-2">
        <input type="email" class="form-input" required :value="email" @input="setEmail"
               aria-label="<?= $escaper->escapeHtmlAttr(__('Email')) ?>">
        <button type="submit" class="btn btn-primary" :disabled="isBusy"><?= $escaper->escapeHtml(__('Notify me')) ?></button>
    </form>
    <p x-show="isDone" x-cloak><?= $escaper->escapeHtml(__('You will be notified.')) ?></p>
</div>
<script>
    function initAcmeStockNotify() {
        return {
            config: {}, email: '', busy: false, done: false, loggedIn: false,
            init() { this.config = JSON.parse(this.$el.dataset.config || '{}'); },
            onPrivateContent(event) { this.loggedIn = !!event.detail.data?.customer?.firstname; },
            canSubscribe() { return this.loggedIn && !this.done; },
            isBusy() { return this.busy; },
            isDone() { return this.done; },
            setEmail(event) { this.email = event.target.value; },
            async submit() {
                this.busy = true;
                const body = new URLSearchParams({sku: this.config.sku, email: this.email, form_key: hyva.getFormKey()});
                try {
                    const res = await fetch(this.config.url, {method: 'POST', body, headers: {'X-Requested-With': 'XMLHttpRequest'}});
                    if (!res.ok) throw new Error(res.statusText);
                    this.done = true;
                    window.dispatchEvent(new CustomEvent('reload-customer-section-data'));
                } catch (e) {
                    window.dispatchMessages && window.dispatchMessages([{type: 'error', text: '<?= $escaper->escapeJs(__('Something went wrong.')) ?>'}], 5000);
                } finally {
                    this.busy = false;
                }
            },
        };
    }
    window.addEventListener('alpine:init', () => Alpine.data('initAcmeStockNotify', initAcmeStockNotify), {once: true});
</script>
<?php $hyvaCsp->registerInlineScript() ?>
```

## CSP rules (mandatory on Hyva/default-csp, use them everywhere)
- `x-data="registeredName"`, with no `()` and no object literal. Names are global, so prefix them with your vendor.
- Directives hold references only: `@click="toggle"`, `x-show="isOpen"`, `:disabled="isBusy"`. Function-valued properties are called automatically. Negation, comparisons, assignments and calls with arguments belong in methods.
- Pass per-item values with `data-*` attributes and read them from `this.$el.dataset` (the element with the directive) or `event.currentTarget.dataset`.
- No `x-model`. Use `:value` plus `@input`. `x-for` iterates over precomputed arrays.
- `$hyvaCsp->registerInlineScript()` goes immediately after `</script>`, with nothing in between.

## Other rules
- Escape PHP values in JS with `escapeJs`, and in attributes with `escapeHtmlAttr(json_encode(...))`. Translate strings in PHP. Use `hyva.str('%1 items', n)` for placeholders.
- Hide initially invisible elements with `x-cloak`. Use `x-show` / `<template x-if>`, not manual DOM manipulation.
- No jQuery, RequireJS or extra libraries unless the user asks. Load a needed library with a dynamic same-origin `<script>` and whitelist external hosts in `etc/csp_whitelist.xml`.
- Never render customer data server-side on cacheable pages. Use `private-content-loaded`.
