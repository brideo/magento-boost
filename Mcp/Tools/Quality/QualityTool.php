<?php
/**
 * UpturnStudio_Boost
 */
declare(strict_types=1);

namespace UpturnStudio\Boost\Mcp\Tools\Quality;

use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;
use UpturnStudio\Boost\Mcp\Tool;
use UpturnStudio\Boost\Mcp\ToolContext;
use UpturnStudio\Boost\Support\ToolException;

/**
 * UpturnStudio_Boost
 *
 * Shared helpers for the quality tools: path validation (inside the Magento root only),
 * running vendor/bin tools with the current PHP binary under a timeout, and path shortening.
 * Abstract, so the tool registry skips it.
 */
abstract class QualityTool extends Tool
{
    protected static function timeoutProperty(int $default): array
    {
        return ['type' => 'integer', 'description' => "Seconds before the run is killed (default {$default})."];
    }

    /**
     * The process timeout: a little under the tool-call timeout so we can still report.
     * ToolExecutor uses the "timeout" argument (or boost.json mcp.timeout) for the whole call.
     */
    protected function processTimeout(array $arguments, ToolContext $context, int $default): int
    {
        $callTimeout = isset($arguments['timeout']) && is_numeric($arguments['timeout'])
            ? max(1, (int) $arguments['timeout'])
            : $context->config->toolTimeout();
        return max(5, min($default, $callTimeout) - 5);
    }

    /**
     * Validate user-supplied paths: must exist and resolve inside the Magento root.
     *
     * @return string[] paths relative to the Magento root
     */
    protected function resolvePaths(array $paths, ToolContext $context): array
    {
        if ($paths === []) {
            throw new ToolException('Pass at least one path (file or directory relative to the Magento root).');
        }
        $root = (string) realpath($context->project->root());
        $resolved = [];
        foreach ($paths as $path) {
            $absolute = str_starts_with($path, '/') ? $path : $root . '/' . $path;
            $real = realpath($absolute);
            if ($real === false) {
                throw new ToolException("Path not found: {$path}");
            }
            if ($real !== $root && !str_starts_with($real, $root . '/')) {
                throw new ToolException("Path is outside the Magento root: {$path}");
            }
            $resolved[] = $real === $root ? '.' : substr($real, strlen($root) + 1);
        }
        return array_values(array_unique($resolved));
    }

    protected function binary(ToolContext $context, string $name): string
    {
        $file = $context->project->vendorDir() . '/bin/' . $name;
        if (!is_file($file)) {
            throw new ToolException("vendor/bin/{$name} is not installed. Install it with: "
                . $context->project->environment()->composerCommand('require --dev ' . $this->packageFor($name)));
        }
        return $file;
    }

    private function packageFor(string $bin): string
    {
        return match ($bin) {
            'phpcs', 'phpcbf' => 'magento/magento-coding-standard',
            'phpstan' => 'phpstan/phpstan bitexpert/phpstan-magento phpstan/extension-installer',
            'php-cs-fixer' => 'friendsofphp/php-cs-fixer',
            'rector' => 'rector/rector',
            'phpunit' => 'phpunit/phpunit',
            default => $bin,
        };
    }

    /**
     * Run a command; returns exit code, stdout, stderr and whether it timed out. Never throws on
     * a non-zero exit (linters exit 1/2 when they find something).
     *
     * @param string[] $command
     * @return array{exit: ?int, stdout: string, stderr: string, timed_out: bool, seconds: float}
     */
    protected function run(array $command, string $cwd, int $timeout, array $env = []): array
    {
        $process = new Process($command, $cwd, $env + ['NO_COLOR' => '1'], null, $timeout);
        $started = microtime(true);
        $timedOut = false;
        try {
            $process->run();
        } catch (ProcessTimedOutException) {
            $timedOut = true;
        }
        return [
            'exit' => $process->getExitCode(),
            'stdout' => (string) $process->getOutput(),
            'stderr' => (string) $process->getErrorOutput(),
            'timed_out' => $timedOut,
            'seconds' => round(microtime(true) - $started, 1),
        ];
    }

    /** The PHP binary running this tool (the Herd-isolated / container PHP the server was started with). */
    protected function php(): string
    {
        return PHP_BINARY;
    }

    protected function relative(string $path, ToolContext $context): string
    {
        $path = str_replace('/./', '/', $path);
        $root = rtrim((string) realpath($context->project->root()), '/') . '/';
        $plain = rtrim($context->project->root(), '/') . '/';
        foreach ([$root, $plain] as $prefix) {
            if (str_starts_with($path, $prefix)) {
                return substr($path, strlen($prefix));
            }
        }
        return $path;
    }

    protected function truncate(string $text, int $max): string
    {
        $text = trim($text);
        return strlen($text) > $max ? substr($text, 0, $max) . '... [truncated]' : $text;
    }

    /** Last lines of tool output for diagnosing a failed run. */
    protected function tail(string $text, int $lines = 15): string
    {
        $all = preg_split('/\R/', trim($text)) ?: [];
        return implode("\n", array_slice($all, -$lines));
    }
}
