<?php
/**
 * UpturnStudio_Boost
 */
declare(strict_types=1);

namespace UpturnStudio\Boost\Mcp;

use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;

/**
 * UpturnStudio_Boost
 *
 * Runs each tools/call in a fresh PHP process (`magento-boost execute-tool <name> <base64>`),
 * as Laravel Boost does. This matters even more for Magento: code edits, di.xml changes,
 * setup:upgrade, config changes and regenerated generated/ code are all picked up without
 * restarting the MCP server, and one tool's fatal error cannot kill the server.
 *
 * Set "mcp": {"isolation": false} in boost.json (or BOOST_ISOLATION=0) to run tools in the
 * server process instead - faster, but stale after code changes.
 */
class ToolExecutor
{
    public function __construct(
        private readonly ToolContext $context,
        private readonly ToolRegistry $registry,
        private readonly string $boostBinary
    ) {
    }

    public function execute(string $name, array $arguments): ToolResult
    {
        $tool = $this->registry->get($name);
        if ($tool === null) {
            return ToolResult::error("Tool [{$name}] not found or not enabled.");
        }
        if (!$this->context->config->isolation()) {
            return self::runInProcess($tool, $arguments, $this->context);
        }

        $timeout = $this->context->config->toolTimeout();
        if (isset($arguments['timeout']) && is_numeric($arguments['timeout'])) {
            $timeout = max(1, (int) $arguments['timeout']);
        }
        $process = new Process(
            [PHP_BINARY, $this->boostBinary, 'execute-tool', $name, base64_encode((string) json_encode($arguments))],
            $this->context->project->root(),
            ['BOOST_MAGENTO_ROOT' => $this->context->project->root()],
            null,
            $timeout
        );
        try {
            $process->run();
        } catch (ProcessTimedOutException) {
            return ToolResult::error("Tool execution timed out after {$timeout} seconds.");
        }
        $output = trim($process->getOutput());
        // The JSON result is always the last line; anything before it is stray output.
        $lines = preg_split('/\R/', $output) ?: [];
        $last = (string) end($lines);
        $decoded = json_decode($last, true);
        if (is_array($decoded) && array_key_exists('isError', $decoded)) {
            return ToolResult::fromArray($decoded);
        }
        $stderr = trim($process->getErrorOutput());
        return ToolResult::error(
            'Tool process failed (exit ' . $process->getExitCode() . '): '
            . mb_substr(trim($stderr . "\n" . $output), 0, 4000)
        );
    }

    public static function runInProcess(Tool $tool, array $arguments, ToolContext $context): ToolResult
    {
        $level = ob_get_level();
        ob_start();
        try {
            $result = ToolResult::from($tool->handle($arguments, $context));
        } catch (\UpturnStudio\Boost\Support\ToolException $e) {
            $result = ToolResult::error($e->getMessage());
        } catch (\Throwable $e) {
            $result = ToolResult::error(get_class($e) . ': ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine());
        } finally {
            while (ob_get_level() > $level) {
                ob_end_clean();
            }
        }
        return $result;
    }
}
