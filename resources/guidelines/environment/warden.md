---
when: env:warden
order: 80
description: Warden commands
---
# Warden
- Run PHP tooling inside the php-fpm container, never on the host: `{{ magento:cache:clean }}`, `{{ composer:install }}`, `{{ bin:phpunit }}`.
- Always pass `-T` to `warden env exec` when running non-interactively. `warden shell` is for the user, not for you.
- Database: `{{ mysql }}`. Imports (`warden db import < dump.sql`) replace data, so ask first.
- Start or stop the stack with `warden env up` / `warden env down`. Read logs with `warden env logs --tail 100 php-fpm`.
