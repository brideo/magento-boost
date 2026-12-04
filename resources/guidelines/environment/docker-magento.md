---
when: env:docker-magento
order: 80
description: docker-magento (markshust) commands
---
# docker-magento
- Magento lives in `src/`. The helper scripts in the repository root `bin/` must be run from that root, not from `src/`.
- Use the helpers, never host PHP: `{{ magento:cache:clean }}`, `{{ composer:install }}`, `{{ mysql }}`. For non-interactive commands use `bin/clinotty <cmd>`.
- Other helpers: `bin/start`, `bin/stop`, `bin/xdebug enable|disable`, `bin/log`. Use `bin/bash` only for the user.
