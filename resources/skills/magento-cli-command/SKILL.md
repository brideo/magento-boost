---
name: magento-cli-command
description: Add a bin/magento console command to a Magento 2 module - Symfony Command class, di.xml registration, Proxies so bin/magento stays fast and cannot break, area code and store emulation, input options, progress output, exit codes, locking and tests. Use when the user asks for a CLI command, a bin/magento command, a console command, a maintenance or import/export script, or a one-off task to run from the shell.
when: always
---
# bin/magento command

## 1. Check it does not exist
@if(mcp)
- `module-info` (`module`) lists the commands a module registers (di.xml item names). Core already covers most needs: `indexer:*`, `cache:*`, `cron:run`, `queue:consumers:start`, `catalog:images:resize`, `config:set`/`config:show`, `customer:hash:upgrade`.
@endif
- Run `{{ magento:list <namespace> }}` to see the commands in a namespace.

## 2. Command class (`Console/Command/ExportOrders.php`)
```php
<?php
declare(strict_types=1);

namespace Vendor\Module\Console\Command;

use Magento\Framework\App\Area;
use Magento\Framework\App\State;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Lock\LockManagerInterface;
use Magento\Store\Model\App\Emulation;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\ProgressBar;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Vendor\Module\Model\OrderExporter;

class ExportOrders extends Command
{
    private const LOCK = 'vendor_module_export_orders';

    public function __construct(
        private readonly State $state,
        private readonly Emulation $emulation,
        private readonly LockManagerInterface $locker,
        private readonly OrderExporter $exporter, // a Proxy via di.xml
        ?string $name = null
    ) {
        parent::__construct($name);
    }

    protected function configure(): void
    {
        $this->setName('vendor:export:orders')
            ->setDescription('Export orders created since a date to the ERP')
            ->addArgument('since', InputArgument::REQUIRED, 'ISO date, e.g. 2026-01-01')
            ->addOption('store', 's', InputOption::VALUE_REQUIRED, 'Store view code', 'default')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Report only, send nothing');
        parent::configure();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            $this->state->setAreaCode(Area::AREA_ADMINHTML);
        } catch (LocalizedException) {
            // already set by another command in this process
        }
        if (!$this->locker->lock(self::LOCK, 0)) {
            $output->writeln('<error>Another export is running.</error>');
            return Command::FAILURE;
        }
        $storeId = $this->exporter->storeId((string) $input->getOption('store'));
        $this->emulation->startEnvironmentEmulation($storeId, Area::AREA_FRONTEND, true);
        try {
            $ids = $this->exporter->findIds(new \DateTimeImmutable((string) $input->getArgument('since')));
            $bar = new ProgressBar($output, count($ids));
            foreach (array_chunk($ids, 100) as $chunk) {
                $this->exporter->export($chunk, (bool) $input->getOption('dry-run'));
                $bar->advance(count($chunk));
            }
            $bar->finish();
            $output->writeln(sprintf("\n<info>Exported %d orders.</info>", count($ids)));
            return Command::SUCCESS;
        } catch (\Throwable $e) {
            $output->writeln('<error>' . $e->getMessage() . '</error>');
            return Command::FAILURE;
        } finally {
            $this->emulation->stopEnvironmentEmulation();
            $this->locker->unlock(self::LOCK);
        }
    }
}
```
Rules:
- Name commands `vendor:noun:verb` in lower case, with the project's vendor prefix.
- **Constructors must be cheap and must not throw.** Every command is constructed on *every* `bin/magento` call, including `setup:upgrade`. A constructor that hits the DB, config or an API breaks the whole CLI. Inject heavy services as Proxies (step 3), and never read config in the constructor or in `configure()`.
- Put the work in a service (`Model/OrderExporter`) so cron, queue consumers and tests reuse it. The command only parses input and prints output.
- Return `Command::SUCCESS` or `Command::FAILURE` (or `Command::INVALID` for bad input). Validate arguments early with a clear message.
- Write through `$output` (`<info>`, `<comment>`, `<error>`; detail only when `$output->isVerbose()`). Never `echo`.
- Process in batches: set a page size on SearchCriteria or the collection and `clear()` between pages. Never load everything at once.
- Ask for confirmation (`QuestionHelper`), or require a `--force` flag, before destructive operations.

## 3. Register (`etc/di.xml`, global)
```xml
<type name="Magento\Framework\Console\CommandListInterface">
    <arguments>
        <argument name="commands" xsi:type="array">
            <item name="vendor_export_orders" xsi:type="object">Vendor\Module\Console\Command\ExportOrders</item>
        </argument>
    </arguments>
</type>
<type name="Vendor\Module\Console\Command\ExportOrders">
    <arguments>
        <argument name="exporter" xsi:type="object">Vendor\Module\Model\OrderExporter\Proxy</argument>
    </arguments>
</type>
```

## 4. Areas and stores
- The CLI starts with no area: anything touching prices, URLs, design, emails, translations or area-specific plugins fails with "Area code is not set".
  - Call `setAreaCode()` once at the start of `execute()`.
  - `adminhtml` suits admin-like saves, `frontend` reproduces storefront behaviour, `crontab` matches cron.
- `State::emulateAreaCode($area, $callback)` only switches the area code. It does not load `etc/<area>/di.xml`, design or translations.
- Emulate a store for store-specific output (URLs, emails, prices in store currency) with `Emulation::startEnvironmentEmulation($storeId, $area, true)`, and stop it in `finally`.
- Pass store ids explicitly to repositories and config reads. There is no "current store" in the CLI.

## 5. Make it appear and run it
```bash
{{ magento:cache:clean config }}
{{ magento:vendor:export:orders 2026-01-01 --dry-run -v }}
```
- New commands and their Proxies are only available in production mode after `{{ magento:setup:di:compile }}`.
- Unit-test the service. Test the command with Symfony's `CommandTester`:
  ```php
  $tester = new \Symfony\Component\Console\Tester\CommandTester($command);
  $tester->execute(['since' => '2026-01-01', '--dry-run' => true]);
  self::assertSame(\Symfony\Component\Console\Command\Command::SUCCESS, $tester->getStatusCode());
  ```
@if(mcp)
- If `bin/magento` itself breaks after adding a command, check `last-error`: a constructor exception is the usual cause.
@endif

## 6. Scheduled or long-running work
- On a schedule: add a cron job (`etc/crontab.xml`) that calls the same service. Don't shell out to bin/magento from cron.
- Triggered by user actions: publish a message queue message and process it in a consumer (`queue_consumer.xml`). Don't loop in a CLI command.
- Imports and exports: stream input files, process in transactions per batch, and log per-row failures instead of aborting the whole run.
