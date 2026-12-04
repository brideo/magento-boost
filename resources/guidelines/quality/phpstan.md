---
when: package:phpstan/phpstan
order: 72
description: PHPStan for Magento code
---
# PHPStan
- Analyse your own code only, never `vendor/` or `generated/`: `{{ bin:phpstan analyse --memory-limit=2G app/code/Vendor/Module }}`.
@if(!package:bitexpert/phpstan-magento)
- `bitexpert/phpstan-magento` is not installed, so every generated `*Factory`, `*Proxy` and `*ExtensionInterface` is reported as `class.notFound`. Treat those as noise, and suggest `{{ composer:require --dev bitexpert/phpstan-magento phpstan/extension-installer }}`.
@endif
- New code must not add PHPStan errors at the project's level. Fix the type instead of adding `@phpstan-ignore`. If you must ignore, give the identifier and reason: `// @phpstan-ignore method.notFound (magic getter)`.
- Prefer typed data-interface getters over magic `DataObject` getters (`$order->getCustomFlag()`), which PHPStan cannot see.
- On legacy code, raise the level one step at a time with a baseline (`--generate-baseline`). Never grow the baseline to hide new errors.
@if(mcp)
- `run-static-analysis` (tool `phpstan`) runs it on given paths and groups errors by identifier.
@endif
@if(skills)
- Activate `magento-phpstan-setup` to add or configure PHPStan, pick a level or create a baseline.
@endif
