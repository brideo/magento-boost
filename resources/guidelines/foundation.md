---
when: always
order: 0
description: Project context, conventions and scope limits
---
# Magento Boost Guidelines

## Foundational Context
@if(mage-os)
This is a Mage-OS {{ mage_os_version }} application (based on Magento {{ magento_version }}) running on PHP {{ php_version }} in {{ mode }} mode, developed locally with {{ environment }}.
@else
This is a {{ edition }} {{ magento_version }} application running on PHP {{ php_version }} in {{ mode }} mode, developed locally with {{ environment }}.
@endif
@if(hyva)
The storefront uses Hyvä {{ hyva_version }}. Frontend themes: {{ frontend_themes }}.
@elseif(breeze)
The storefront uses Breeze. Frontend themes: {{ frontend_themes }}.
@else
The storefront uses Luma-based themes ({{ frontend_themes }}).
@endif
@if(purpose)
Application purpose: {{ purpose }}
@endif

Use APIs that match the installed versions. Before relying on a package's API, confirm its version with `{{ composer:show <vendor/package> }}`. Never assume Magento 2.3-era patterns apply.

@if(skills)
## Skills Activation
This project has Magento-specific skills in `**/skills/**`. Activate the relevant skill whenever you work in that domain — don't wait until you're stuck.
@endif

## Conventions
- Follow the existing conventions of this codebase. Before creating a file, read sibling files in the same module (and a similar module) for structure, naming and patterns. Inconsistency is worse than a suboptimal pattern.
- New code goes in a module under `app/code/<Vendor>/<Module>` (or the project's existing vendor namespace). Never edit `vendor/`, `generated/`, `pub/static/` or `var/` — customise core and extensions with plugins, preferences, observers, layout XML or composer patches.
- Use descriptive names: `isEligibleForFreeShipping()`, not `check()`.
- Check for an existing module, service contract or ViewModel to reuse before writing a new one.

## Scope
- Don't create new modules, vendor namespaces or top-level directories without approval.
- Don't add or change composer dependencies, enable/disable modules, or change deploy mode without approval.
- Don't run destructive commands (`setup:install`, `setup:rollback`, `deploy:mode:set`, `indexer:reset`, dropping tables) without approval.
- Only create documentation files when explicitly asked.
- Don't write throwaway verification scripts when a unit or integration test can prove the behaviour.
