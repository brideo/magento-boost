---
when: cloud
order: 41
description: Adobe Commerce on Cloud rules (ece-tools, build/deploy hooks, config management, read-only filesystem)
---
# Adobe Commerce on Cloud
- Deployment is git push plus ece-tools. Change code and config locally, commit and push. Never change files, run `composer` or enable modules over SSH.
- `.magento.app.yaml` holds the PHP version, extensions, hooks, crons and mounts. `.magento/services.yaml` and `.magento/routes.yaml` hold services and routes. `.magento.env.yaml` holds ece-tools variables per stage: `global`, `build`, `deploy`, `post-deploy`.
- Validate before every push: `{{ php:vendor/bin/ece-tools cloud:config:validate }}`.
- Build runs without a database, Redis or other services. Never put code that needs the DB in the build hook. Data changes belong in patches, applied during deploy by `setup:upgrade`.
- Custom deploy-hook commands go after the ece-tools line.
- After build the filesystem is read-only. Only mounts (`var`, `pub/media`, `pub/static`, `app/etc`) are writable.
- Never commit `app/etc/env.php`. ece-tools generates it from `MAGENTO_CLOUD_RELATIONSHIPS`. Always commit `app/etc/config.php`.
- Deploy static content on build: put `SCD_*` variables in `stage.build`, not `stage.deploy`, and keep scopes and themes in config.php with `{{ magento:app:config:dump scopes themes }}`.
- Dump only the config you need (`app:config:dump scopes themes i18n` or specific paths). Every dumped path becomes locked in the admin.
- For per-environment values use environment variables (`CONFIG__DEFAULT__SECTION__GROUP__FIELD`) or `config:set --lock-env`. Mark secrets as sensitive variables, never put them in git.
- Read `MAGENTO_CLOUD_*` values (`_RELATIONSHIPS`, `_ROUTES`, `_VARIABLES`: base64 JSON) at runtime. Never hard-code service hosts or passwords.
- Crons live in `.magento.app.yaml` `crons:`. Don't use `cron:install` or a system crontab.
- Apply Adobe patches through `QUALITY_PATCHES` or `m2-hotfixes/*.patch`. Never patch `vendor/`.
- Use the `magento-cloud` CLI for environments (`environment:info`, `log deploy`, `variable:set`, `ssh`). Ask before redeploying, deleting or restoring an environment.
@if(mcp)
- Use `cloud-config` to inspect the Cloud YAML and runtime variables (secrets masked) and to get warnings about common deploy mistakes.
@endif
@if(skills)
- Activate `adobe-commerce-cloud-deploy` when a Cloud build or deploy fails or you change deploy configuration.
@endif
