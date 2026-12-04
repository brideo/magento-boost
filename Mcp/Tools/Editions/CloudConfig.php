<?php
/**
 * UpturnStudio_Boost
 */
declare(strict_types=1);

namespace UpturnStudio\Boost\Mcp\Tools\Editions;

use Symfony\Component\Yaml\Yaml;
use UpturnStudio\Boost\Mcp\ToolContext;
use UpturnStudio\Boost\Support\Redactor;
use UpturnStudio\Boost\Support\ToolException;

/**
 * UpturnStudio_Boost
 *
 * Adobe Commerce on Cloud project configuration, parsed from the repository files (no
 * bootstrap): .magento.app.yaml, .magento/services.yaml, .magento/routes.yaml and
 * .magento.env.yaml (stages global/build/deploy/post-deploy), plus the decoded MAGENTO_CLOUD_*
 * variables when running on a Cloud container. Secrets are masked. Also flags common
 * mistakes: env.php tracked in git, config.php not tracked, SCD_* variables in the deploy stage,
 * SCD on build without scopes/themes in config.php, eventing/webhooks flags.
 *
 * Verify on a real Cloud project: .magento.app.yaml location variants (root vs
 * .magento/applications.yaml on newer projects) and that `ece-tools cloud:config:validate`
 * exits non-zero on errors.
 */
class CloudConfig extends EditionTool
{
    private const FILES = [
        'app' => '.magento.app.yaml',
        'services' => '.magento/services.yaml',
        'routes' => '.magento/routes.yaml',
        'env' => '.magento.env.yaml',
    ];

    private const CLOUD_VARS = [
        'MAGENTO_CLOUD_PROJECT', 'MAGENTO_CLOUD_ENVIRONMENT', 'MAGENTO_CLOUD_BRANCH', 'MAGENTO_CLOUD_APPLICATION_NAME', 'MAGENTO_CLOUD_TREE_ID',
        'MAGENTO_CLOUD_APP_DIR', 'MAGENTO_CLOUD_DOCUMENT_ROOT', 'MAGENTO_CLOUD_LOCKS_DIR',
    ];

    private const BASE64_VARS = ['MAGENTO_CLOUD_RELATIONSHIPS', 'MAGENTO_CLOUD_ROUTES', 'MAGENTO_CLOUD_VARIABLES', 'MAGENTO_CLOUD_APPLICATION'];

    public function name(): string
    {
        return 'cloud-config';
    }

    public function description(): string
    {
        return 'Adobe Commerce on Cloud configuration: .magento.app.yaml (PHP version, extensions, hooks, crons, mounts, relationships), .magento/services.yaml, .magento/routes.yaml, .magento.env.yaml stages (global/build/deploy/post-deploy) '
            . 'and, on a Cloud container, the decoded MAGENTO_CLOUD_* variables - secrets masked - plus warnings for common deploy mistakes (env.php committed, SCD variables in the wrong stage, missing ENABLE_EVENTING...). '
            . 'Use before changing deploy configuration or when a Cloud build/deploy fails. Set validate=true to run ece-tools cloud:config:validate.';
    }

    public function properties(): array
    {
        return [
            'section' => ['type' => 'string', 'enum' => ['all', 'app', 'services', 'routes', 'env', 'runtime'], 'description' => 'Which part to return (default all).'],
            'validate' => ['type' => 'boolean', 'description' => 'Run "ece-tools cloud:config:validate" (subprocess, ~2s). Default false.'],
        ];
    }

    public function shouldRegister(ToolContext $context): bool
    {
        return $context->project->isCloud();
    }

    public function handle(array $arguments, ToolContext $context): string|array
    {
        if (!class_exists(Yaml::class)) {
            throw new ToolException('symfony/yaml is not installed; cannot parse Cloud YAML files.');
        }
        $project = $context->project;
        $section = $this->string($arguments, 'section', 'all');
        $result = ['ece_tools' => $project->packageVersion('magento/ece-tools'), 'cloud_metapackage' => $project->packageVersion('magento/magento-cloud-metapackage')];
        $parsed = [];

        foreach (self::FILES as $key => $file) {
            $path = $project->path($file);
            if (!is_file($path)) {
                $parsed[$key] = null;
                continue;
            }
            try {
                $data = Yaml::parseFile($path, Yaml::PARSE_CONSTANT | Yaml::PARSE_CUSTOM_TAGS);
                $parsed[$key] = is_array($data) ? $this->mask($data) : $data;
            } catch (\Throwable $e) {
                $parsed[$key] = ['parse_error' => $e->getMessage()];
            }
        }
        foreach ($parsed as $key => $data) {
            if ($section === 'all' || $section === $key) {
                $result[$key] = $data ?? 'missing (' . self::FILES[$key] . ')';
            }
        }
        if ($section === 'app' || $section === 'all') {
            $result['app_summary'] = $this->appSummary(is_array($parsed['app']) ? $parsed['app'] : []);
            if ($section === 'all') {
                unset($result['app']);
            }
        }
        if ($section === 'all' || $section === 'runtime') {
            $result['runtime'] = $this->runtime();
        }
        $result['warnings'] = $this->warnings($context, is_array($parsed['env']) ? $parsed['env'] : []);
        if ($this->bool($arguments, 'validate')) {
            $result['validation'] = $this->validate($context);
        }
        return $result;
    }

    private function appSummary(array $app): array
    {
        return [
            'name' => $app['name'] ?? null,
            'type' => $app['type'] ?? null,
            'php_extensions' => $app['runtime']['extensions'] ?? null,
            'relationships' => $app['relationships'] ?? null,
            'mounts' => isset($app['mounts']) && is_array($app['mounts']) ? array_keys($app['mounts']) : null,
            'disk' => $app['disk'] ?? null,
            'hooks' => $app['hooks'] ?? null,
            'crons' => $app['crons'] ?? null,
            'variables' => $app['variables'] ?? null,
            'web_locations' => isset($app['web']['locations']) && is_array($app['web']['locations']) ? array_keys($app['web']['locations']) : null,
        ];
    }

