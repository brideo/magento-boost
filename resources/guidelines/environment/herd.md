---
when: env:herd
order: 80
description: Laravel Herd commands
---
# Laravel Herd
- PHP is isolated per site. Use `{{ magento:cache:clean }}` and `{{ composer:install }}`, never bare `php` or `composer`: they may run a different PHP version.
- The site is served at `https://<site>.test`. Never start a web server.
- MySQL and Redis run as Herd services on 127.0.0.1. OpenSearch is not a Herd service: if every page returns 500, check that the OpenSearch container is running.
