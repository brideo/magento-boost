---
when: always
order: 31
description: Developer vs production mode and compiled DI differences
---
# Deploy mode
- This project runs in {{ mode }} mode. Check with `{{ magento:deploy:mode:show }}`. A `MAGE_MODE` environment variable overrides env.php.
- Developer mode: classes in `generated/` are created on first use, static files are served on demand, errors are shown, and `var/log/debug.log` is written only when `{{ magento:setup:config:set --enable-debug-logging=true }}` is set.
- Production mode: nothing is generated at runtime. Code, di.xml or constructor changes need `{{ magento:setup:di:compile }}`, and frontend asset changes need `{{ magento:setup:static-content:deploy }}`, before they work.
- Compiled DI is not tied to the mode. When `generated/metadata/global.php` exists, Magento runs on the compiled config, even in developer mode, and ignores di.xml edits until you recompile or delete `generated/metadata`. Check this when "my di.xml change does nothing".
- Don't switch modes (`deploy:mode:set`) or run `setup:di:compile` / `setup:static-content:deploy` on a shared environment without approval.
@if(mode:production)
- This environment is in production mode: don't edit code here. Make changes in a development environment and deploy them.
@endif
