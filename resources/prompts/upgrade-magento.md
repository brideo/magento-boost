---
name: upgrade-magento
description: Plan (and, after approval, perform) an upgrade of this Magento / Adobe Commerce / Mage-OS project to a newer release or PHP version.
when: always
---
Plan an upgrade of this {{ edition }} project (Magento {{ magento_version }}, PHP {{ php_version }}, {{ environment }}).

@if(skills)
@if(edition:mage-os)
Activate the `mage-os-upgrade` skill, and `magento-upgrade` for PHP or service changes.
@else
Activate the `magento-upgrade` skill.
@endif
@endif

1. Find the current versions and the newest available target.
@if(mcp)
@if(edition:mage-os)
   Use `mage-os-info` with `check_updates: true`.
@else
   Use `application-info`, and `search-docs` for the release notes and system requirements.
@endif
@endif
2. Ask which target I want if it isn't obvious: latest patch on the current line, or the next minor.
3. Report, without changing any files:
   - the target version and its PHP, database, search and Redis requirements compared with this environment
   - the backward-incompatible changes between current and target that affect this project's custom code
   - third-party extensions that block the target and the versions they need
   - the exact composer commands you would run, and the rollback plan
4. Stop and wait for my approval before you modify composer.json, composer.lock, the database or any environment configuration.
