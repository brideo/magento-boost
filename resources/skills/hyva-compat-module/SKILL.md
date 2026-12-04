---
name: hyva-compat-module
description: Make a third-party Magento extension work on a Hyvä storefront by building a Hyvä compatibility module (Hyva_<Vendor><Module>). It registers the module with CompatModuleFallback, rewrites Luma templates to Alpine and Tailwind, removes RequireJS and Knockout output, and registers Tailwind sources. Use when an extension renders broken or unstyled on Hyvä, when asked whether a module is Hyvä-ready, or when asked to make a module Hyvä compatible.
when: hyva
---
# Hyvä compatibility module

## 1. Assess
@if(mcp)
1. Run `hyva-compat-coverage` (all modules), then `hyva-compat-coverage module=<Vendor_Module>`. The second call lists the templates that use Luma-only JS and gives a suggested compat module name.
2. Run `layout-handle-files handle=<handle>` for each handle the module touches, to list the blocks it adds.
@else
1. List the module's `view/frontend/layout`, `templates`, `requirejs-config.js`, `web/js` and `web/template` (Knockout), and grep the templates for `x-magento-init|data-mage-init|require(|data-bind`.
@endif
3. Look for an existing compat module first: Packagist (`*hyva*`, `*-hyva-compat`), the vendor, or https://gitlab.hyva.io/hyva-public/module-tracker. Prefer an existing one and tell the user.
4. Decide per touchpoint: **remove** it (no Hyvä output needed), **rewrite the template**, **rewrite the JS as Alpine**, or **keep** it (plain HTML that only needs Tailwind classes).

## 2. Scaffold (`app/code/Hyva/<VendorModule>`, or the user's vendor namespace)
`registration.php` registers `Hyva_AmastyFaq`. `etc/module.xml` sequences `Hyva_Theme`, `Hyva_CompatModuleFallback` and the original module. `composer.json` requires `hyva-themes/magento2-compat-module-fallback` and the original package.

`etc/frontend/di.xml`:
```xml
<type name="Hyva\CompatModuleFallback\Model\CompatModuleRegistry">
    <arguments>
        <argument name="compatModules" xsi:type="array">
            <item name="hyva_amasty_faq" xsi:type="array">
                <item name="original_module" xsi:type="string">Amasty_Faq</item>
                <item name="compat_module" xsi:type="string">Hyva_AmastyFaq</item>
            </item>
        </argument>
    </arguments>
</type>
```

## 3. Templates
- `view/frontend/templates/<same path>.phtml` in the compat module overrides `Amasty_Faq::<same path>.phtml` automatically, on Hyvä themes only. No layout change is needed.
@if(mcp)
  Check with `resolve-view-file file=Amasty_Faq::<path> theme=<hyva theme>`. The compat dir must be the resolved file.
@endif
- Rewrite each template:
  - Delete `x-magento-init`, `data-mage-init`, `require([...])`, `data-bind` and `text/x-magento-template`.
  - Rebuild the behaviour as an Alpine component following the `hyva-alpine` skill.
  - Replace Luma classes with Tailwind and the Hyvä component classes.
  - Replace `$.ajax` / `mage/storage` with `fetch` + `hyva.getFormKey()`.
  - Replace `customerData.get()` with `@private-content-loaded.window`.
- Keep using the original block class. Add ViewModels inside the compat module. Never edit the original module.

## 4. Layout
Put Hyvä-only layout in `view/frontend/layout/hyva_<handle>.xml` inside the compat module. Remove blocks that only inject Luma JS (`<referenceBlock name="amasty.faq.js" remove="true"/>`), and remove Luma CSS and JS head assets (`<head><remove src="Amasty_Faq::js/faq.js"/></head>`). Luma store views never load `hyva_*` handles.

## 5. Tailwind
@if(hyva>=1.4)
Add `view/frontend/tailwind/module.css` containing `@source "../templates/**/*.phtml";` and `@source "../layout/**/*.xml";`.
@else
Add `view/frontend/tailwind/tailwind.config.js` exporting `module.exports = { content: ['../templates/**/*.phtml', '../layout/**/*.xml'] };`.
@endif
Then run `{{ magento:hyva:config:generate }}` and rebuild the theme CSS (`hyva-tailwind` skill).

## 6. Enable and verify
1. Ask before running `{{ magento:module:enable Hyva_AmastyFaq }}` and `{{ magento:setup:upgrade }}`.
2. Rebuild CSS, then run `{{ magento:cache:clean layout block_html full_page }}`.
@if(mcp)
3. Run `hyva-compat-coverage module=Amasty_Faq`. The status must be `covered`.
@endif
@if(browser_logs)
4. Open the affected pages, then check `browser-logs`. `require is not defined` or `jQuery is not defined` means Luma JS still leaks through.
@endif
5. If the shop also has Luma store views, confirm they are unchanged.

Reference: https://docs.hyva.io/hyva-themes/compatibility-modules/technical-deep-dive.html
