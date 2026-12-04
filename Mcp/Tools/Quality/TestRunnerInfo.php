<?php
/**
 * UpturnStudio_Boost
 */
declare(strict_types=1);

namespace UpturnStudio\Boost\Mcp\Tools\Quality;

use UpturnStudio\Boost\Mcp\ToolContext;

/**
 * UpturnStudio_Boost
 *
 * How tests run in THIS project, from files only (no Magento bootstrap): PHPUnit version,
 * configs, integration install config (never echoing the password), sandbox state, optional
 * connectivity checks with short timeouts, and copy-pasteable commands for the environment.
 */
class TestRunnerInfo extends QualityTool
{
    public function name(): string
    {
        return 'test-runner-info';
    }

    public function description(): string
    {
        return 'Explain how to run tests in THIS project: PHPUnit version (attributes vs annotations), unit/integration/api-functional/MFTF/Playwright configs, '
            . 'whether the integration DB is configured and reachable, sandbox state, TESTS_CLEANUP, and the exact commands for this environment. '
            . 'Call before writing or running tests.';
    }

    public function properties(): array
    {
        return [
            'check_connectivity' => ['type' => 'boolean', 'description' => 'Probe the integration DB and search engine with 2s timeouts (default true).'],
        ];
    }

    public function handle(array $arguments, ToolContext $context): string|array
    {
        $project = $context->project;
        $env = $project->environment();
        $phpunit = $project->packageVersion('phpunit/phpunit');
        $major = $phpunit !== null ? (int) $phpunit : null;

        $out = [
            'phpunit' => $phpunit ?? 'not installed',
            'metadata' => $major === null ? null : ($major >= 10
                ? 'PHPUnit ' . $major . ': use attributes (#[DataProvider], #[CoversClass], #[Test]); docblock @dataProvider/@covers are ignored. Magento @magento* docblocks still work but prefer #[DataFixture]/#[Config]/#[AppArea]/#[DbIsolation].'
                : 'PHPUnit ' . $major . ': docblock annotations work; attributes need PHPUnit 10+.'),
        ];
        if ($major !== null && $major >= 12) {
            $out['mocks'] = 'PHPUnit 12 reports a notice for each createMock() without expects(): use createStub() for plain collaborators.';
        }

        // Unit ----------------------------------------------------------------------------
        $unitConfig = $this->firstFile($context, ['dev/tests/unit/phpunit.xml', 'dev/tests/unit/phpunit.xml.dist']);
        $out['unit'] = [
            'config' => $unitConfig,
            'test_dirs' => 'app/code/<Vendor>/<Module>/Test/Unit (suite glob)',
            'command' => $env->binCommand('phpunit', '-c ' . ($unitConfig ?? 'dev/tests/unit/phpunit.xml.dist') . ' --no-extensions app/code/Vendor/Module/Test/Unit'),
            'notes' => [
                'Run from the Magento root with --no-extensions, or from dev/tests/unit: the Allure extension path is relative to the CWD and fails from the root.',
                'MCP: run-tests with path=<file or Test/Unit dir>.',
            ],
        ];

        // Integration -----------------------------------------------------------------------
        $integrationConfig = $this->firstFile($context, ['dev/tests/integration/phpunit.xml', 'dev/tests/integration/phpunit.xml.dist']);
        $installConfigFile = $project->path('dev/tests/integration/etc/install-config-mysql.php');
        $integration = [
            'config' => $integrationConfig,
            'configured' => is_file($installConfigFile),
        ];
        if ($integrationConfig !== null) {
            $consts = $this->phpunitConstants($project->path($integrationConfig));
            $integration['TESTS_CLEANUP'] = $consts['TESTS_CLEANUP'] ?? null;
            $integration['TESTS_MAGENTO_MODE'] = $consts['TESTS_MAGENTO_MODE'] ?? null;
        }
        $checkConnectivity = $this->bool($arguments, 'check_connectivity', true);
        if (is_file($installConfigFile)) {
            $settings = self::readInstallConfig($installConfigFile);
            $integration['install_config'] = 'dev/tests/integration/etc/install-config-mysql.php';
            $integration['db'] = [
                'host' => $settings['db-host'] ?? null,
                'name' => $settings['db-name'] ?? null,
                'user' => $settings['db-user'] ?? null,
                'password' => isset($settings['db-password']) ? '[set]' : '[not set]',
            ];
            $storeDb = (string) $project->envValue('db/connection/default/dbname', '');
            if ($storeDb !== '' && ($settings['db-name'] ?? null) === $storeDb) {
                $integration['danger'] = "db-name equals the store database \"{$storeDb}\": the integration bootstrap would reinstall it. Use a dedicated test database.";
            }
            $integration['search'] = ($settings['search-engine'] ?? 'opensearch') . ' ' . ($settings['opensearch-host'] ?? $settings['elasticsearch-host'] ?? '?')
                . ':' . ($settings['opensearch-port'] ?? $settings['elasticsearch-port'] ?? '?');
            if ($checkConnectivity) {
                $integration['db_reachable'] = $this->probeDb($settings);
                $host = (string) ($settings['opensearch-host'] ?? $settings['elasticsearch-host'] ?? '');
                $port = (int) ($settings['opensearch-port'] ?? $settings['elasticsearch-port'] ?? 9200);
                if ($host !== '') {
                    $integration['search_reachable'] = $this->probePort($host, $port);
                }
                if (!empty($settings['amqp-host'])) {
                    $amqp = $this->probePort((string) $settings['amqp-host'], (int) ($settings['amqp-port'] ?? 5672));
                    $integration['amqp_reachable'] = $amqp;
                    if ($amqp !== true) {
                        $integration['amqp_note'] = 'RabbitMQ is not reachable: remove the amqp-* keys from install-config-mysql.php if you do not use it.';
                    }
                }
            }
        } else {
            $integration['blocking'] = 'Create dev/tests/integration/etc/install-config-mysql.php from install-config-mysql.php.dist, pointing at a separate EMPTY database (never the store DB), with the same search engine host as the store.';
        }
        $integration['sandboxes'] = $this->sandboxes($context);
        $integration['first_run'] = 'Installs Magento into dev/tests/integration/tmp/sandbox-<thread>-<hash of install config>; expect 10-30 minutes. Editing install-config-mysql.php forces a new sandbox.';
        $integration['iterate_faster'] = 'Copy phpunit.xml.dist to phpunit.xml and set TESTS_CLEANUP=disabled; re-enable once after db_schema/data patch/di.xml/module changes.';
        $integration['command'] = 'cd dev/tests/integration && ' . $env->phpCommand('-d memory_limit=-1 ../../../vendor/bin/phpunit -c '
            . basename((string) ($integrationConfig ?? 'phpunit.xml.dist')) . ' ../../../app/code/Vendor/Module/Test/Integration/SomeTest.php');
        $out['integration'] = $integration;

        // API functional ----------------------------------------------------------------------
        $api = [];
        foreach (['rest', 'graphql', 'soap'] as $type) {
            $file = $this->firstFile($context, ["dev/tests/api-functional/phpunit_{$type}.xml", "dev/tests/api-functional/phpunit_{$type}.xml.dist"]);
            if ($file !== null) {
                $consts = $this->phpunitConstants($project->path($file));
                $api[$type] = ['config' => $file, 'TESTS_BASE_URL' => $consts['TESTS_BASE_URL'] ?? null];
            }
        }
        if ($api !== []) {
            $api['configured'] = is_file($project->path('dev/tests/api-functional/config/install-config-mysql.php'));
            $api['notes'] = 'Runs real HTTP against TESTS_BASE_URL with its own install. For quick checks use run-graphql-query instead.';
        }
        $out['api_functional'] = $api ?: null;

        // Browser tests -----------------------------------------------------------------------
        $out['mftf'] = $project->hasBinary('mftf')
            ? ['installed' => true, 'configured' => is_file($project->path('dev/tests/acceptance/.env'))]
            : ['installed' => false];
        $playwright = $this->firstFile($context, ['playwright.config.ts', 'playwright.config.js', 'dev/tests/playwright/playwright.config.ts']);
        $out['playwright'] = $playwright !== null ? ['config' => $playwright] : ['installed' => false];

        $out['static'] = array_values(array_filter([
            $project->hasBinary('phpcs') ? 'phpcs' : null,
            $project->hasBinary('phpstan') ? 'phpstan' . ($project->hasPackage('bitexpert/phpstan-magento') ? ' (+bitexpert)' : ' (no bitexpert/phpstan-magento: generated factories will be class.notFound)') : null,
            $project->hasBinary('php-cs-fixer') ? 'php-cs-fixer' : null,
            $project->hasBinary('rector') ? 'rector' : null,
        ]));
        return $out;
    }

