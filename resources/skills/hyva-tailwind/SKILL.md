---
name: hyva-tailwind
description: Build, watch or troubleshoot the Tailwind CSS of a Hyvä theme (Tailwind v3 or v4). Covers npm ci / build / watch, hyva:config:generate, hyva.config.json include and exclude, module Tailwind sources, purged classes and v4 migration errors. Use when styles do not appear after template changes, after installing a Hyvä-compatible module, when asked to compile or rebuild CSS, or when the Tailwind build fails.
when: hyva
---
# Tailwind build for Hyvä themes

Hyvä's official skills `hyva-compile-tailwind-css`, `hyva-tailwind-include-exclude` and `hyva-register-module-tailwind` (from `hyva-themes/hyva-ai-tools`) cover this too. Prefer them when they are installed.

## 1. Facts first
@if(mcp)
Run `frontend-build-info theme=<Vendor/theme>` for the Tailwind major version, the build dir, the required Node version, `node_modules`, `css_stale` and the commands.
@else
Read `<theme>/web/tailwind/package.json` (`tailwindcss` version, `scripts`, `engines.node`).
@endif
Never build inside `vendor/hyva-themes/...`. Create a child theme first. If `node -v` does not satisfy `engines.node`, tell the user rather than installing Node.

## 2. Commands
```bash
{{ magento:hyva:config:generate }}            # refresh app/etc/hyva-themes.json (module sources)
cd app/design/frontend/<Vendor>/<theme>/web/tailwind
npm ci                                        # first run or after package.json changes
npm run build                                 # minified CSS -> ../css/styles.css
npm run watch                                 # while developing (run in the background, tell the user)
```
Then run `{{ magento:cache:clean full_page }}`. In production mode, also deploy static content for the theme, and ask first.

## 3. A class is missing in the browser
1. **The file is not scanned.**
@if(hyva>=1.4)
   - The theme's own files are covered by `@source` in `tailwind-source.css`.
   - Parent themes go in `hyva.config.json`, e.g. `"tailwind": {"include": [{"src": "vendor/hyva-themes/magento2-default-theme"}]}`.
   - Modules come from `generated/hyva-source.css`, which is built from `app/etc/hyva-themes.json`. A module without `view/frontend/tailwind/module.css` (or `tailwind.config.js`) is not scanned.
@else
   - Check the `content` globs in `tailwind.config.js`. Modules are merged by `@hyva-themes/hyva-modules` from `app/etc/hyva-themes.json`.
@endif
2. **The class name is dynamic.** `'bg-' + color` is invisible to the build. Write full names, or safelist them
@if(hyva>=1.4)
   with `@source inline("bg-red-500 bg-green-500");`.
@else
   in `safelist`.
@endif
3. **The output is stale.** Hard-reload the browser and clean `full_page`.
@if(hyva>=1.4)
4. **`.gitignore` hides the path.** Tailwind v4 `@source` skips git-ignored paths. List ignores explicitly instead of ignoring a whole tree and then un-ignoring parts of it.

## 4. hyva.config.json (v4)
```json
{ "tailwind": {
    "include": [{ "src": "vendor/hyva-themes/magento2-default-theme" }, { "src": "app/code/Acme/Faq" }],
    "exclude": [{ "src": "vendor/hyva-themes/magento2-hyva-checkout/src", "keepSource": true }] } }
```
- `exclude` drops a module's CSS import. Add `keepSource: true` to keep scanning its templates. Use it for modules that still ship v3 CSS.
- `"includeExternalModules": false` stops auto-discovery from `app/etc/hyva-themes.json`.

## 5. v4 errors
| Error | Fix |
|---|---|
| `Unknown at rule: @screen` | Replace `@screen md {}` with `@variant md {}` |
| `Cannot apply unknown utility class` in module CSS | The module ships v3 CSS. Exclude it and add `@source` for its templates |
| `@import` not resolved | Use relative import paths, or exclude the module |
| `tailwind.config.js` theme values ignored | Move tokens to `@theme { --color-primary: … }` or `hyva.config.json` → `tokens` |
| `hyva-sources` finds no modules | Run `{{ magento:hyva:config:generate }}` from the Magento root |
@endif

## Rules
- Edit sources (`tailwind-source.css`, component CSS, `hyva.config.json` / `tailwind.config.js`, templates). Never edit `web/css/styles.css` or `generated/*.css` by hand.
- Don't upgrade Tailwind's major version as a side effect.
- Ask whether `web/css/styles.css` is committed or built in CI before you commit it.
