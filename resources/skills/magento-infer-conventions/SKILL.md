---
name: magento-infer-conventions
description: Study this Magento codebase's custom modules and themes to infer its real conventions (namespaces, DI style, plugins vs preferences, repositories vs collections, ViewModels vs blocks, patch style, test layout, frontend patterns) and record the durable ones as project rules in .ai/rules. Use only when the user asks to infer, learn, document or record the project's conventions or coding standards.
when: always
---
# Infer Magento project conventions

Goal: a short set of rules in `.ai/rules/` that make your future code look like the team's code. Record what the code *consistently does*, not what Magento recommends in general (the guidelines already cover that).

## 1. Survey (read, don't write)
List the custom code first:
- Modules: `app/code/*/*` and project-owned composer packages (the `application-info` MCP tool lists custom modules).
- Themes: `app/design/frontend/*/*`.
Pick 3–5 representative modules (largest, most recent by git log, most edited) and read across them.

## 2. Checklist — look for consistent answers
**Structure**
- Vendor namespace(s) and module naming; is there a shared "Core"/"Base" module others depend on?
- Folder conventions: `Model/` vs `Service/`, `ViewModel/`, `Api/` + `Api/Data/` usage, `Plugin/` naming (`Plugin/<Subject>Plugin` vs `Plugin/<Area>/...`).
- `composer.json` per module? `README.md`? license headers / file docblocks?

**PHP & DI**
- Constructor promotion + `readonly`, or classic properties?
- Service contracts and repositories for custom entities, or resource models/collections used directly?
- Plugins vs preferences vs observers — which does the team reach for? Do plugins use `before`/`after` or `around`?
- Logging: `Psr\Log\LoggerInterface` directly, a virtual-typed custom logger, or a custom handler/file?
- Config access: a dedicated `Config` class wrapping `ScopeConfigInterface` per module?
- Exceptions, return types, `final` classes, strict types.

**Data**
- `db_schema.xml` + whitelist committed? Data patch naming (`Add<Thing>Attribute`), revertable patches, EAV attribute patches.

**Frontend**
- Hyvä: Alpine component style (`x-data="initFoo()"` functions vs `Alpine.data`), ViewModel usage, Tailwind classes vs custom CSS, compat module naming.
- Luma: RequireJS mixins vs widget overrides, `x-magento-init` vs `data-mage-init`, LESS structure.
- Template escaping style (`$escaper->escapeHtml()` everywhere?), translation style.

**Tests & quality**
- Unit tests present? Naming and location (`Test/Unit/...`), mocks vs stubs, integration tests.
- phpcs / phpstan / php-cs-fixer config files and their levels.

## 3. Record
For each convention that is (a) followed consistently and (b) not obvious from a single file:
@if(mcp)
- Call `record-rule` with a precise glob (`app/code/Acme/*/Plugin/**`, `app/design/frontend/Acme/**/*.phtml`), a specific title, and a 1–3 line note.
@else
- Add it to `.ai/rules/<area>.md` with `paths:` frontmatter listing the glob, then run `{{ boost:index-rules }}`.
@endif
- Record 5–15 rules total. Skip anything inconsistent across modules — ask the user which variant is preferred instead.
- Never record secrets, one-off fixes, or generic Magento best practice.

## 4. Report
Summarise the rules recorded and list the inconsistencies you found as questions for the user.
