---
when: edition:mage-os
order: 40
description: Mage-OS distribution rules (packages, versions, Mage-OS-only modules)
---
# Mage-OS
- This is Mage-OS {{ mage_os_version }}, a community distribution of Magento Open Source {{ magento_version }}. It is not Adobe Commerce: no Content Staging, B2B, Adobe SaaS services, I/O Events or webhooks.
- PHP namespaces, module names and the CLI are unchanged: write `Magento\Catalog\...`, `Magento_Catalog` and `{{ magento:<command> }}`. Never rewrite them to "MageOS". Only Mage-OS-only modules use `MageOS\...` / `MageOS_*`.
- Core packages are `mage-os/*` from `https://repo.mage-os.org/`, and each one `replace`s its `magento/*` twin. Magento 2 extensions that require `magento/framework` or `magento/module-*` still install.
- Never require `magento/product-community-edition` or any `magento/*` core package. That mixes distributions. Require the `mage-os/*` package or nothing.
- Keep every `mage-os/*` core package on the metapackage version (`mage-os/product-community-edition`).
- Don't add `repo.magento.com` for core packages. It is needed only for Adobe Marketplace extensions.
- Mage-OS versions are independent of Magento's: several Mage-OS releases can share one upstream base. Use the upstream {{ magento_version }} for Magento docs and extension compatibility, not the Mage-OS number.
- Mage-OS 3.x and later need PHP 8.3–8.5. Don't suggest older PHP.
- Before building or buying a feature, check whether Mage-OS ships it: RMA/returns (`MageOS_RMA`, not Adobe's `Magento_Rma`), admin activity log, AI content translation, meta robots tag, inventory reservations grid, Page Builder widget and template import/export, speculative loading/page transitions.
- Mage-OS-only CLI: `{{ magento:install }}` (interactive installer), `{{ magento:theme:registration:status }}`, `{{ magento:queue:config:status }}`, `{{ magento:rma:list }}`.
- Upgrade with `{{ composer:require-commerce mage-os/product-community-edition <version> --no-update }}`, then `{{ composer:update --with-all-dependencies }}`. Read the Mage-OS release notes first: majors can change behaviour on the same upstream base.
- Skip documentation sections marked "Adobe Commerce only".
@if(mcp)
- Use `mage-os-info` for the distro and upstream versions, Mage-OS-only modules, mixed-in `magento/*` packages and available upgrades.
@endif
@if(skills)
- Activate the `mage-os-upgrade` skill when upgrading Mage-OS.
@endif
