<?php
/**
 * UpturnStudio_Boost
 */
declare(strict_types=1);

namespace UpturnStudio\Boost\Test\Unit\Install;

use PHPUnit\Framework\TestCase;
use UpturnStudio\Boost\Install\Agents\AgentRegistry;
use UpturnStudio\Boost\Install\Writers\GuidelineWriter;
use UpturnStudio\Boost\Install\Writers\McpWriter;

class WritersTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/boost-writers-' . uniqid();
        mkdir($this->root, 0777, true);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->root));
    }

    public function testGuidelineBlockIsReplacedInPlace(): void
    {
        $file = $this->root . '/AGENTS.md';
        file_put_contents($file, "# Mine\nkeep\n");
        $writer = new GuidelineWriter();
        $this->assertSame(GuidelineWriter::NEW, $writer->write($file, 'one'));
        file_put_contents($file, file_get_contents($file) . "\n## After\nalso keep\n");
        $this->assertSame(GuidelineWriter::REPLACED, $writer->write($file, 'two'));
        $content = (string) file_get_contents($file);
        $this->assertStringStartsWith("# Mine\nkeep\n", $content);
        $this->assertStringContainsString("<magento-boost-guidelines>\ntwo\n\n</magento-boost-guidelines>", $content);
        $this->assertStringNotContainsString('one', $content);
        $this->assertStringContainsString('also keep', $content);
        $this->assertSame(1, substr_count($content, '<magento-boost-guidelines>'));
    }

    public function testJsonMergeKeepsOtherServers(): void
    {
        file_put_contents($this->root . '/.mcp.json', '{"mcpServers":{"other":{"command":"x"}},"extra":true}');
        (new McpWriter())->write($this->root, AgentRegistry::get('claude_code'), ['php', 'bin/magento-boost', 'mcp']);
        $data = json_decode((string) file_get_contents($this->root . '/.mcp.json'), true);
        $this->assertSame('x', $data['mcpServers']['other']['command']);
        $this->assertSame(['command' => 'php', 'args' => ['bin/magento-boost', 'mcp']], $data['mcpServers']['magento-boost']);
        $this->assertTrue($data['extra']);
    }

    public function testVscodeAndOpencodeShapes(): void
    {
        (new McpWriter())->write($this->root, AgentRegistry::get('copilot'), ['php', 'b', 'mcp']);
        $vscode = json_decode((string) file_get_contents($this->root . '/.vscode/mcp.json'), true);
        $this->assertSame('stdio', $vscode['servers']['magento-boost']['type']);

        (new McpWriter())->write($this->root, AgentRegistry::get('opencode'), ['php', 'b', 'mcp']);
        $opencode = json_decode((string) file_get_contents($this->root . '/opencode.json'), true);
        $this->assertSame(['php', 'b', 'mcp'], $opencode['mcp']['magento-boost']['command']);
        $this->assertSame('https://opencode.ai/config.json', $opencode['$schema']);
    }

    public function testJsoncKeepsComments(): void
    {
        mkdir($this->root . '/.cursor');
        file_put_contents($this->root . '/.cursor/mcp.json', "{\n  // comment\n  \"mcpServers\": {\n    \"a\": {\"command\": \"y\"},\n  }\n}\n");
        (new McpWriter())->write($this->root, AgentRegistry::get('cursor'), ['php', 'b', 'mcp']);
        $content = (string) file_get_contents($this->root . '/.cursor/mcp.json');
        $this->assertStringContainsString('// comment', $content);
        $this->assertStringContainsString('"magento-boost"', $content);
        $this->assertStringContainsString('"a": {"command": "y"}', $content);
    }

    public function testTomlTableIsReplaced(): void
    {
        mkdir($this->root . '/.codex');
        file_put_contents($this->root . '/.codex/config.toml', "model = \"x\"\n\n[mcp_servers.magento-boost]\ncommand = \"old\"\nargs = []\n\n[mcp_servers.other]\ncommand = \"keep\"\n");
        (new McpWriter())->write($this->root, AgentRegistry::get('codex'), ['/path with space/php', 'b', 'mcp']);
        $content = (string) file_get_contents($this->root . '/.codex/config.toml');
        $this->assertStringNotContainsString('"old"', $content);
        $this->assertStringContainsString("[mcp_servers.other]\ncommand = \"keep\"", $content);
        $this->assertStringContainsString("command = \"/path with space/php\"\nargs = [\"b\", \"mcp\"]", $content);
        $this->assertSame(1, substr_count($content, '[mcp_servers.magento-boost]'));
    }
}
