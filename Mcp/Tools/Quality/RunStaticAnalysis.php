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
 * Runs phpcs (Magento2 standard), phpstan, php-cs-fixer (dry-run) or rector (dry-run) on the
 * given paths and returns compact, normalized results. Never modifies files.
 */
class RunStaticAnalysis extends QualityTool
{
    private const TOOLS = ['phpcs', 'phpstan', 'php-cs-fixer', 'rector'];

    public function name(): string
    {
        return 'run-static-analysis';
    }

    public function description(): string
    {
        return 'Run static analysis on specific paths and get compact, parsed results: phpcs (Magento2 coding standard; errors only unless include_warnings), '
            . 'phpstan (project phpstan.neon or a level), php-cs-fixer (dry-run) or rector (dry-run). Never modifies files. '
            . 'Run it on the files you changed before finishing; severity=10 shows only Adobe Marketplace (EQP) blocking phpcs errors.';
    }

    public function properties(): array
    {
        return [
            'tool' => ['type' => 'string', 'enum' => self::TOOLS, 'description' => 'Default "phpcs".'],
            'paths' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Files or directories relative to the Magento root, e.g. ["app/code/Vendor/Module"].'],
            'include_warnings' => ['type' => 'boolean', 'description' => 'phpcs: include warnings (default false = errors only).'],
            'severity' => ['type' => 'integer', 'description' => 'phpcs: minimum severity 1-10 (10 = Marketplace EQP blocking).'],
            'standard' => ['type' => 'string', 'description' => 'phpcs: standard or ruleset path (default: phpcs.xml(.dist) at the root if present, else Magento2). Use "PHPCompatibility" with php_version.'],
            'php_version' => ['type' => 'string', 'description' => 'phpcs PHPCompatibility testVersion, e.g. "8.2-".'],
            'level' => ['type' => 'string', 'description' => 'phpstan level 0-9 or max (default: from phpstan.neon, else 1).'],
            'include_diff' => ['type' => 'boolean', 'description' => 'php-cs-fixer/rector: include (truncated) diffs (default true).'],
            'limit' => ['type' => 'integer', 'description' => 'Maximum violations returned (default 150).'],
            'timeout' => self::timeoutProperty(300),
        ];
    }

    public function required(): array
    {
        return ['paths'];
    }

    public function handle(array $arguments, ToolContext $context): string|array
    {
        $tool = $this->string($arguments, 'tool', 'phpcs');
        if (!in_array($tool, self::TOOLS, true)) {
            throw new ToolException('Unknown tool "' . $tool . '". Use one of: ' . implode(', ', self::TOOLS));
        }
        $paths = $this->resolvePaths($this->stringList($arguments, 'paths'), $context);
        foreach ($paths as $path) {
            if ($path === '.' || $path === 'vendor' || str_starts_with($path, 'vendor/') || str_starts_with($path, 'generated')) {
                throw new ToolException("Refusing to analyse {$path}: pass your own code (e.g. app/code/Vendor/Module), not the whole project, vendor/ or generated/.");
            }
        }
        $limit = $this->int($arguments, 'limit', 150, 1, 5000);
        $timeout = $this->processTimeout($arguments, $context, 300);

        return match ($tool) {
            'phpcs' => $this->phpcs($arguments, $context, $paths, $limit, $timeout),
            'phpstan' => $this->phpstan($arguments, $context, $paths, $limit, $timeout),
            'php-cs-fixer' => $this->phpCsFixer($arguments, $context, $paths, $limit, $timeout),
            'rector' => $this->rector($arguments, $context, $paths, $limit, $timeout),
        };
    }

