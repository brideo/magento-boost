---
name: magento-upgrade
description: Upgrade Magento Open Source, Adobe Commerce (on-prem or Cloud) or Mage-OS to a newer 2.4.x release or patch (2.4.7 to 2.4.8, 2.4.8-p2 to 2.4.8-p3), and/or move the project to a newer PHP version — compatibility research, composer changes with the root update plugin, third-party extension blockers, database/search/Redis service versions, applying the upgrade and verifying it. Use when the user asks to upgrade or patch Magento or Adobe Commerce, apply a security patch release, bump PHP, check upgrade readiness, or plan an upgrade.
when: always
---
# Magento upgrade (2.4.x → 2.4.y and PHP bumps)

Current: **{{ edition }}** (Magento {{ magento_version }}), PHP {{ php_version }}, {{ environment }}.

## 1. Pick the target and read the requirements
@if(edition:mage-os)
- On Mage-OS, upgrade the **Mage-OS** version. The upstream Magento version comes with it. Activate the `mage-os-upgrade` skill for the composer steps, and use this skill for PHP and service changes.
@else
- Prefer the newest patch of the target line (2.4.8-pN). Security patches are only for supported lines. Check the release notes and the "system requirements" page for the target (`search-docs`: "<version> release notes", "system requirements", "backward incompatible changes").
@endif
- From the requirements, list the target's supported PHP, MySQL/MariaDB, OpenSearch, Redis/Valkey, RabbitMQ, Composer and Varnish versions. Compare them with this environment and list every service that must change.
- Read the backward-incompatible changes for **every** minor between current and target, not just the last one.
@if(edition:adobe-commerce)
- Run the Upgrade Compatibility Tool against the target: `uct upgrade:check --coming-version=<target>` (from `repo.magento.com`). Fix critical issues in custom code first.
- Check B2B (`magento/extension-b2b`), the SaaS service packages and `magento/commerce-eventing`/`commerce-webhooks`. Each has its own compatible version for the target release.
@endif

## 2. Check extension compatibility
- List third-party packages: `{{ composer:show --direct }}` (and the vendors in `app/code`).
- For each one, confirm a release that supports the target Magento and PHP version (its composer `require` on `magento/framework`/`php`, or the vendor's changelog).
- Dry-run the resolution before changing anything: `{{ composer:require <metapackage> <target> --dry-run }}` or `{{ composer:why-not <metapackage> <target> }}`.
- Give the user the list of blockers and the upgrades they need before going further.

## 3. Composer changes
@if(edition:mage-os)
- `{{ composer:require-commerce mage-os/product-community-edition <mage-os-version> --no-update }}`. Never add `magento/*` core packages.
@elseif(cloud)
- `{{ composer:require-commerce magento/magento-cloud-metapackage ">=<target> <2.4.<next-minor>" --no-update }}`. Also update `magento/ece-tools` if the target needs a newer one.
@elseif(edition:adobe-commerce)
- `{{ composer:require-commerce magento/product-enterprise-edition <target> --no-update }}` (plus `magento/extension-b2b` and service packages at compatible versions).
@else
- `{{ composer:require-commerce magento/product-community-edition <target> --no-update }}`
@endif
- If the root update plugin is missing, require it first: `magento/composer-root-update-plugin`, or `mage-os/composer-root-update-plugin` on Mage-OS.
- Update the extension versions found in step 2. Then run `{{ composer:update --with-all-dependencies }}`. Show the user the composer.json diff.

## 4. PHP version bump
- Change PHP in the environment itself, not only on the CLI:
@if(env:herd)
  - Herd: `herd isolate <version>` in the project, which also sets FPM. Confirm with `herd which-php`.
@elseif(env:ddev)
  - DDEV: set `php_version` in `.ddev/config.yaml`, then `ddev restart`.
@elseif(env:warden)
  - Warden: set `PHP_VERSION` in `.env`, then `warden env up`.
@elseif(env:docker-magento)
  - docker-magento: change the `phpfpm` image tag in `compose.yaml`, then `bin/restart`.
@elseif(cloud)
  - Cloud: set `type: php:<version>` in `.magento.app.yaml` and check `runtime.extensions`.
@else
  - Change the CLI and FPM PHP versions together, and install the required extensions (bcmath, intl, soap, sodium, xsl, zip, sockets, gd...).
@endif
- Run the static checks for the new PHP version on custom code (PHPCompatibility via phpcs, or `{{ bin:phpstan analyse }}` if configured). Remove deprecated dynamic properties, implicit nullable parameters, and so on.
- Bump `require.php` in custom modules' composer.json if they declare it.

## 5. Apply
```bash
{{ magento:maintenance:enable }}
{{ magento:setup:upgrade }}
{{ magento:setup:di:compile }}
{{ magento:indexer:reindex }}
{{ magento:cache:flush }}
{{ magento:maintenance:disable }}
```
@if(cloud)
- On Cloud, do not run these over SSH. Commit and push to an integration branch. ece-tools runs them during build and deploy. Activate `adobe-commerce-cloud-deploy` if the deploy fails.
@endif
- In production mode, also run `{{ magento:setup:static-content:deploy -f }}`. Upgrade services (OpenSearch, MySQL, Redis) before running `setup:upgrade` if the target needs newer ones.

## 6. Verify
- `{{ magento:--version }}` shows the target. `{{ magento:module:status --disabled }}` shows no surprises. `{{ magento:indexer:status }}` is valid and `cron_schedule` has recent `success` rows.
- `var/log/exception.log` has no new errors. Smoke-test home, search, category, product, cart, checkout, customer login, admin login and the key custom features. Run the test suite.
- Summarise: old → new versions (Magento, PHP, services), the changed packages, and the remaining follow-ups.

## Rollback
Restore `composer.json`/`composer.lock` from git, run `{{ composer:install }}`, and restore the database backup taken before `setup:upgrade` (schema and data patches don't roll back). Ask before restoring.