    /**
     * Read the install config without executing it (it references TestFramework constants that
     * are not autoloadable here). Only literal string/int values are returned.
     *
     * @return array<string, string>
     */
    public static function readInstallConfig(string $file): array
    {
        $settings = [];
        $content = (string) file_get_contents($file);
        if (preg_match_all("/['\"]([a-z0-9\-]+)['\"]\s*=>\s*(?:'([^']*)'|\"([^\"]*)\"|(\d+))/i", $content, $matches, PREG_SET_ORDER)) {
            foreach ($matches as $m) {
                $settings[$m[1]] = $m[2] !== '' ? $m[2] : (($m[3] ?? '') !== '' ? $m[3] : ($m[4] ?? ''));
            }
        }
        return $settings;
    }

    /** @return true|string */
    private function probeDb(array $settings): bool|string
    {
        if (!extension_loaded('pdo_mysql')) {
            return 'pdo_mysql not loaded';
        }
        $host = (string) ($settings['db-host'] ?? 'localhost');
        $port = null;
        if (str_contains($host, ':')) {
            [$host, $port] = explode(':', $host, 2);
        }
        $dsn = str_starts_with($host, '/') ? "mysql:unix_socket={$host}" : 'mysql:host=' . $host . ($port !== null && is_numeric($port) ? ';port=' . $port : '');
        try {
            $pdo = new \PDO($dsn, (string) ($settings['db-user'] ?? ''), (string) ($settings['db-password'] ?? ''), [
                \PDO::ATTR_TIMEOUT => 2,
                \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
            ]);
            $name = (string) ($settings['db-name'] ?? '');
            $stmt = $pdo->prepare('SELECT SCHEMA_NAME FROM INFORMATION_SCHEMA.SCHEMATA WHERE SCHEMA_NAME = ?');
            $stmt->execute([$name]);
            return $stmt->fetchColumn() !== false ? true : "server reachable but database \"{$name}\" does not exist (create it empty)";
        } catch (\Throwable $e) {
            return 'unreachable: ' . preg_replace('/\s+/', ' ', $e->getMessage());
        }
    }

