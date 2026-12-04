<?php
/**
 * UpturnStudio_Boost
 */
declare(strict_types=1);

namespace UpturnStudio\Boost\Support;

/**
 * UpturnStudio_Boost
 *
 * Detects the local development environment and renders commands for it - the Magento
 * equivalent of Laravel Boost's Sail/Herd handling. Guidelines never hard-code
 * `bin/magento`: they ask this class, so the same guideline reads `ddev magento cache:clean`
 * on DDEV and `warden env exec -T php-fpm bin/magento cache:clean` on Warden.
 *
 * Two audiences: commands an agent types on the host (magentoCommand() etc.) and the command
 * the agent's MCP client spawns (mcpCommand()).
 */
class Environment
{
    public const NATIVE = 'native';
    public const HERD = 'herd';
    public const VALET = 'valet';
    public const WARDEN = 'warden';
    public const DDEV = 'ddev';
    public const DOCKER_MAGENTO = 'docker-magento';
    public const LANDO = 'lando';
    public const CLOUD = 'cloud';

    private const CONTAINER_TYPES = [self::WARDEN, self::DDEV, self::DOCKER_MAGENTO, self::LANDO];

    private ?string $type = null;
    private ?string $sitePhp = null;
    private bool $sitePhpChecked = false;

    public function __construct(private readonly Project $project)
    {
    }

    public function type(): string
    {
        if ($this->type !== null) {
            return $this->type;
        }
        $forced = getenv('BOOST_ENVIRONMENT');
        if (is_string($forced) && $forced !== '') {
            return $this->type = $forced;
        }
        $root = $this->project->root();
        $dotEnv = is_file($root . '/.env') ? (string) file_get_contents($root . '/.env') : '';

        if (getenv('MAGENTO_CLOUD_PROJECT') !== false || getenv('MAGENTO_CLOUD_ENVIRONMENT') !== false) {
            return $this->type = self::CLOUD;
        }
        if (is_dir($root . '/.warden') || preg_match('/^WARDEN_ENV_TYPE\s*=/m', $dotEnv)) {
            return $this->type = self::WARDEN;
        }
        if (is_file($root . '/.ddev/config.yaml')) {
            return $this->type = self::DDEV;
        }
        if (is_file($root . '/.lando.yml')) {
            return $this->type = self::LANDO;
        }
        // markshust/docker-magento: helper scripts live one level up, Magento in src/.
        foreach ([$root, dirname($root)] as $dir) {
            if (is_file($dir . '/bin/clinotty') && is_file($dir . '/bin/setup-composer-auth')) {
                return $this->type = self::DOCKER_MAGENTO;
            }
        }
        if ($this->servedByValetLike('Herd')) {
            return $this->type = self::HERD;
        }
        if ($this->servedByValetLike('Valet')) {
            return $this->type = self::VALET;
        }
        return $this->type = self::NATIVE;
    }

    public function label(): string
    {
        return match ($this->type()) {
            self::HERD => 'Laravel Herd',
            self::VALET => 'Laravel Valet',
            self::WARDEN => 'Warden',
            self::DDEV => 'DDEV',
            self::DOCKER_MAGENTO => 'docker-magento (markshust)',
            self::LANDO => 'Lando',
            self::CLOUD => 'Adobe Commerce Cloud',
            default => 'native PHP',
        };
    }

    public function isContainerised(): bool
    {
        return in_array($this->type(), self::CONTAINER_TYPES, true);
    }

    /** True when this PHP process itself runs inside the project's container. */
    public function insideContainer(): bool
    {
        return is_file('/.dockerenv') || getenv('DDEV_PROJECT') !== false || getenv('WARDEN_ENV_NAME') !== false
            || getenv('LANDO') === 'ON';
    }

    /** Dev containers / Codespaces: the agent itself runs inside the container. */
    private function agentInsideContainer(): bool
    {
        return getenv('REMOTE_CONTAINERS') !== false || getenv('CODESPACES') !== false || getenv('DEVCONTAINER') !== false;
    }

