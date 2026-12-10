# Magento Boost

A Magento port of [Laravel Boost](https://github.com/laravel/boost): it gives AI coding agents (Claude Code, Codex, Cursor, Copilot, Gemini CLI, Junie, Kiro, OpenCode, Zed) the context they need to write good Magento code.

It works on **Magento Open Source**, **Mage-OS** and **Adobe Commerce** (on-prem and Cloud), 2.4.6+ and PHP 8.2–8.5, with **Hyvä**, **Luma** and **Breeze** storefronts. Everything is detected automatically.

Boost has three parts:

| Part | What it does |
|---|---|
| **AI guidelines** | Short, version-aware rules written into `CLAUDE.md` / `AGENTS.md` / `GEMINI.md`. They cover Magento core, your edition (Mage-OS / Adobe Commerce / Cloud / B2B), your frontend (Hyvä / Luma / Breeze), GraphQL and REST, testing, code quality and your dev environment. Commands are written for your setup: `ddev magento …`, `warden env exec -T php-fpm bin/magento …` or `herd php bin/magento …`. |
| **Agent skills** | Longer guides the agent loads only when it needs them: module development, plugins, declarative schema, Hyvä compat modules, Alpine components, RequireJS mixins, GraphQL and REST endpoints, integration tests, Cloud deploys, upgrades and more. |
| **MCP server** | A local stdio MCP server with Magento introspection tools. Run `bin/magento boost:mcp` from your agent; `magento-boost tools` prints the full list. |

## Install

```bash
composer require --dev upturnstudio/magento-boost
bin/magento module:enable UpturnStudio_Boost
bin/magento setup:upgrade
bin/magento boost:install
```

The same commands are also available without bootstrapping Magento, through `vendor/bin/magento-boost install` (or `php app/code/UpturnStudio/Boost/bin/magento-boost` when the module lives in `app/code`). Use that when `bin/magento` itself is broken, or before the module is enabled.

The installer finds your agents and asks:
- which features to install (guidelines, skills, MCP)
- which third-party guidelines and skills to include
- which agents to configure

It then writes:
- guidelines between `<magento-boost-guidelines>` tags, leaving your own content outside the tags untouched
- skills into each agent's skills folder (`.claude/skills`, `.agents/skills`, `.cursor/skills`, `.github/skills`, …)
- the `magento-boost` server into each agent's MCP config (`.mcp.json`, `.codex/config.toml`, `.cursor/mcp.json`, `.vscode/mcp.json`, `.junie/mcp/mcp.json`, `opencode.json`, `.zed/settings.json`, …), merged with what is already there
- `boost.json`, which records your choices

Non-interactive: `bin/magento boost:install -n --agents=claude_code,cursor`.

Keep the guidelines up to date after `composer update`:

```json
"scripts": { "post-update-cmd": ["@php bin/magento boost:update"] }
```

## How the MCP server runs

Like `php artisan boost:mcp`, agents launch the server with `bin/magento boost:mcp`, and every Boost command a guideline or skill tells the agent to run is written as `bin/magento boost:<command>`.

Each tool call runs in a **fresh PHP process**, as in Laravel Boost, through the module's standalone `magento-boost` binary, which needs only Composer's autoloader. Tools that need the application bootstrap it with the right area. Code changes, `di.xml` edits, `setup:upgrade` and regenerated `generated/` code take effect without restarting the agent, and a fatal error in one tool can't take the server down.

Containerised environments run the server inside the container:
- Warden: `warden env exec -T php-fpm php …`
- DDEV: `ddev exec --raw php …`
- docker-magento: `docker compose exec -T phpfpm php …`
- Lando: `lando php …`

Herd sites isolated to a PHP version use the absolute path to that PHP binary.

### Standalone mode

`bin/magento` bootstraps all of Magento, so a DI compile error or a fatal error in a third-party module stops `bin/magento boost:mcp` from starting, which is when an agent most needs `last-error`, the logs and the database. To launch the server without Magento instead, set `"mcp": {"standalone": true}` in `boost.json` (or `BOOST_STANDALONE=1`) and run `bin/magento boost:install --mcp`. Boost also uses the standalone binary automatically while `UpturnStudio_Boost` is not enabled.

## Laravel Boost → Magento Boost

| Laravel Boost | Magento Boost |
|---|---|
| `php artisan boost:install` / `boost:update` / `boost:mcp` | `bin/magento boost:install` / `boost:update` / `boost:mcp`, also available without Magento as `magento-boost install` / `update` / `mcp` |
| `application-info` | `application-info`: edition, versions, mode, compiled DI, backends, themes and active theme per store, custom modules |
| `database-schema`, `database-query`, `database-connections` | The same three tools, plus which module's `db_schema.xml` declares or extends each table. Results are redacted and run in a read-only transaction that is always rolled back. |
| `last-error`, `read-log-entries` | `var/log/*.log` plus `var/report` error pages |
| `browser-logs` | Storefront console errors in developer mode (Hyvä and Luma), written to `var/log/browser.log` |
| `get-absolute-url` | Store-aware URLs that respect the admin frontName |
| `search-docs` | Installed vendor code first (always the exact version), then Adobe Commerce, Mage-OS and Hyvä docs through Context7 |
| `tinker` (opt-in) | `php-eval` (opt-in, `"php_eval": true` in boost.json). It loads a chosen area and rolls back the database; this is **not a sandbox**. |
| `record-rule`, `.ai/rules` | Same |
| `route:list` / `config:show` tool removal | Magento has no CLI for these, so Boost provides tools: `di-inspect`, `plugin-list`, `event-observers`, `config-get`, `routes`, `webapi-routes`, `graphql-schema`, `layout-*`, `resolve-view-file`, `frontend-themes`, `hyva-compat-coverage`, `eav-attributes`, `cron-jobs`, `indexer-status`, `cache-status`, `store-scopes`, … |
| Blade guidelines with `$assist` | Markdown with `@if(hyva && magento>=2.4.7)` blocks and `{{ magento:cache:clean }}` placeholders. Templates **cannot run PHP**, so third-party guidelines are safe to render. |

## Customising

- **Your own guidelines**: `.ai/guidelines/*.md` are added first. A file at the same path as a built-in guideline replaces it (for example `.ai/guidelines/hyva/core.md`); an empty file disables it.
- **Your own skills**: `.ai/skills/<name>/SKILL.md`.
- **Third-party packages and modules**: ship `resources/boost/guidelines/*.md` and `resources/boost/skills/<name>/SKILL.md`. They are offered during install for direct composer dependencies and `app/code` modules.
- **Your own MCP tools**: extend `UpturnStudio\Boost\Mcp\Tool` and list the class in `boost.json` under `"mcp": {"include": ["Vendor\\Module\\Boost\\MyTool"]}`.
- **`boost.json` settings**:

  ```json
  {
      "purpose": "B2B spare parts store for ...",
      "mcp": { "exclude": ["php-eval"], "timeout": 180, "isolation": true },
      "php_eval": false,
      "browser_logs": true,
      "guidelines_exclude": ["luma/core"],
      "skills_exclude": ["magento-mftf"]
  }
  ```

### Template conditions

Conditions are used in `when:` frontmatter and in `@if()` blocks:

- **Features chosen at install:** `mcp`, `skills`, `php_eval`, `browser_logs`, `tests`.
- **Edition and platform:** `edition:mage-os|adobe-commerce|magento-open-source`, `cloud`, `b2b`.
- **Frontend:** `hyva`, `luma`, `breeze`, `hyva-checkout`.
- **Packages and modules:**
  - `package:vendor/name` (optionally with a version, e.g. `package:vendor/name>=1.2`)
  - `direct:vendor/name`
  - `module:Magento_GraphQl`
- **Versions:** `magento>=2.4.7`, `php>=8.3`, `hyva>=1.4`, `mage-os>=2.0`.
- **Environment and mode:** `env:warden|ddev|herd|docker-magento|lando|valet|native`, `mode:developer`.
- **Files and binaries:** `file:path`, `bin:phpstan`.
- **Combining:** use `&&`, `||` and `!`.

### Template placeholders

- **Commands:** `{{ magento:<args> }}`, `{{ composer:<args> }}`, `{{ bin:phpunit <args> }}`, `{{ php:<args> }}`, `{{ boost:<command> }}` (renders `bin/magento boost:<command>` for your environment), `{{ mysql }}`.
- **Values:** `{{ magento_version }}`, `{{ mage_os_version }}`, `{{ hyva_version }}`, `{{ edition }}`, `{{ environment }}`, `{{ mode }}`, `{{ purpose }}`.

## Roadmap

- **Den support.** Detect [Den](https://github.com/swiftotter/den), SwiftOtter's fork of Warden, and render its commands. Detection and command prefixes should mirror Warden's in `Support/Environment.php`; check Den's project marker and env variable names before copying them.
- **docker-magento `bin/` helpers.** Render docker-magento commands through the project's own helper scripts (`bin/magento`, `bin/composer`, `bin/cli`) instead of raw `docker compose exec -T phpfpm …`, so they match docker-magento's own AGENTS.md.

## Security

- **Development only.** The browser-logs endpoint and script exist only in developer mode.
- **No secrets returned.** `env.php` credentials and keys, encrypted config values, password/token columns and credential-looking config paths are masked in every tool.
- **Read-only database access.** `database-query` checks the SQL against a read-only allow-list, then runs it in a `READ ONLY` transaction that is always rolled back, with a time limit and a row cap.
- **Nothing leaves the machine except `search-docs`.** It sends only library ids and your query text, never project data.

## Testing

```bash
cd dev/tests/unit && ../../../vendor/bin/phpunit -c phpunit.xml.dist ../../../app/code/UpturnStudio/Boost/Test/Unit
magento-boost execute-tool database-schema --pretty --json '{"filter":"sales_order"}'
```

License: MIT.
