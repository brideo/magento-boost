---
when: package:magento/magento-coding-standard
order: 70
description: Magento2 coding standard (phpcs) rules and commands
---
# Coding standard (phpcs)
- Check the paths you changed, errors first: `{{ bin:phpcs --standard=Magento2 --warning-severity=0 app/code/Vendor/Module }}`. Fix warnings in new code. Don't reformat untouched legacy files.
- Auto-fix formatting with `{{ bin:phpcbf --standard=Magento2 <paths> }}`, then review the diff.
- For Adobe Marketplace (EQP), every severity-10 error blocks submission: `{{ bin:phpcs --standard=Magento2 --error-severity=10 --warning-severity=0 <paths> }}`.
- In `.phtml`, escape all output: `$escaper->escapeHtml()`, `escapeHtmlAttr()`, `escapeUrl()`, `escapeJs()`. Use `/* @noEscape */` only for provably safe values.
- Use injected dependencies and `*Factory` classes, not `ObjectManager::getInstance()`. Don't mark classes or methods `final`; plugins and proxies need to extend them.
- Use `Magento\Framework\Serialize\Serializer\Json` instead of `serialize`/`unserialize`, Filesystem drivers instead of `file_get_contents`/`fopen`, and `RequestInterface` instead of superglobals. Don't use `eval`, `exit` or `die`.
- Use `db_schema.xml` and data patches, not `InstallSchema`/`UpgradeData` scripts.
- Give methods a docblock with a short description and an `@param` for every argument (including plugin `$subject`/`$proceed`). Use `@inheritdoc` for interface implementations.
- Don't silence sniffs. If an ignore is unavoidable, name the sniff and give a reason: `// phpcs:ignore Magento2.Functions.DiscouragedFunction -- reason`.
@if(mcp)
- `run-static-analysis` (tool `phpcs`) returns parsed, rule-grouped violations for given paths; `severity: 10` shows EQP blockers.
@endif
@if(skills)
- Activate `magento-fix-phpcs` to clean up a module or prepare it for Marketplace.
@endif
