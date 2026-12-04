---
when: env:lando
order: 80
description: Lando commands
---
# Lando
- Run PHP tooling inside the appserver container: `{{ magento:cache:clean }}`, `{{ composer:install }}`, `{{ mysql }}`.
- Use `lando info` for services and URLs. `lando db-import` replaces data, so ask first.
