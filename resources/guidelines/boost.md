---
when: always
order: 10
description: How to use the Magento Boost MCP tools, project rules and the CLI
---
# Magento Boost
@if(mcp)

## Tools
- Magento Boost is an MCP server with tools built for this application. Prefer them over reading vendor XML by hand or guessing — they return the merged, area-aware result Magento actually uses.
- Start unfamiliar tasks with `application-info` (edition, versions, mode, backends, themes, modules).
- Errors: `last-error` for the newest backend exception or `var/report` page, `read-log-entries` for `var/log/*.log`.
@if(browser_logs)
- `browser-logs` returns JavaScript console errors captured from the storefront in developer mode. Only recent entries are relevant.
@endif
- Database: `database-schema` (summary first, then `filter`) before writing db_schema.xml, patches or SQL; `database-query` for read-only SQL instead of writing scripts.
- Use `get-absolute-url` before sharing a storefront or admin URL with the user.
@if(php_eval)
- `php-eval` runs PHP with the ObjectManager in a chosen area. Use it for quick inspection only; it is not a sandbox. Never create or change data with it without explicit approval.
@endif

## Searching Documentation
- Use `search-docs` before changes that depend on Magento, Mage-OS, Adobe Commerce or Hyvä APIs, configuration or version-specific behaviour. Skip it for copy-only edits. Reuse results already in context.
- Pass multiple short topic queries: `['plugin sortOrder', 'around plugin']`. Don't add the product name or version to queries — the installed versions are applied automatically.
@endif

## Project Rules
- This project may keep committed rules in `.ai/rules`. Before you plan or edit, open `.ai/rules/index.md` (it maps file globs to rule files), read every rule file whose glob matches the paths in scope, and follow them. If `.ai/rules` does not exist, continue without it.
@if(mcp)
- Only call `record-rule` when the user explicitly asks you to record or remember a rule.
@endif

## Magento CLI
- Run `{{ magento:list }}` to discover commands and `{{ magento:<command> --help }}` for options. Run commands from the project root.
@if(n98)
- `n98-magerun2` is available ({{ bin:n98-magerun2 sys:info }}, `config:store:get`, `dev:console`) — prefer core `bin/magento` commands when both exist.
@endif
