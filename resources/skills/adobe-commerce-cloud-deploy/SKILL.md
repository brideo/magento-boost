---
name: adobe-commerce-cloud-deploy
description: Diagnose and fix failed or slow Adobe Commerce on Cloud builds and deployments, and change Cloud deploy configuration safely — ece-tools build/deploy/post-deploy errors, composer or patch failures on build, static content deploy (SCD) problems, setup:upgrade or app:config:import errors, sites stuck in maintenance, disk-space errors, cron/consumer problems after deploy, and edits to .magento.app.yaml, .magento/services.yaml, routes.yaml or .magento.env.yaml. Use when the user says a Cloud push or deploy failed, an environment is stuck or broken after deployment, or asks to change ece-tools variables, hooks, crons or services.
when: cloud
---
# Adobe Commerce Cloud: deploy and troubleshoot

## 1. Find the failing phase
@if(mcp)
1. Run `cloud-config` (add `validate: true`) and read its `warnings` first. Many failures are listed there: env.php committed, SCD in the wrong stage, missing scopes and themes, eventing flags.
@endif
2. Get the log: `magento-cloud activity:list -e <env> --limit 5`, then `magento-cloud activity:log <id>`. On the container, run `magento-cloud ssh -e <env> -- tail -n 300 var/log/cloud.log`.
3. Name the phase: **build** (composer, patches, DI compile, SCD on build), **deploy** (maintenance, setup:upgrade, config import, SCD on deploy) or **post-deploy** (cache warm-up).
4. Fix the first `ERROR` line and its ece-tools error code. Later errors usually follow from it.

## 2. Build-phase failures (no database or services exist)
| Symptom | Cause | Fix |
|---|---|---|
| composer auth or resolve error | missing `env:COMPOSER_AUTH` variable, or a stale lock | set the project variable. Run `{{ composer:validate }}` and `{{ composer:install }}` locally, then commit `composer.lock` |
| patch does not apply | `m2-hotfixes/*.patch` or `QUALITY_PATCHES` conflicts with a new version | regenerate the patch against the new vendor code, or drop it if the fix is now included |
| `setup:di:compile` fatal | code error, or a class from a removed or disabled module | reproduce with `{{ magento:setup:di:compile }}`. Make config.php match composer |
| SCD fails on build | config.php lacks `scopes`/`themes`, or a theme or locale is missing | `{{ magento:app:config:dump scopes themes }}`, then commit config.php. Check `SCD_MATRIX`/`SCD_EXCLUDE_THEMES` |
| code touches the DB in build | no DB at build | move it to the deploy hook (after the ece-tools line) or to a data patch |

## 3. Deploy-phase failures
| Symptom | Cause | Fix |
|---|---|---|
| `setup:upgrade` schema error | db_schema.xml conflict, missing whitelist, duplicate index | reproduce locally on a production-like dump. Fix the schema and regenerate `db_schema_whitelist.json` |
| `app:config:import` error | config.php references a missing store, website or theme | re-dump config from a correct environment. Remove the stale scopes |
| stuck in maintenance | deploy failed partway | fix the cause, then `magento-cloud environment:redeploy -e <env>` (ask first) |
| SCD slow or timing out during deploy | SCD runs in deploy | move `SCD_*` variables to `stage.build` and keep scopes/themes in config.php |
| Redis or OpenSearch connection errors | services.yaml version or relationship mismatch, or hard-coded hosts | compare `.magento/services.yaml` with the `relationships` in `.magento.app.yaml`. Remove hard-coded hosts from custom code |
| disk space errors | full mounts (`var/log`, `var/report`, `pub/media`) | ask before cleaning. Raise `disk` in `.magento.app.yaml` / services.yaml |

## 4. Post-deploy and runtime
- Cache warm-up errors (`WARM_UP_PAGES`) are warnings. Check that the listed URLs return 200.
- Crons not running: check `crons:` in `.magento.app.yaml` and stuck `cron_schedule` rows (`status = 'running'` older than an hour). Set `CRON_CONSUMERS_RUNNER` in `.magento.env.yaml` for queue consumers.
- A config change has no effect: environment variables (`CONFIG__…`) override both the database and config.php. Check `{{ php:vendor/bin/ece-tools env:config:show }}` and `{{ magento:config:show <path> }}`.

## 5. Changing deploy configuration
- Put each ece-tools variable in the right stage. SCD goes in `build`. Database, cache and search settings go in `deploy`. `ENABLE_EVENTING`/`ENABLE_WEBHOOKS` go in `global`.
- Keep secrets out of YAML. Use sensitive environment variables (`magento-cloud variable:set --level environment --sensitive true`).
- On Pro production and staging, services.yaml and routes.yaml changes may need an Adobe support ticket. Say so instead of pushing.

## 6. Before re-pushing
1. `{{ php:vendor/bin/ece-tools cloud:config:validate }}`
2. `{{ composer:validate --no-check-publish }}` and `{{ composer:install }}`
3. `{{ magento:setup:di:compile }}`. With SCD on build, also run `{{ magento:setup:static-content:deploy -f }}` for the same locales.
4. `git ls-files app/etc` lists config.php and does **not** list env.php.
5. Explain the root cause and the fix. Never redeploy production or staging without the user's confirmation.
