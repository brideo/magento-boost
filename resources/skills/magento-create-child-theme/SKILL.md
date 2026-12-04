---
name: magento-create-child-theme
description: Create a Magento storefront child theme for Hyvä (parent Hyva/default or Hyva/default-csp), Luma or Blank (Magento/luma, Magento/blank) or Breeze (Swissup/breeze-blank). Writes registration.php, theme.xml and composer.json, copies the Tailwind build for Hyvä or sets up the LESS entry points for Luma, and assigns the theme to a store view. Use when the user wants to customise a vendor theme, start a new storefront design, or has been editing files under vendor/.
when: always
---
# Create a child theme

@if(hyva)
On Hyvä, the official `hyva-child-theme` skill (`hyva-themes/hyva-ai-tools`) covers this too. Prefer it when it is installed.
@endif

## 1. Decide the parent
@if(mcp)
Run `frontend-themes`. It lists each store view's theme and family, and whether that theme is editable in place.
@endif
- Hyvä store: `Hyva/default`, or `Hyva/default-csp` when the shop needs a strict CSP (all Alpine must then be CSP-style).
- Luma store: `Magento/luma`, or `Magento/blank` for a leaner start.
- Breeze store: `Swissup/breeze-blank` (or `Swissup/breeze-evolution`).
- If the store already runs a custom theme under `app/design`, ask whether to extend it or edit it directly.

Ask for the vendor and theme name, e.g. `Acme/default`.

## 2. Files (`app/design/frontend/Acme/default/`)
```php
<?php // registration.php
use Magento\Framework\Component\ComponentRegistrar;
ComponentRegistrar::register(ComponentRegistrar::THEME, 'frontend/Acme/default', __DIR__);
```
```xml
<!-- theme.xml -->
<theme xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance" xsi:noNamespaceSchemaLocation="urn:magento:framework:Config/etc/theme.xsd">
    <title>Acme Default</title>
    <parent>Hyva/default</parent>
</theme>
```
`composer.json`: `"type": "magento2-theme"`, require the parent package, `"autoload": {"files": ["registration.php"]}`. Optionally add `media/preview.jpg`. Copy `etc/view.xml` only when you change image sizes.

## 3a. Hyvä
1. Copy the build, don't symlink it: `cp -r vendor/hyva-themes/magento2-default-theme/web/tailwind app/design/frontend/Acme/default/web/`. Do not copy `node_modules`.
2. Make the build scan the parent's templates.
@if(hyva>=1.4)
   In `web/tailwind/hyva.config.json`, set `"tailwind": {"include": [{"src": "vendor/hyva-themes/magento2-default-theme"}]}`.
@else
   In `web/tailwind/tailwind.config.js`, add the parent path to `content` (the default config has a commented line for it).
@endif
3. `cd web/tailwind && npm ci && npm run build`. See the `hyva-tailwind` skill.
4. Copy only the templates you change, keeping the same path.

## 3b. Luma / Blank / Breeze
1. Create `web/css/source/_extend.less` (additions, start empty). Copy `_theme.less` from the parent only when you override variables, because it replaces the parent's file.
2. Module tweaks go in `<Module>/web/css/source/_extend.less`. Put the logo in `web/images/logo.svg` and set it through `Magento_Theme/layout/default.xml` → `referenceBlock name="logo"` → `logo_file` argument.
3. Optional: register the theme for grunt in `dev/tools/grunt/configs/local-themes.js`.

## 4. Register and assign (ask before each command)
1. Run `{{ magento:setup:upgrade }}`. This registers the theme. Check with `{{ magento:theme:registration:status }}`
@if(mcp)
   or `frontend-themes`.
@endif
2. Assign it: Admin → Content → Design → Configuration → store view → Applied Theme. From the CLI, run `{{ magento:config:set design/theme/theme_id <id> --scope=stores --scope-code=<store> }}`, then `{{ magento:indexer:reindex design_config_grid }}`.
3. Run `{{ magento:cache:clean }}`. On Luma, also delete `pub/static/frontend/Acme/default` and `var/view_preprocessed`.

## Rules
- Never put the theme under `vendor/`, and never edit the parent.
- Keep overrides minimal. Every copied template is upgrade work, so note at the top of the file why it was copied.
- Use one theme per brand or design. Small per-store differences belong in config, not in separate themes.
