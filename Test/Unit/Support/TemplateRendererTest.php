<?php
/**
 * UpturnStudio_Boost
 */
declare(strict_types=1);

namespace UpturnStudio\Boost\Test\Unit\Support;

use PHPUnit\Framework\TestCase;
use UpturnStudio\Boost\Support\Assist;
use UpturnStudio\Boost\Support\Frontmatter;
use UpturnStudio\Boost\Support\Project;
use UpturnStudio\Boost\Support\TemplateRenderer;

class TemplateRendererTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/boost-test-' . uniqid();
        mkdir($this->root . '/app/etc', 0777, true);
        file_put_contents($this->root . '/composer.json', json_encode(['require' => ['mage-os/product-community-edition' => '3.5.0']]));
        file_put_contents($this->root . '/composer.lock', json_encode(['packages' => [
            ['name' => 'mage-os/product-community-edition', 'version' => '3.5.0', 'extra' => ['magento_version' => '2.4.9']],
            ['name' => 'mage-os/framework', 'version' => '3.5.0', 'replace' => ['magento/framework' => '103.0.9']],
            ['name' => 'hyva-themes/magento2-theme-module', 'version' => '1.4.2'],
        ], 'packages-dev' => []]));
        file_put_contents($this->root . '/app/etc/config.php', "<?php return ['modules' => ['Magento_GraphQl' => 1, 'Magento_Foo' => 0]];");
        putenv('BOOST_ENVIRONMENT=ddev');
    }

    protected function tearDown(): void
    {
        putenv('BOOST_ENVIRONMENT');
        exec('rm -rf ' . escapeshellarg($this->root));
    }

    private function renderer(array $features = []): TemplateRenderer
    {
        return new TemplateRenderer(new Assist(new Project($this->root), $features));
    }

    public function testConditionsAndNesting(): void
    {
        $template = "a\n@if(mcp)\nb\n@if(hyva>=1.4)\nc\n@else\nd\n@endif\n@elseif(skills)\ne\n@else\nf\n@endif\ng";
        $this->assertSame("a\nb\nc\ng\n", $this->renderer(['mcp' => true])->render($template));
        $this->assertSame("a\ne\ng\n", $this->renderer(['skills' => true])->render($template));
        $this->assertSame("a\nf\ng\n", $this->renderer()->render($template));
    }

    public function testConditionAtoms(): void
    {
        $assist = new Assist(new Project($this->root), ['mcp' => true]);
        $this->assertTrue($assist->evaluate('edition:mage-os'));
        $this->assertTrue($assist->evaluate('mage-os && magento>=2.4.8'));
        $this->assertFalse($assist->evaluate('magento<2.4.7'));
        $this->assertTrue($assist->evaluate('package:magento/framework'), 'replaced packages count as installed');
        $this->assertTrue($assist->evaluate('package:hyva-themes/magento2-theme-module>=1.4'));
        $this->assertTrue($assist->evaluate('hyva'));
        $this->assertTrue($assist->evaluate('module:Magento_GraphQl'));
        $this->assertFalse($assist->evaluate('module:Magento_Foo'));
        $this->assertTrue($assist->evaluate('!adobe-commerce'));
        $this->assertTrue($assist->evaluate('adobe-commerce || env:ddev'));
        $this->assertFalse($assist->evaluate('mcp && skills'));
    }

    public function testPlaceholdersRenderForEnvironment(): void
    {
        $out = $this->renderer()->render("Run `{{ magento:cache:clean config }}` then `{{ composer:install }}`. \\{{ literal }}");
        $this->assertSame("Run `ddev magento cache:clean config` then `ddev composer install`. {{ literal }}\n", $out);
    }

    public function testUnclosedIfThrows(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->renderer()->render("@if(mcp)\nx");
    }

    public function testFrontmatter(): void
    {
        [$meta, $body] = Frontmatter::parse("---\nname: foo\ndescription: >\n  Line one\n  line two\nwhen: hyva && mcp\norder: 50\nlist: [a, b]\n---\n# Body\n");
        $this->assertSame('foo', $meta['name']);
        $this->assertSame('Line one line two', $meta['description']);
        $this->assertSame('hyva && mcp', $meta['when']);
        $this->assertSame(50, $meta['order']);
        $this->assertSame(['a', 'b'], $meta['list']);
        $this->assertSame("# Body\n", $body);

        $stripped = Frontmatter::withoutKeys("---\nname: foo\nwhen: hyva\ndescription: d\n---\nbody", ['when']);
        $this->assertStringNotContainsString('when:', $stripped);
        $this->assertStringContainsString('description: d', $stripped);
    }
}
