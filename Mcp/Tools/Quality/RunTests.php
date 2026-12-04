<?php
/**
 * UpturnStudio_Boost
 */
declare(strict_types=1);

namespace UpturnStudio\Boost\Mcp\Tools\Quality;

use UpturnStudio\Boost\Mcp\ToolContext;
use UpturnStudio\Boost\Support\ToolException;

/**
 * UpturnStudio_Boost
 *
 * Runs a narrow PHPUnit selection (a test file or directory, optionally --filter) with the
 * project's unit or integration phpunit config, from that config's directory (Magento's Allure
 * extension and integration bootstrap resolve paths relative to the CWD), and returns parsed
 * JUnit results.
 *
 * Unit tests do not touch the database. Integration tests install/refresh a sandbox in the
 * separate integration DB from dev/tests/integration/etc/install-config-mysql.php, so they need
 * confirm_integration=true and are refused when that config points at the store's own DB.
 */
class RunTests extends QualityTool
{
    public function name(): string
    {
        return 'run-tests';
    }

    public function description(): string
    {
        return 'Run PHPUnit tests for ONE test file or directory (optionally with a --filter) and get parsed results: counts, failures/errors with file:line and message, PHPUnit notices. '
            . 'suite=unit (default) is fast and never touches the DB. suite=integration needs confirm_integration=true, a configured dev/tests/integration/etc/install-config-mysql.php, '
            . 'and can take 10-30 minutes on first run (sandbox install). Call test-runner-info first if unsure.';
    }

    public function properties(): array
    {
        return [
            'path' => ['type' => 'string', 'description' => 'Test file or directory relative to the Magento root, e.g. app/code/Vendor/Module/Test/Unit/Model/FooTest.php.'],
            'filter' => ['type' => 'string', 'description' => 'PHPUnit --filter pattern (test method or class name regex).'],
            'suite' => ['type' => 'string', 'enum' => ['unit', 'integration'], 'description' => 'Default "unit".'],
            'confirm_integration' => ['type' => 'boolean', 'description' => 'Required for suite=integration: confirms running the slow integration bootstrap against the integration DB.'],
            'include_passed' => ['type' => 'boolean', 'description' => 'Also list passed test names (default false).'],
            'timeout' => self::timeoutProperty(300),
        ];
    }

    public function required(): array
    {
        return ['path'];
    }

    public function shouldRegister(ToolContext $context): bool
    {
        return $context->project->hasBinary('phpunit');
    }

    public function handle(array $arguments, ToolContext $context): string|array
    {
        $path = $this->string($arguments, 'path');
        if ($path === null) {
            throw new ToolException('Pass "path": a test file or test directory. Running a whole suite is refused (Magento suites take hours).');
        }
        [$relative] = $this->resolvePaths([$path], $context);
        if ($relative === '.' || in_array($relative, ['app', 'app/code', 'vendor', 'dev/tests', 'dev/tests/unit', 'dev/tests/integration'], true)
            || preg_match('#^vendor/[^/]+/?$#', $relative)) {
            throw new ToolException("Path {$relative} is too broad; pass a module's Test/Unit (or Test/Integration) directory or a single test file.");
        }
        $suite = $this->string($arguments, 'suite', 'unit');
        $root = rtrim($context->project->root(), '/');

        if ($suite === 'integration') {
            $this->guardIntegration($arguments, $context);
            $dir = $root . '/dev/tests/integration';
            $default = 1800;
        } elseif ($suite === 'unit') {
            if (str_contains($relative, '/Test/Integration') || str_starts_with($relative, 'dev/tests/integration')) {
                throw new ToolException('That path holds integration tests; pass suite=integration (and confirm_integration=true).');
            }
            $dir = $root . '/dev/tests/unit';
            $default = 300;
        } else {
            throw new ToolException('suite must be "unit" or "integration". For api-functional tests see test-runner-info.');
        }
        $config = is_file($dir . '/phpunit.xml') ? $dir . '/phpunit.xml' : $dir . '/phpunit.xml.dist';
        if (!is_file($config)) {
            throw new ToolException('No phpunit.xml(.dist) in ' . $this->relative($dir, $context) . '.');
        }

        $junit = tempnam(sys_get_temp_dir(), 'boost-junit-');
        $command = [
            $this->php(), '-d', 'memory_limit=-1', $this->binary($context, 'phpunit'),
            '-c', $config, '--log-junit', (string) $junit, '--colors=never', '--no-progress',
            '--display-phpunit-notices', '--display-warnings', '--display-deprecations',
        ];
        $filter = $this->string($arguments, 'filter');
        if ($filter !== null) {
            $command[] = '--filter';
            $command[] = $filter;
        }
        $command[] = $root . '/' . $relative;

        $timeout = $this->processTimeout($arguments, $context, $default);
        $run = $this->run($command, $dir, $timeout);
        $xml = is_file((string) $junit) ? (string) file_get_contents((string) $junit) : '';
        if (is_file((string) $junit)) {
            unlink((string) $junit);
        }

        $result = [
            'suite' => $suite,
            'path' => $relative,
            'filter' => $filter,
            'command' => $this->displayCommand($suite, $relative, $filter, $context),
        ];
        if ($run['timed_out']) {
            $result['status'] = 'timed_out';
            $result['message'] = "Killed after {$timeout}s." . ($suite === 'integration' ? ' The first integration run installs Magento into the sandbox; retry with a larger timeout (e.g. 2400).' : '');
            $result['output_tail'] = $this->tail($run['stdout'] . "\n" . $run['stderr'], 20);
            return $result;
        }
        $parsed = $xml !== '' ? $this->parseJunit($xml, $context, $this->bool($arguments, 'include_passed')) : null;
        if ($parsed === null || $parsed['tests'] === 0) {
            $result['status'] = $run['exit'] === 0 ? 'no_tests' : 'error';
            $result['exit_code'] = $run['exit'];
            $result['output_tail'] = $this->tail($run['stdout'] . "\n" . $run['stderr'], 30);
            return $result;
        }
        $result['status'] = ($parsed['failures'] + $parsed['errors']) === 0 ? 'passed' : 'failed';
        $result += $parsed;
        $result += $this->runnerIssues($run['stdout']);
        $result['seconds'] = $run['seconds'];
        return $result;
    }