    private function runtime(): ?array
    {
        if (getenv('MAGENTO_CLOUD_PROJECT') === false && getenv('MAGENTO_CLOUD_ENVIRONMENT') === false) {
            return null;
        }
        $out = [];
        foreach (self::CLOUD_VARS as $name) {
            $value = getenv($name);
            if ($value !== false) {
                $out[$name] = $value;
            }
        }
        foreach (self::BASE64_VARS as $name) {
            $value = getenv($name);
            if ($value === false) {
                continue;
            }
            $decoded = json_decode((string) base64_decode($value, true), true);
            if (!is_array($decoded)) {
                $out[$name] = '[undecodable]';
                continue;
            }
            if ($name === 'MAGENTO_CLOUD_VARIABLES') {
                // Keys only: values are often secrets set as sensitive variables.
                $out[$name] = array_map(static fn ($v) => Redactor::MASK, $decoded);
            } elseif ($name === 'MAGENTO_CLOUD_APPLICATION') {
                $out[$name] = ['name' => $decoded['name'] ?? null, 'type' => $decoded['type'] ?? null];
            } else {
                $out[$name] = $this->mask($decoded);
            }
        }
        $env = (string) ($out['MAGENTO_CLOUD_ENVIRONMENT'] ?? '');
        $out['env_type_guess'] = match (true) {
            in_array($env, ['production', 'master'], true) => 'production (heuristic)',
            str_starts_with($env, 'staging') => 'staging (heuristic)',
            $env === '' => null,
            default => 'integration (heuristic)',
        };
        return $out;
    }

    private function warnings(ToolContext $context, array $env): array
    {
        $project = $context->project;
        $warnings = [];
        $tracked = $this->gitTracked($project->root(), ['app/etc/env.php', 'app/etc/config.php']);
        if ($tracked !== null) {
            if (in_array('app/etc/env.php', $tracked, true)) {
                $warnings[] = 'app/etc/env.php is committed: remove it from git (ece-tools generates it on deploy).';
            }
            if (!in_array('app/etc/config.php', $tracked, true)) {
                $warnings[] = 'app/etc/config.php is not committed: Cloud needs it for the module list (and SCD on build).';
            }
        }
        $stages = (array) ($env['stage'] ?? []);
        foreach (array_keys((array) ($stages['deploy'] ?? [])) as $variable) {
            if (str_starts_with((string) $variable, 'SCD_') && $variable !== 'SCD_ON_DEMAND') {
                $warnings[] = "{$variable} is in stage.deploy; move SCD_* variables to stage.build so static content deploys on build (no downtime).";
            }
        }
        $skipScd = ($stages['build']['SKIP_SCD'] ?? $stages['global']['SKIP_SCD'] ?? false) === true;
        $shared = $project->sharedConfig();
        if (!$skipScd && (!isset($shared['scopes']) || !isset($shared['themes']))) {
            $warnings[] = 'config.php has no scopes/themes, so SCD cannot run on build: run {{ magento:app:config:dump scopes themes }} and commit config.php.';
        }
        if (($stages['global']['SCD_ON_DEMAND'] ?? false) === true) {
            $warnings[] = 'SCD_ON_DEMAND is true in stage.global: use it only on integration environments, never production.';
        }
        if ($project->hasPackage('magento/commerce-eventing') && ($stages['global']['ENABLE_EVENTING'] ?? false) !== true) {
            $warnings[] = 'magento/commerce-eventing is installed but stage.global.ENABLE_EVENTING is not true.';
        }
        if ($project->hasPackage('magento/commerce-webhooks') && ($stages['global']['ENABLE_WEBHOOKS'] ?? false) !== true) {
            $warnings[] = 'magento/commerce-webhooks is installed but stage.global.ENABLE_WEBHOOKS is not true.';
        }
        $magentoCmd = $project->environment()->magentoCommand('app:config:dump scopes themes');
        return array_map(static fn ($w) => str_replace('{{ magento:app:config:dump scopes themes }}', $magentoCmd, $w), $warnings);
    }

    /** @return string[]|null tracked paths, or null when git is unavailable */
    private function gitTracked(string $root, array $paths): ?array
    {
        if (!is_dir($root . '/.git')) {
            return null;
        }
        $output = [];
        $code = 1;
        @exec('git -C ' . escapeshellarg($root) . ' ls-files -- ' . implode(' ', array_map('escapeshellarg', $paths)) . ' 2>/dev/null', $output, $code);
        return $code === 0 ? $output : null;
    }

    private function validate(ToolContext $context): array
    {
        $bin = $context->project->vendorDir() . '/bin/ece-tools';
        if (!is_file($bin)) {
            return ['ok' => null, 'output' => 'vendor/bin/ece-tools not found.'];
        }
        $output = [];
        $code = 1;
        @exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($bin) . ' cloud:config:validate 2>&1', $output, $code);
        return ['ok' => $code === 0, 'output' => implode("\n", array_slice($output, 0, 60))];
    }

    /** Mask secret-looking keys plus credentials embedded in URLs/DSNs. */
    private function mask(array $data): array
    {
        $data = Redactor::config($data);
        array_walk_recursive($data, static function (&$value): void {
            if (is_string($value) && preg_match('#://[^/\s:@]+:[^@\s]+@#', $value)) {
                $value = (string) preg_replace('#(://[^/\s:@]+:)[^@\s]+@#', '$1' . Redactor::MASK . '@', $value);
            }
        });
        return $data;
    }
}