    private function phpcs(array $arguments, ToolContext $context, array $paths, int $limit, int $timeout): array
    {
        $root = $context->project->root();
        $standard = $this->string($arguments, 'standard');
        if ($standard === null) {
            foreach (['phpcs.xml', 'phpcs.xml.dist', '.phpcs.xml', '.phpcs.xml.dist'] as $file) {
                if (is_file($root . '/' . $file)) {
                    $standard = $file;
                    break;
                }
            }
        }
        $standard ??= 'Magento2';
        $command = [$this->php(), $this->binary($context, 'phpcs'), '--standard=' . $standard, '--report=json', '-q',
            '--extensions=php,phtml,xml,graphqls,less'];
        $includeWarnings = $this->bool($arguments, 'include_warnings');
        if (!$includeWarnings) {
            $command[] = '--warning-severity=0';
        }
        if (isset($arguments['severity']) && is_numeric($arguments['severity'])) {
            $command[] = '--error-severity=' . $this->int($arguments, 'severity', 5, 1, 10);
        }
        $phpVersion = $this->string($arguments, 'php_version');
        if ($phpVersion !== null) {
            if (!preg_match('/^\d+\.\d+(-(\d+\.\d+)?)?$/', $phpVersion)) {
                throw new ToolException('php_version must look like "8.2-" or "8.2-8.4".');
            }
            $command[] = '--runtime-set';
            $command[] = 'testVersion';
            $command[] = $phpVersion;
        }
        $run = $this->run(array_merge($command, $paths), $root, $timeout);
        if ($run['timed_out']) {
            throw new ToolException("phpcs timed out after {$timeout}s; pass fewer/narrower paths or a larger timeout.");
        }
        $json = json_decode($run['stdout'], true);
        if (!is_array($json) || !isset($json['totals'])) {
            throw new ToolException("phpcs failed (exit {$run['exit']}):\n" . $this->tail($run['stdout'] . "\n" . $run['stderr']));
        }

        $violations = [];
        $byRule = [];
        foreach ((array) $json['files'] as $file => $report) {
            foreach ((array) ($report['messages'] ?? []) as $message) {
                $rule = (string) ($message['source'] ?? '');
                $byRule[$rule] = ($byRule[$rule] ?? 0) + 1;
                $violations[] = sprintf(
                    '%s:%d %s%s %s: %s',
                    $this->relative((string) $file, $context),
                    (int) ($message['line'] ?? 0),
                    strtolower((string) ($message['type'] ?? '')) === 'warning' ? 'W' : 'E',
                    (int) ($message['severity'] ?? 5),
                    $rule,
                    (string) ($message['message'] ?? '')
                ) . (!empty($message['fixable']) ? ' [fixable]' : '');
            }
        }
        arsort($byRule);
        $totals = $json['totals'];
        $result = [
            'tool' => 'phpcs',
            'standard' => $standard,
            'errors' => (int) ($totals['errors'] ?? 0),
            'warnings' => $includeWarnings ? (int) ($totals['warnings'] ?? 0) : 'excluded (include_warnings=true to see them)',
            'fixable' => (int) ($totals['fixable'] ?? 0),
            'by_rule' => array_slice($byRule, 0, 30, true),
            'violations' => array_slice($violations, 0, $limit),
            'seconds' => $run['seconds'],
        ];
        if (count($violations) > $limit) {
            $result['truncated'] = count($violations) - $limit . ' more';
        }
        if ((int) ($totals['fixable'] ?? 0) > 0) {
            $result['autofix'] = $context->project->environment()->binCommand('phpcbf', '--standard=' . $standard . ' ' . implode(' ', $paths));
        }
        $result['format'] = 'file:line E|W<severity> rule: message';
        return $result;
    }