    private function guardIntegration(array $arguments, ToolContext $context): void
    {
        if (!$this->bool($arguments, 'confirm_integration')) {
            throw new ToolException('Integration tests run the Magento test bootstrap (sandbox install/refresh against the integration DB; first run 10-30 min). '
                . 'Pass confirm_integration=true to proceed.');
        }
        $installConfig = $context->project->path('dev/tests/integration/etc/install-config-mysql.php');
        if (!is_file($installConfig)) {
            throw new ToolException('dev/tests/integration/etc/install-config-mysql.php does not exist. Copy it from install-config-mysql.php.dist and point it at a separate, empty database (never the store DB). See test-runner-info.');
        }
        $settings = TestRunnerInfo::readInstallConfig($installConfig);
        $storeDb = (string) $context->project->envValue('db/connection/default/dbname', '');
        $storeHost = (string) $context->project->envValue('db/connection/default/host', '');
        if ($storeDb !== '' && ($settings['db-name'] ?? '') === $storeDb && $this->sameHost((string) ($settings['db-host'] ?? ''), $storeHost)) {
            throw new ToolException("install-config-mysql.php uses the store database \"{$storeDb}\". The integration bootstrap reinstalls that database - point it at a dedicated test DB.");
        }
    }

    private function sameHost(string $a, string $b): bool
    {
        $normalize = static fn (string $h) => in_array(strtolower(explode(':', $h)[0]), ['localhost', '127.0.0.1', ''], true) ? 'local' : strtolower($h);
        return $normalize($a) === $normalize($b);
    }

