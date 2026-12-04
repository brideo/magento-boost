---
when: env:ddev
order: 80
description: DDEV commands
---
# DDEV
- Run PHP tooling inside the web container, never on the host: `{{ magento:cache:clean }}`, `{{ composer:install }}`, `{{ bin:phpunit }}`.
- Database: `{{ mysql }}`. `ddev import-db` replaces data, so ask first.
- Use `ddev describe` for URLs and ports, and `ddev logs -s web` for logs. Change PHP with `php_version` in `.ddev/config.yaml`, then `ddev restart` (ask first).