    private function phpstan(array $arguments, ToolContext $context, array $paths, int $limit, int $timeout): array
    {
        $root = $context->project->root();
        $config = null;
        foreach (['phpstan.neon', 'phpstan.neon.dist', 'phpstan.dist.neon'] as $file) {
            if (is_file($root . '/' . $file)) {
                $config = $file;
                break;
            }
        }
        $command = [$this->php(), $this->binary($context, 'phpstan'), 'analyse', '--no-progress', '--no-interaction', '--error-format=json', '--memory-limit=2G'];
        if ($config !== null) {
            $command[] = '-c';
            $command[] = $config;
        }
        $level = $this->string($arguments, 'level');
        if ($level === null && $config === null) {
            $level = '1';
        }
        if ($level !== null) {
            if (!preg_match('/^(\d|max)$/', $level)) {
                throw new ToolException('level must be 0-9 or "max".');
            }
            $command[] = '--level=' . $level;
        }
        $run = $this->run(array_merge($command, $paths), $root, $timeout);
        if ($run['timed_out']) {
            throw new ToolException("phpstan timed out after {$timeout}s; pass fewer paths or a larger timeout.");
        }
        $json = json_decode($run['stdout'], true);
        if (!is_array($json) || !isset($json['totals'])) {
            throw new ToolException("phpstan failed (exit {$run['exit']}):\n" . $this->tail($run['stdout'] . "\n" . $run['stderr']));
        }
        $violations = [];
        $byIdentifier = [];
        $generatedMissing = 0;
        foreach ((array) ($json['files'] ?? []) as $file => $report) {
            foreach ((array) ($report['messages'] ?? []) as $message) {
                $identifier = (string) ($message['identifier'] ?? '');
                $text = (string) ($message['message'] ?? '');
                $byIdentifier[$identifier] = ($byIdentifier[$identifier] ?? 0) + 1;
                if ($identifier === 'class.notFound' && preg_match('/(Factory|Proxy|ExtensionInterface|Extension|SearchResults)\b/', $text)) {
                    $generatedMissing++;
                }
                $violations[] = $this->relative((string) $file, $context) . ':' . (int) ($message['line'] ?? 0)
                    . ($identifier !== '' ? ' ' . $identifier : '') . ': ' . $text;
            }
        }
        arsort($byIdentifier);
        $result = [
            'tool' => 'phpstan',
            'config' => $config,
            'level' => $level ?? 'from config',
            'errors' => (int) ($json['totals']['file_errors'] ?? count($violations)),
            'general_errors' => array_slice((array) ($json['errors'] ?? []), 0, 10),
            'by_identifier' => array_slice($byIdentifier, 0, 20, true),
            'violations' => array_slice($violations, 0, $limit),
            'seconds' => $run['seconds'],
        ];
        if (count($violations) > $limit) {
            $result['truncated'] = count($violations) - $limit . ' more';
        }
        if ($generatedMissing > 0 && !$context->project->hasPackage('bitexpert/phpstan-magento')) {
            $result['hint'] = "{$generatedMissing} errors are generated Magento classes (Factory/Proxy/ExtensionInterface) PHPStan cannot see. "
                . 'Install bitexpert/phpstan-magento: ' . $context->project->environment()->composerCommand('require --dev bitexpert/phpstan-magento phpstan/extension-installer');
        }
        return $result;
    }

    private function phpCsFixer(array $arguments, ToolContext $context, array $paths, int $limit, int $timeout): array
    {
        $root = $context->project->root();
        $command = [$this->php(), $this->binary($context, 'php-cs-fixer'), 'fix', '--dry-run', '--diff', '--format=json', '--using-cache=no', '--no-interaction'];
        $config = null;
        foreach (['.php-cs-fixer.php', '.php-cs-fixer.dist.php', '.php_cs.dist'] as $file) {
            if (is_file($root . '/' . $file)) {
                $config = $file;
                $command[] = '--config=' . $file;
                break;
            }
        }
        $run = $this->run(array_merge($command, $paths), $root, $timeout, ['PHP_CS_FIXER_IGNORE_ENV' => '1']);
        if ($run['timed_out']) {
            throw new ToolException("php-cs-fixer timed out after {$timeout}s.");
        }
        $json = json_decode($run['stdout'], true);
        if (!is_array($json) || !array_key_exists('files', $json)) {
            throw new ToolException("php-cs-fixer failed (exit {$run['exit']}):\n" . $this->tail($run['stdout'] . "\n" . $run['stderr']));
        }
        $includeDiff = $this->bool($arguments, 'include_diff', true);
        $files = [];
        foreach ((array) $json['files'] as $file) {
            $entry = [
                'file' => $this->relative((string) ($file['name'] ?? ''), $context),
                'fixers' => (array) ($file['appliedFixers'] ?? []),
            ];
            if ($includeDiff && !empty($file['diff'])) {
                $entry['diff'] = $this->truncate((string) $file['diff'], 1500);
            }
            $files[] = $entry;
        }
        return [
            'tool' => 'php-cs-fixer',
            'mode' => 'dry-run',
            'config' => $config,
            'files_needing_changes' => count($files),
            'files' => array_slice($files, 0, $limit),
            'apply' => $context->project->environment()->binCommand('php-cs-fixer', 'fix ' . ($config ? '--config=' . $config . ' ' : '') . implode(' ', $paths)),
            'seconds' => $run['seconds'],
        ];
    }

