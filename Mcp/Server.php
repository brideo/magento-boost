<?php
/**
 * UpturnStudio_Boost
 */
declare(strict_types=1);

namespace UpturnStudio\Boost\Mcp;

use UpturnStudio\Boost\Support\Assist;
use UpturnStudio\Boost\Support\Frontmatter;
use UpturnStudio\Boost\Support\TemplateRenderer;

/**
 * UpturnStudio_Boost
 *
 * A small, dependency-free MCP server over stdio: newline-delimited JSON-RPC 2.0.
 *
 * Handles the classic initialize handshake used by Claude Code, Cursor, Codex, Copilot,
 * Junie, etc. (protocol versions 2025-11-25, 2025-06-18, 2025-03-26, 2024-11-05) and also
 * answers server/discover for stateless 2026-07-28 clients. Methods: initialize, ping,
 * tools/list, tools/call, resources/list, resources/read, prompts/list, prompts/get.
 */
class Server
{
    public const NAME = 'magento-boost';
    public const VERSION = '1.0.0';
    private const PROTOCOLS = ['2025-11-25', '2025-06-18', '2025-03-26', '2024-11-05'];
    private const STATELESS_PROTOCOL = '2026-07-28';

    private const INSTRUCTIONS = 'Magento 2 (Open Source, Mage-OS, Adobe Commerce) MCP server for this project: '
        . 'database schema and read-only queries, logs and error reports, DI/plugin/observer introspection, '
        . 'config values, layout and theme resolution, GraphQL/REST introspection, and documentation search. '
        . 'Prefer these tools over guessing from vendor code.';

    public function __construct(
        private readonly ToolContext $context,
        private readonly ToolRegistry $registry,
        private readonly ToolExecutor $executor
    ) {
    }

