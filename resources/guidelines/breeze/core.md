---
when: breeze
order: 51
description: Breeze (Swissup) frontend rules
---
# Breeze (Swissup)
- Breeze themes (`Swissup/breeze-blank`, `Swissup/breeze-evolution`) keep Luma layout XML, templates and LESS, but replace RequireJS, jQuery UI and Knockout with Breeze's own lightweight JS runtime.
- AMD modules, RequireJS mixins and Knockout UI components do not run on Breeze pages unless Breeze ships an adapter for them. Check the store view's theme family before you reuse Luma JS.
- Register JS components for Breeze in `view/frontend/layout/breeze_default.xml`. `breeze_*` handles load only on Breeze themes, so Luma and Hyvä store views stay untouched.
- Before writing integration glue for a third-party module, look for an existing `swissup/module-breeze-*` integration package.
- Styling follows Luma: `_extend.less` in the theme, plus Breeze's own variables. Never edit the Swissup themes in `vendor/`. Use a child theme.
@if(skills)
- Activate `magento-create-child-theme` to start a Breeze child theme.
@endif
