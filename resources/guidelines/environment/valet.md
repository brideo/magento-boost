---
when: env:valet
order: 80
description: Laravel Valet commands
---
# Laravel Valet
- Use the PHP version the site is isolated to (`valet which-php`): `{{ magento:cache:clean }}`, `{{ composer:install }}`.
- The site is served at `https://<site>.test`. Never start a web server. MySQL, Redis and OpenSearch run as local services (Homebrew or Docker).