    /**
     * Rector runs from a private temp working directory: when a config registers no active
     * rules, Rector "helpfully" writes a new rector.php into its CWD, which must never be the
     * project. Without a project rector.php we generate a temp config with Magento's rules
     * (the coding standard's own rector.php uses singleton(), which Rector 1.x does not count).
     */
    private function rector(array $arguments, ToolContext $context, array $paths, int $limit, int $timeout): array
    {
        $root = rtrim($context->project->root(), '/');
        $work = sys_get_temp_dir() . '/magento-boost-rector-' . substr(sha1($root), 0, 12);
        if (!is_dir($work) && !mkdir($work, 0700, true) && !is_dir($work)) {
            throw new ToolException("Cannot create temp dir {$work}.");
        }
        if (is_file($root . '/rector.php')) {
            $config = $root . '/rector.php';
            $configLabel = 'rector.php';
        } else {
            $config = $work . '/rector.boost.php';
            $configLabel = 'Boost default (Magento2 coding-standard rules + PHP 8 upgrades; add a rector.php to customise)';
            file_put_contents($config, $this->defaultRectorConfig($context));
        }
        $absolutePaths = array_map(static fn ($p) => $root . '/' . $p, $paths);
        $command = [$this->php(), $this->binary($context, 'rector'), 'process', '--dry-run', '--output-format=json', '--no-progress-bar',
            '--no-ansi', '--config=' . $config, '--autoload-file=' . $context->project->vendorDir() . '/autoload.php'];
        $run = $this->run(array_merge($command, $absolutePaths), $work, $timeout);
        if (is_file($work . "/rector.php")) {
            unlink($work . "/rector.php"); // in case Rector generated one despite --config
        }
        if ($run['timed_out']) {
            throw new ToolException("rector timed out after {$timeout}s.");
        }
        $start = strpos($run['stdout'], '{');
        $json = $start === false ? null : json_decode(substr($run['stdout'], $start), true);
        if (!is_array($json)) {
            $hint = str_contains($run['stdout'], 'config found') ? "\nThe Rector config registers no rules; use \$rectorConfig->rule()/rules() (not singleton())." : '';
            throw new ToolException("rector failed (exit {$run['exit']}):\n" . $this->tail($run['stdout'] . "\n" . $run['stderr']) . $hint);
        }
        $includeDiff = $this->bool($arguments, 'include_diff', true);
        $files = [];
        foreach ((array) ($json['file_diffs'] ?? []) as $diff) {
            $entry = [
                'file' => $this->relative((string) ($diff['file'] ?? ''), $context),
                'rules' => array_map(static fn ($r) => (string) preg_replace('/^.*\\\\/', '', (string) $r), (array) ($diff['applied_rectors'] ?? [])),
            ];
            if ($includeDiff && !empty($diff['diff'])) {
                $entry['diff'] = $this->truncate((string) $diff['diff'], 1500);
            }
            $files[] = $entry;
        }
        return [
            'tool' => 'rector',
            'mode' => 'dry-run',
            'config' => $configLabel,
            'changed_files' => (int) ($json['totals']['changed_files'] ?? count($files)),
            'errors' => array_slice((array) ($json['errors'] ?? []), 0, 20),
            'files' => array_slice($files, 0, $limit),
            'apply' => is_file($root . '/rector.php')
                ? $context->project->environment()->binCommand('rector', 'process ' . implode(' ', $paths))
                : 'Add a rector.php to the project root first (see the magento-coding-standard rector.php), then run: '
                    . $context->project->environment()->binCommand('rector', 'process ' . implode(' ', $paths)),
            'seconds' => $run['seconds'],
        ];
    }

    private function defaultRectorConfig(ToolContext $context): string
    {
        $rules = [
            'Rector\Php80\Rector\Class_\StringableForToStringRector',
            'Rector\Php80\Rector\ClassMethod\FinalPrivateToPrivateVisibilityRector',
            'Rector\CodeQuality\Rector\ClassMethod\OptionalParametersAfterRequiredRector',
            'Rector\Php80\Rector\ClassMethod\SetStateToStaticRector',
            'Rector\Php81\Rector\FuncCall\Php81ResourceReturnToObjectRector',
            'Magento2\Rector\Src\ReplacePregSplitNullLimit',
            'Magento2\Rector\Src\ReplaceMbStrposNullLimit',
            'Magento2\Rector\Src\ReplaceNewDateTimeNull',
        ];
        $existing = array_values(array_filter($rules, static fn ($r) => class_exists($r)));
        $export = implode(",\n        ", array_map(static fn ($r) => '\\' . $r . '::class', $existing));
        return "<?php\n// Generated by Magento Boost run-static-analysis (temporary).\n"
            . "return static function (\\Rector\\Config\\RectorConfig \$rectorConfig): void {\n"
            . "    \$rectorConfig->rules([\n        {$export}\n    ]);\n};\n";
    }
}