    /**
     * Herd/Valet serve a site when it is linked (config/valet/Sites/<name> -> root) or its parent
     * directory is parked (config.json "paths").
     */
    private function servedByValetLike(string $product): bool
    {
        $home = (string) getenv('HOME');
        $configDir = $product === 'Herd'
            ? $home . '/Library/Application Support/Herd/config/valet'
            : $home . '/.config/valet';
        if ($product === 'Herd' && PHP_OS_FAMILY === 'Windows') {
            $configDir = $home . '/.config/herd/config/valet';
        }
        if (!is_dir($configDir)) {
            return $product === 'Herd' && str_contains(PHP_BINARY, DIRECTORY_SEPARATOR . 'Herd' . DIRECTORY_SEPARATOR);
        }
        $root = realpath($this->project->root()) ?: $this->project->root();
        foreach (glob($configDir . '/Sites/*') ?: [] as $link) {
            if ((realpath($link) ?: '') === $root) {
                return true;
            }
        }
        $config = json_decode((string) @file_get_contents($configDir . '/config.json'), true);
        foreach ((array) ($config['paths'] ?? []) as $path) {
            if ((realpath((string) $path) ?: '') === dirname($root)) {
                return true;
            }
        }
        return false;
    }

    /**
     * The PHP binary Herd/Valet use for this site (they can "isolate" a site to a PHP version;
     * the global `php` may be a different version).
     */
    public function sitePhp(): ?string
    {
        if ($this->sitePhpChecked) {
            return $this->sitePhp;
        }
        $this->sitePhpChecked = true;
        $tool = match ($this->type()) {
            self::HERD => 'herd',
            self::VALET => 'valet',
            default => null,
        };
        if ($tool === null || PHP_OS_FAMILY === 'Windows' || !$this->commandExists($tool)) {
            return null;
        }
        $output = [];
        $code = 1;
        @exec('cd ' . escapeshellarg($this->project->root()) . " && {$tool} which-php 2>/dev/null", $output, $code);
        $path = trim((string) end($output));
        if ($code === 0 && $path !== '' && is_file($path)) {
            $this->sitePhp = $path;
        }
        return $this->sitePhp;
    }

    /** @deprecated use sitePhp() */
    public function herdPhp(): ?string
    {
        return $this->type() === self::HERD ? $this->sitePhp() : null;
    }

    /**
     * The command an MCP client should spawn to run `<script> mcp` in this project's runtime.
     * $script is relative to the Magento root (required inside containers).
     *
     * @return string[]
     */
    /** @param string[] $args arguments after the script, e.g. ["boost:mcp"] for bin/magento */
    public function mcpCommand(string $script, bool $absolute = false, array $args = ["mcp"]): array
    {
        $root = $this->project->root();
        $override = getenv('BOOST_PHP_EXECUTABLE_PATH');
        if (is_string($override) && $override !== '') {
            return [$override, $absolute ? $root . '/' . $script : $script, ...$args];
        }
        if ($this->isContainerised() && !$this->agentInsideContainer()) {
            // Container CLIs locate the project from the current directory, and MCP clients do not
            // all spawn servers in the project root - so cd first. Never a TTY (-T / --raw).
            $inner = match ($this->type()) {
                self::WARDEN => 'warden env exec -T php-fpm php',
                self::DDEV => 'ddev exec --raw php',
                self::LANDO => 'lando php',
                default => 'docker compose exec -T phpfpm php',
            };
            return ['sh', '-c', 'cd ' . escapeshellarg($root) . ' && exec ' . $inner . ' ' . escapeshellarg($script) . ' ' . implode(' ', array_map('escapeshellarg', $args))];
        }
        $php = $this->sitePhp() ?? PHP_BINARY;
        if (getenv('WSL_DISTRO_NAME') !== false || getenv('IS_WSL') !== false) {
            return ['wsl.exe', $php, $root . '/' . $script, ...$args];
        }
        return [$php, $absolute ? $root . '/' . $script : $script, ...$args];
    }