    /** @return true|string */
    private function probePort(string $host, int $port): bool|string
    {
        $host = (string) preg_replace('#^https?://#', '', $host);
        $errno = 0;
        $errstr = '';
        set_error_handler(static fn (): bool => true);
        try {
            $socket = fsockopen($host, $port, $errno, $errstr, 2.0);
        } finally {
            restore_error_handler();
        }
        if ($socket === false) {
            return "unreachable ({$host}:{$port}" . ($errstr !== '' ? ": {$errstr}" : '') . ')';
        }
        fclose($socket);
        return true;
    }

    private function sandboxes(ToolContext $context): array
    {
        $list = [];
        foreach (glob($context->project->path('dev/tests/integration/tmp/sandbox-*'), GLOB_ONLYDIR) ?: [] as $dir) {
            $list[] = [
                'dir' => $this->relative($dir, $context),
                'installed' => is_file($dir . '/etc/env.php') || is_file($dir . '/etc/config.php'),
                'modified' => date('Y-m-d H:i', (int) filemtime($dir)),
            ];
        }
        return $list;
    }

    /** @return array<string, string> */
    private function phpunitConstants(string $file): array
    {
        $consts = [];
        $previous = libxml_use_internal_errors(true);
        $xml = simplexml_load_file($file);
        libxml_use_internal_errors($previous);
        if ($xml === false) {
            return $consts;
        }
        foreach ($xml->xpath('//php/const') ?: [] as $const) {
            $consts[(string) $const['name']] = (string) $const['value'];
        }
        return $consts;
    }

    /** @param string[] $candidates */
    private function firstFile(ToolContext $context, array $candidates): ?string
    {
        foreach ($candidates as $candidate) {
            if (is_file($context->project->path($candidate))) {
                return $candidate;
            }
        }
        return null;
    }
}
