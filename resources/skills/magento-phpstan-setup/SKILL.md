---
name: magento-phpstan-setup
description: Set up, configure or fix PHPStan for a Magento 2 / Mage-OS / Adobe Commerce project or module with bitexpert/phpstan-magento (generated factories, proxies, extension interfaces), choose a level, create a baseline and wire it into composer scripts or CI. Use when the user asks to add PHPStan or static analysis, sees "class not found" for *Factory classes, wants to raise the PHPStan level, or adds PHPStan to CI.
when: always
---
# PHPStan for Magento

## 1. Detect
- Read `composer.lock` for:
  - the `phpstan/phpstan` version (1.x or 2.x);
  - whether `bitexpert/phpstan-magento` and `phpstan/extension-installer` are installed;
  - an existing `phpstan.neon`, `phpstan.neon.dist` or `phpstan.dist.neon`.
@if(package:bitexpert/phpstan-magento)
- `bitexpert/phpstan-magento` is installed. Go to step 3.
@endif
@if(mcp)
- Baseline the current state: `run-static-analysis` with `tool: phpstan`, `paths: ["app/code/Vendor/Module"]` and `level: "1"`. A `hint` about generated classes means the Magento extension is missing.
@endif

## 2. Install (ask first: this changes composer.json)
- `{{ composer:require --dev phpstan/phpstan bitexpert/phpstan-magento phpstan/extension-installer }}`
- Let Composer pick the bitexpert release that matches the PHPStan major. If it conflicts, read the package constraints instead of forcing versions.
- With `phpstan/extension-installer`, the extension config is included automatically. Without it, add `includes: [vendor/bitexpert/phpstan-magento/extension.neon]`.

## 3. Configure (`phpstan.neon.dist` at the Magento root, or at a standalone module's root)
```neon
parameters:
    level: 1
    paths:
        - app/code/Vendor
    excludePaths:
        - app/code/Vendor/*/Test/*/_files/*
```
- Analyse only your own code, never `vendor/` or `generated/`.
- To analyse tests too, add `bootstrapFiles` for `dev/tests/unit/framework/autoload.php` and `dev/tests/integration/framework/autoload.php`. Core's own config is a reference: `dev/tests/static/testsuite/Magento/Test/Php/_files/phpstan/phpstan.neon`.
- A standalone module repo (no Magento root) needs bitexpert's `magento.magentoRoot` parameter. Check the option names in `vendor/bitexpert/phpstan-magento/README.md` for the installed version before you add more.

## 4. Level and baseline
- Existing code:
  - try levels 0, 1, 2… and stop at the first level with an unmanageable error count;
  - generate a baseline there: `{{ bin:phpstan analyse -c phpstan.neon.dist --memory-limit=2G --generate-baseline phpstan-baseline.neon }}`;
  - add `includes: [phpstan-baseline.neon]`. New code then cannot add errors.
- New modules: level 6 or higher, with no baseline.
- Raise the level in small steps. Each step should shrink the baseline, never grow it.

## 5. Wire up
- `composer.json` scripts: `"phpstan": "phpstan analyse -c phpstan.neon.dist --memory-limit=2G --no-progress"`.
- In CI, run it after `composer install`. It does not need `setup:di:compile`, because bitexpert autoloads generated classes virtually.

## 6. Common Magento false positives (fix, don't blanket-ignore)
- Magic `DataObject` getters/setters: use data-interface methods or `getData('key')`.
- Collection items typed as `DataObject`: add `/** @var \Vendor\M\Model\Thing[] $items */`, or type through the repository and `SearchResults`.
- `.phtml` templates are not analysed. Don't add them to `paths`.
- Ignore only with an identifier and reason: `// @phpstan-ignore method.notFound (magic setter on legacy model)`.

## 7. Verify
@if(mcp)
- `run-static-analysis` with `tool: phpstan` on the configured paths.
@else
- `{{ bin:phpstan analyse -c phpstan.neon.dist --memory-limit=2G }}`
@endif
- Report the level, the error count and the baseline size to the user.