    private function parseJunit(string $xml, ToolContext $context, bool $includePassed): ?array
    {
        $previous = libxml_use_internal_errors(true);
        $doc = simplexml_load_string($xml);
        libxml_use_internal_errors($previous);
        if ($doc === false) {
            return null;
        }
        $out = ['tests' => 0, 'assertions' => 0, 'failures' => 0, 'errors' => 0, 'skipped' => 0, 'problems' => []];
        $passed = [];
        foreach ($doc->xpath('//testcase') ?: [] as $case) {
            $out['tests']++;
            $out['assertions'] += (int) $case['assertions'];
            $name = $this->shortClass((string) $case['class']) . '::' . (string) $case['name'];
            $location = $this->relative((string) $case['file'], $context) . ((string) $case['line'] !== '' ? ':' . $case['line'] : '');
            $status = null;
            $node = null;
            foreach (['failure' => 'failures', 'error' => 'errors', 'skipped' => 'skipped'] as $tag => $counter) {
                if (isset($case->{$tag})) {
                    $out[$counter]++;
                    $status = $tag;
                    $node = $case->{$tag};
                    break;
                }
            }
            if ($status === null) {
                $passed[] = $name;
                continue;
            }
            $message = trim((string) $node);
            if ($message === '') {
                $message = (string) ($node['message'] ?? '');
            }
            $at = $this->failureLocation($message, $context) ?? $location;
            // JUnit repeats "Class::method" as the first line and the location as the last: drop both.
            $lines = preg_split('/\R/', $message) ?: [];
            if ($lines !== [] && str_ends_with(trim($lines[0]), '::' . (string) $case['name'])) {
                array_shift($lines);
            }
            while ($lines !== [] && (trim((string) end($lines)) === '' || preg_match('#^\S+\.php:\d+$#', trim((string) end($lines))))) {
                array_pop($lines);
            }
            $message = implode("\n", $lines);
            $out['problems'][] = [
                'status' => $status,
                'test' => $name,
                'at' => $at,
                'message' => $this->truncate($this->stripRoot($message, $context), $status === 'skipped' ? 300 : 2000),
            ];
        }
        $out['problems'] = array_slice($out['problems'], 0, 30);
        if ($out['problems'] === []) {
            unset($out['problems']);
        }
        if ($includePassed) {
            $out['passed_tests'] = array_slice($passed, 0, 300);
        }
        return $out;
    }

    /** PHPUnit notices/warnings/deprecations from the text output (e.g. "No expectations were configured..."). */
    private function runnerIssues(string $stdout): array
    {
        $issues = [];
        if (preg_match('/^(OK|FAILURES!|ERRORS!|OK, but there were issues!).*$/m', $stdout, $m)) {
            $lines = preg_split('/\R/', substr($stdout, (int) strpos($stdout, $m[0]))) ?: [];
            $issues['summary'] = trim(implode(' ', array_slice($lines, 0, 2)));
        }
        $messages = [];
        foreach (preg_split('/\R/', $stdout) ?: [] as $line) {
            $line = trim($line);
            if (str_starts_with($line, '* ') || preg_match('/^\d+\) (Bootstrapping|Test runner|.*extension)/i', $line)) {
                $key = preg_replace('/ for [\\\\A-Za-z0-9_]+\./', ' for <class>.', $line);
                $messages[(string) $key] = ($messages[(string) $key] ?? 0) + 1;
            }
        }
        if ($messages !== []) {
            arsort($messages);
            $list = [];
            foreach (array_slice($messages, 0, 8, true) as $text => $count) {
                $list[] = ($count > 1 ? "{$count}x " : '') . ltrim($text, '* ');
            }
            $issues['runner_issues'] = $list;
            if (str_contains(implode(' ', $list), 'No expectations were configured')) {
                $issues['hint'] = 'Use $this->createStub() for collaborators without expects(); keep createMock() for ones you assert on.';
            }
        }
        return $issues;
    }

    private function failureLocation(string $message, ToolContext $context): ?string
    {
        $root = preg_quote(rtrim($context->project->root(), '/'), '#');
        if (preg_match_all('#' . $root . '/([^\s:]+\.php):(\d+)#', $message, $m, PREG_SET_ORDER)) {
            foreach ($m as $match) {
                if (str_contains($match[1], '/Test/')) {
                    return $match[1] . ':' . $match[2];
                }
            }
            return $m[0][1] . ':' . $m[0][2];
        }
        return null;
    }

    private function stripRoot(string $text, ToolContext $context): string
    {
        return str_replace(rtrim($context->project->root(), '/') . '/', '', $text);
    }

    private function shortClass(string $class): string
    {
        $parts = explode('\\', $class);
        return count($parts) > 3 ? implode('\\', array_slice($parts, -2)) : $class;
    }

    private function displayCommand(string $suite, string $relative, ?string $filter, ToolContext $context): string
    {
        $env = $context->project->environment();
        $filterArg = $filter !== null ? ' --filter ' . escapeshellarg($filter) : '';
        if ($suite === 'unit') {
            return $env->binCommand('phpunit', '-c dev/tests/unit/phpunit.xml.dist --no-extensions' . $filterArg . ' ' . $relative);
        }
        return 'cd dev/tests/integration && ' . $env->phpCommand('-d memory_limit=-1 ../../../vendor/bin/phpunit -c phpunit.xml.dist' . $filterArg . ' ../../../' . $relative);
    }
}