    /** @param resource $in @param resource $out */
    public function serve($in, $out): void
    {
        while (($line = fgets($in)) !== false) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            $response = $this->handleRaw($line);
            if ($response !== null) {
                fwrite($out, $response . "\n");
                fflush($out);
            }
        }
    }

    public function handleRaw(string $raw): ?string
    {
        $message = json_decode($raw, true);
        if (!is_array($message)) {
            return $this->encode($this->error(null, -32700, 'Parse error'));
        }
        if (array_is_list($message)) {
            // JSON-RPC batch (2025-03-26)
            $responses = array_values(array_filter(array_map(fn ($m) => is_array($m) ? $this->handle($m) : $this->error(null, -32600, 'Invalid Request'), $message)));
            return $responses === [] ? null : $this->encode($responses);
        }
        $response = $this->handle($message);
        return $response === null ? null : $this->encode($response);
    }

    public function handle(array $message): ?array
    {
        $id = $message['id'] ?? null;
        $method = $message['method'] ?? null;
        $isNotification = !array_key_exists('id', $message);
        if (!is_string($method)) {
            // A response to something we never sent, or garbage.
            return $isNotification ? null : $this->error($id, -32600, 'Invalid Request');
        }
        if ($isNotification) {
            return null; // notifications/initialized, notifications/cancelled, ...
        }
        $params = is_array($message['params'] ?? null) ? $message['params'] : [];
        try {
            $result = match ($method) {
                'initialize' => $this->initialize($params),
                'server/discover' => $this->discover(),
                'ping' => (object) [],
                'tools/list' => ['tools' => array_values(array_map(static fn (Tool $t) => $t->definition(), $this->registry->all()))],
                'tools/call' => $this->callTool($params),
                'resources/list' => ['resources' => $this->resources()],
                'resources/templates/list' => ['resourceTemplates' => []],
                'resources/read' => $this->readResource($params),
                'prompts/list' => ['prompts' => array_values(array_map(static fn ($p) => $p['definition'], $this->prompts()))],
                'prompts/get' => $this->getPrompt($params),
                'logging/setLevel' => (object) [],
                'completion/complete' => ['completion' => ['values' => [], 'hasMore' => false]],
                default => null,
            };
        } catch (JsonRpcError $e) {
            return $this->error($id, $e->getCode(), $e->getMessage());
        } catch (\Throwable $e) {
            fwrite(STDERR, '[magento-boost] ' . $method . ' failed: ' . $e->getMessage() . "\n");
            return $this->error($id, -32603, 'Internal error: ' . $e->getMessage());
        }
        if ($result === null) {
            return $this->error($id, -32601, "The method [{$method}] was not found.");
        }
        return ['jsonrpc' => '2.0', 'id' => $id, 'result' => $result];
    }

    private function initialize(array $params): array
    {
        $requested = (string) ($params['protocolVersion'] ?? '');
        $version = in_array($requested, self::PROTOCOLS, true) ? $requested : self::PROTOCOLS[0];
        return [
            'protocolVersion' => $version,
            'capabilities' => $this->capabilities(),
            'serverInfo' => ['name' => self::NAME, 'title' => 'Magento Boost', 'version' => self::VERSION],
            'instructions' => self::INSTRUCTIONS,
        ];
    }

    private function discover(): array
    {
        return [
            'supportedVersions' => array_merge([self::STATELESS_PROTOCOL], self::PROTOCOLS),
            'capabilities' => $this->capabilities(),
            'serverInfo' => ['name' => self::NAME, 'title' => 'Magento Boost', 'version' => self::VERSION],
            'instructions' => self::INSTRUCTIONS,
        ];
    }

    private function capabilities(): array
    {
        return [
            'tools' => ['listChanged' => false],
            'resources' => ['listChanged' => false],
            'prompts' => ['listChanged' => false],
        ];
    }

    private function callTool(array $params): array
    {
        $name = $params['name'] ?? null;
        if (!is_string($name) || $name === '') {
            throw new JsonRpcError('Missing [name] parameter.', -32602);
        }
        if ($this->registry->get($name) === null) {
            throw new JsonRpcError("Tool [{$name}] not found.", -32602);
        }
        $arguments = is_array($params['arguments'] ?? null) ? $params['arguments'] : [];
        return $this->executor->execute($name, $arguments)->toArray();
    }

    // Resources ---------------------------------------------------------------------------

    private function resources(): array
    {
        return [
            [
                'uri' => 'boost://application-info',
                'name' => 'application-info',
                'title' => 'Application Info',
                'description' => 'Magento edition and version, PHP version, deploy mode, database/search/cache backends, frontend stack (Hyvä/Luma/Breeze), dev environment and installed packages.',
                'mimeType' => 'application/json',
            ],
        ];
    }

    private function readResource(array $params): array
    {
        $uri = (string) ($params['uri'] ?? '');
        if ($uri !== 'boost://application-info') {
            throw new JsonRpcError("Resource [{$uri}] not found.", -32002);
        }
        $result = $this->registry->get('application-info') !== null
            ? $this->executor->execute('application-info', [])
            : ToolResult::error('application-info tool is disabled');
        return ['contents' => [['uri' => $uri, 'mimeType' => 'application/json', 'text' => $result->text]]];
    }

    // Prompts -----------------------------------------------------------------------------

    /** @return array<string, array{definition: array, file: string}> */
    private function prompts(): array
    {
        $assist = new Assist($this->context->project, ['mcp' => true], $this->context->config);
        $prompts = [];
        foreach (glob(dirname(__DIR__) . '/resources/prompts/*.md') ?: [] as $file) {
            [$meta] = Frontmatter::parse((string) file_get_contents($file));
            if (!$assist->evaluate($meta['when'] ?? null)) {
                continue;
            }
            $name = (string) ($meta['name'] ?? basename($file, '.md'));
            $prompts[$name] = [
                'file' => $file,
                'definition' => [
                    'name' => $name,
                    'title' => (string) ($meta['title'] ?? ucwords(str_replace('-', ' ', $name))),
                    'description' => (string) ($meta['description'] ?? ''),
                    'arguments' => [],
                ],
            ];
        }
        ksort($prompts);
        return $prompts;
    }

    private function getPrompt(array $params): array
    {
        $name = (string) ($params['name'] ?? '');
        $prompt = $this->prompts()[$name] ?? throw new JsonRpcError("Prompt [{$name}] not found.", -32602);
        [, $body] = Frontmatter::parse((string) file_get_contents($prompt['file']));
        $assist = new Assist($this->context->project, ['mcp' => true], $this->context->config);
        $text = (new TemplateRenderer($assist))->render($body);
        return [
            'description' => $prompt['definition']['description'],
            'messages' => [['role' => 'user', 'content' => ['type' => 'text', 'text' => $text]]],
        ];
    }

    // -------------------------------------------------------------------------------------

    private function error(mixed $id, int $code, string $message): array
    {
        return ['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => $code, 'message' => $message]];
    }

    private function encode(array $payload): string
    {
        return (string) json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    }
}
