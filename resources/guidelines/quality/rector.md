---
when: file:rector.php
order: 74
description: Rector for PHP upgrades in Magento modules
---
# Rector
- Run Rector only when the task is an upgrade or refactor the user asked for, and only on the module in scope. Always dry-run first: `{{ bin:rector process --dry-run app/code/Vendor/Module }}`.
- Base `rector.php` on the coding standard's config (Magento2 rules `ReplacePregSplitNullLimit`, `ReplaceMbStrposNullLimit`, `ReplaceNewDateTimeNull`). Register rules with `$rectorConfig->rule()`/`rules()`. A config with no active rules makes Rector write a fresh `rector.php` into the CWD.
- Target the lowest PHP version the module supports (`composer.json` `require.php`), not the version you run locally.
- Never run Rector on `vendor/`, `generated/` or core code. Run phpcs and the tests afterwards, because Rector output is not Magento2-standard formatted.
@if(mcp)
- `run-static-analysis` (tool `rector`) gives a safe dry-run with per-file rules and diffs.
@endif
