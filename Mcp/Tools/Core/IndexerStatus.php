<?php
/**
 * UpturnStudio_Boost
 */
declare(strict_types=1);

namespace UpturnStudio\Boost\Mcp\Tools\Core;

use Magento\Framework\Indexer\ConfigInterface as IndexerConfig;
use Magento\Framework\Indexer\IndexerRegistry;
use UpturnStudio\Boost\Mcp\ToolContext;
use UpturnStudio\Boost\Support\ToolException;

/**
 * UpturnStudio_Boost
 *
 * Indexer state like indexer:status, plus the mview changelog backlog counted with one
 * COUNT(DISTINCT) per changelog table (IndexerStatusCommand loads every changed id instead).
 */
class IndexerStatus extends CoreTool
{
    public function name(): string
    {
        return 'indexer-status';
    }

    public function description(): string
    {
        return 'Show Magento indexers: status (valid / invalid "reindex required" / working), mode (Update on Save or Update by '
            . 'Schedule), mview changelog backlog, last updated, and the view subscription status. Use it when prices, stock, '
            . 'search results or category listings look stale, or after changing data with SQL. Suggests the command to fix problems; '
            . 'never reindexes itself.';
    }

    public function properties(): array
    {
        return [
            'indexer' => ['type' => 'string', 'description' => 'Indexer id or substring, e.g. "catalog_product_price".'],
            'only_problems' => ['type' => 'boolean', 'description' => 'Only invalid, working or backlogged indexers (default false).'],
        ];
    }

    public function handle(array $arguments, ToolContext $context): string|array
    {
        $om = $context->magento('global');
        $filter = $this->string($arguments, 'indexer');
        $onlyProblems = $this->bool($arguments, 'only_problems');
        $registry = $om->get(IndexerRegistry::class);
        $db = $context->database();
        $env = $context->project->environment();

        $rows = [];
        foreach (array_keys((array) $om->get(IndexerConfig::class)->getIndexers()) as $id) {
            if (!self::matches((string) $id, $filter)) {
                continue;
            }
            try {
                $indexer = $registry->get((string) $id);
            } catch (\Throwable $e) {
                $rows[] = ['id' => $id, 'error' => $e->getMessage()];
                continue;
            }
            $status = (string) $indexer->getStatus();
            $row = [
                'id' => (string) $id,
                'title' => (string) $indexer->getTitle(),
                'status' => $status === 'valid' ? 'ready' : ($status === 'invalid' ? 'reindex required' : $status),
                'mode' => $indexer->isScheduled() ? 'schedule' : 'save',
                'updated' => $indexer->getLatestUpdated() ?: null,
            ];
            if ($indexer->isScheduled()) {
                try {
                    $view = $indexer->getView();
                    $state = $view->getState();
                    $changelog = $view->getChangelog();
                    $table = $db->table($changelog->getName());
                    $backlog = (int) ($db->select(
                        'SELECT COUNT(DISTINCT ' . $changelog->getColumnName() . ') AS c FROM ' . $table . ' WHERE version_id > ?',
                        [(int) $state->getVersionId()]
                    )[0]['c'] ?? 0);
                    $row['backlog'] = $backlog;
                    $row['view_status'] = (string) $state->getStatus();
                    $row['view_updated'] = $state->getUpdated() ?: null;
                } catch (\Throwable $e) {
                    $row['backlog'] = 'unknown: ' . $e->getMessage();
                }
            }
            $problem = $status !== 'valid' || (is_int($row['backlog'] ?? null) && $row['backlog'] > 0) || ($row['view_status'] ?? 'idle') !== 'idle';
            if ($onlyProblems && !$problem) {
                continue;
            }
            if ($status === 'invalid') {
                $row['fix'] = $env->magentoCommand("indexer:reindex {$id}");
            } elseif ($status === 'working') {
                $row['fix'] = 'If no reindex is actually running (crashed): ' . $env->magentoCommand("indexer:reset {$id}") . ', then reindex';
            } elseif (is_int($row['backlog'] ?? null) && $row['backlog'] > 0) {
                $row['fix'] = 'Processed by cron job indexer_update_all_views (group index) - check cron-jobs if it does not drain';
            }
            $rows[] = array_filter($row, static fn ($v) => $v !== null);
        }
        if ($rows === [] && !$onlyProblems) {
            throw new ToolException('No indexer matches "' . $filter . '".');
        }
        return [
            'indexers' => $rows,
            'message' => $rows === [] ? 'All indexers are valid with no backlog.' : null,
        ];
    }
}
