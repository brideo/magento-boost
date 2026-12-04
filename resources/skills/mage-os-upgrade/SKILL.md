---
name: mage-os-upgrade
description: Plan and perform a Mage-OS version upgrade (for example 3.5.0 to 3.6.0 or 4.0.0) with mage-os/composer-root-update-plugin, covering the upstream Magento base, PHP constraints, third-party extension compatibility, applying the upgrade and verifying it. Use when the user asks to upgrade or update Mage-OS, bump the Mage-OS version, apply a Mage-OS security release, or asks which Mage-OS version to move to. Not for Adobe Commerce or Magento Open Source (use magento-upgrade), and not for migrating Open Source to Mage-OS.
when: edition:mage-os
---
# Mage-OS upgrade

## 1. Current state
@if(mcp)
1. Run `mage-os-info` with `check_updates: true`. Note `version`, `magento_version`, `php_required`, the Mage-OS-only modules, the `warnings`, and `available_upgrades` (each with its upstream base and PHP constraint).
@else
1. `{{ magento:--version }}` prints `Mage-OS CLI <version> (based on Magento <upstream>)`. To list releases: `curl -s https://repo.mage-os.org/p2/mage-os/product-community-edition.json`.
@endif
2. Require a clean git tree (`git status`). Commit or stash first.
3. Compare `{{ php:-v }}` with the target's PHP constraint (3.x and 4.x: 8.3–8.5). A PHP change also needs the web/FPM PHP changed. Use the `magento-upgrade` skill's PHP section.

## 2. Choose the target
- Patch and minor releases on the same upstream base are low risk. A major (3.x → 4.0) can change behaviour on the **same** upstream base. Read `https://github.com/mage-os/mageos-magento2/releases/tag/<version>` for every release between current and target, and list the changes that touch this project's custom code.
- If the upstream base changes (for example 2.4.8-pN → 2.4.9), also read the Magento release notes and backward-incompatible changes for that version (`search-docs`).
- Tell the user the target and the risks. Get confirmation before editing composer files.

## 3. Update composer
```bash
{{ composer:require-commerce mage-os/product-community-edition <target> --no-update }}
{{ composer:update --with-all-dependencies }}
```
- Also bump the other `mage-os/*` root requirements to `<target>`: sample data, `magento-coding-standard`, `magento2-functional-testing-framework`, `composer-root-update-plugin`, `composer-dependency-version-audit-plugin`.
- If `require-commerce` reports root conflicts, re-run with `--interactive-root-conflicts` and show the user the composer.json diff.
- When resolution fails, find the blocker with `{{ composer:why-not mage-os/product-community-edition <target> }}`. Usually a third-party module pins `php` or `magento/framework`: upgrade that module or ask its vendor. **Never** add `magento/*` core packages or `repo.magento.com` to make it resolve.

## 4. Apply
```bash
{{ magento:setup:upgrade }}
{{ magento:setup:di:compile }}
{{ magento:cache:flush }}
```
In production mode, also run `{{ magento:setup:static-content:deploy -f }}`. Enable maintenance mode first on shared environments (ask).

## 5. Verify
@if(mcp)
- `mage-os-info` shows the target version, one version across the core packages, and no warnings.
@endif
- `{{ magento:--version }}` shows the target. `{{ magento:module:status --disabled }}` lists nothing unexpected. Ask the user whether to keep any new Mage-OS modules the release enables.
- `{{ magento:theme:registration:status }}` and `{{ magento:queue:config:status }}` are clean.
- Check `var/log/exception.log` for new errors. Smoke-test home, category, product, cart, checkout and admin login. Run the project's tests and static checks.
- Summarise for the user: old → new version, upstream base, changed packages (`git diff --stat composer.lock`) and any follow-ups.

## Rollback
`git checkout composer.json composer.lock && {{ composer:install }} && {{ magento:setup:upgrade }}`. If `setup:upgrade` already ran new schema or data patches, the database must be restored from backup. Ask before restoring.
