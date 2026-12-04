---
when: always
order: 50
description: Storefront rules for every theme (layout XML, templates, escaping, ViewModels, caching)
---
# Magento frontend
- Storefront themes: {{ frontend_themes }}. Never edit `vendor/` themes or module `view/` files. Override from a child theme in `app/design/frontend/<Vendor>/<theme>` or from your own module.
- An override uses the same relative path: `<theme>/<Module_Name>/templates/<path>.phtml`. Copy the file that currently wins, not the module original, because a parent theme may already override it.
- The layout file name is the handle (`catalog_product_view.xml`). Change existing elements with `referenceBlock` / `referenceContainer` / `move`. Don't redeclare a block that exists.
- Name new layout elements `<vendor>.<module>.<thing>`.
- Hide a block with `display="false"` when other code may still reference it. Use `remove="true"` only for blocks nothing depends on.
- Put data access in a ViewModel (`ArgumentInterface`, passed as a `view_model` layout argument), not in templates and not in new Block classes.
- Templates start with `declare(strict_types=1);` and `@var` docblocks. They only loop and print.
- Escape every output with `$escaper`: `escapeHtml` for text, `escapeHtmlAttr` for attributes, `escapeUrl` for URLs, `escapeJs` inside JS strings. Mark trusted HTML with `/* @noEscape */` only for `getChildHtml()` and already-sanitised HTML.
- Wrap all user-facing strings in `__('Text %1', $arg)` and add them to `i18n/en_US.csv`. Never concatenate translated fragments.
- Pages are full-page cached and shared by all visitors. Never render customer-specific data (name, cart, wishlist, group prices) server-side on cacheable pages. Load it client-side from customer-data sections.
- `cacheable="false"` on any block disables the full page cache for every page that loads the handle, and for the whole site when the handle is `default`. Use it only on handles that are already private (`customer_account_*`, `checkout_*`).
- Vary the cache through the HTTP context (`Magento\Framework\App\Http\Context`), not sessions or `Registry` in templates.
- Blocks that render an entity return its identities or cache tags so that saving the entity purges the page.
- POST forms need a form key. Customer-state changes from AJAX need an entry in `etc/frontend/sections.xml`.
- Add third-party hosts to your module's `etc/csp_whitelist.xml`. Never add inline `<script>` without the stack's CSP mechanism.
- After layout or template changes, run `{{ magento:cache:clean layout block_html full_page }}`.
@if(mcp)
- Before you edit, run `frontend-themes` to see which theme renders which store view and its family (hyva/luma/breeze).
- Run `resolve-view-file` before you override a template or asset.
- Run `layout-handle-files` to find which files touch a handle, `layout-block` to explain a block's class, template and plugins, and `layout-merged` to see the final structure and whether the page is cacheable.
- Use `customer-data-sections` when private content does not refresh, `csp-policies` before adding external scripts, and `frontend-build-info` for the build commands.
@if(browser_logs)
- After a frontend change, reload the page and check `browser-logs` for JavaScript errors.
@endif
@endif
@if(skills)
- Activate the `magento-create-child-theme` skill when you create a theme or the user has been editing a vendor theme.
@endif