    /** @return string[] prefix used for PHP commands typed on the host */
    public function phpPrefix(): array
    {
        if ($this->insideContainer()) {
            return ['php'];
        }
        return match ($this->type()) {
            self::WARDEN => ['warden', 'env', 'exec', '-T', 'php-fpm', 'php'],
            self::DDEV => ['ddev', 'exec', 'php'],
            self::LANDO => ['lando', 'php'],
            self::DOCKER_MAGENTO => ['docker', 'compose', 'exec', '-T', 'phpfpm', 'php'],
            self::HERD => $this->sitePhp() !== null ? ['herd', 'php'] : ['php'],
            self::VALET => $this->sitePhp() !== null ? ['valet', 'php'] : ['php'],
            default => ['php'],
        };
    }

    /** `bin/magento <args>` as the developer would type it on the host. */
    public function magentoCommand(string $args = ''): string
    {
        $args = trim($args);
        if ($this->insideContainer()) {
            return trim('bin/magento ' . $args);
        }
        $command = match ($this->type()) {
            self::WARDEN => 'warden env exec -T php-fpm bin/magento',
            self::DDEV => 'ddev magento',
            self::LANDO => $this->landoHasTooling('magento') ? 'lando magento' : 'lando php bin/magento',
            self::DOCKER_MAGENTO => 'docker compose exec -T phpfpm bin/magento',
            default => implode(' ', $this->phpPrefix()) . ' bin/magento',
        };
        return trim($command . ' ' . $args);
    }

    public function composerCommand(string $args = ''): string
    {
        $args = trim($args);
        if ($this->insideContainer()) {
            return trim('composer ' . $args);
        }
        $command = match ($this->type()) {
            self::WARDEN => 'warden env exec -T php-fpm composer',
            self::DDEV => 'ddev composer',
            self::LANDO => 'lando composer',
            self::DOCKER_MAGENTO => 'docker compose exec -T phpfpm composer',
            self::HERD => $this->sitePhp() !== null ? 'herd composer' : 'composer',
            self::VALET => $this->sitePhp() !== null ? 'valet composer' : 'composer',
            default => 'composer',
        };
        return trim($command . ' ' . $args);
    }

    public function phpCommand(string $args = ''): string
    {
        return trim(implode(' ', $this->phpPrefix()) . ' ' . trim($args));
    }

    /** vendor/bin tools: phpunit, phpcs, phpstan... */
    public function binCommand(string $bin, string $args = ''): string
    {
        $args = trim($args);
        if ($this->insideContainer()) {
            return trim("vendor/bin/{$bin} {$args}");
        }
        return match ($this->type()) {
            self::WARDEN => trim("warden env exec -T php-fpm vendor/bin/{$bin} {$args}"),
            self::DDEV => trim("ddev exec vendor/bin/{$bin} {$args}"),
            self::LANDO => trim("lando php vendor/bin/{$bin} {$args}"),
            self::DOCKER_MAGENTO => trim("docker compose exec -T phpfpm vendor/bin/{$bin} {$args}"),
            self::HERD, self::VALET => $this->sitePhp() !== null
                ? trim(implode(' ', $this->phpPrefix()) . " vendor/bin/{$bin} {$args}")
                : trim("vendor/bin/{$bin} {$args}"),
            default => trim("vendor/bin/{$bin} {$args}"),
        };
    }

    public function mysqlCommand(): string
    {
        return match ($this->type()) {
            self::WARDEN => 'warden db connect',
            self::DDEV => 'ddev mysql',
            self::LANDO => 'lando mysql',
            self::DOCKER_MAGENTO => 'docker compose exec db mysql',
            default => 'mysql',
        };
    }

    private function landoHasTooling(string $name): bool
    {
        $file = $this->project->path('.lando.yml');
        return is_file($file) && (bool) preg_match('/^tooling:\s*$.*?^\s{2}' . preg_quote($name, '/') . ':/ms', (string) file_get_contents($file));
    }

    public function commandExists(string $command): bool
    {
        if (PHP_OS_FAMILY === 'Windows') {
            @exec('where ' . escapeshellarg($command) . ' 2>nul', $out, $code);
        } else {
            @exec('command -v ' . escapeshellarg($command) . ' 2>/dev/null', $out, $code);
        }
        return ($code ?? 1) === 0;
    }
}
