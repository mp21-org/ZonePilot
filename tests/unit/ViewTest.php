<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use function ZonePilot\View\{render, field};

require_once __DIR__.'/../../src/bootstrap.php';
require_once __DIR__.'/../../src/View.php';

final class ViewTest extends TestCase
{
    private function capture(callable $fn): string
    {
        ob_start();
        try {
            $fn();
            return (string)ob_get_contents();
        } finally {
            ob_end_clean();
        }
    }

    private function page(string $role, string $content): string
    {
        $old = $_SESSION ?? [];
        $_SESSION = ['csrf' => 'example<&"token'];
        try {
            return $this->capture(static function () use ($role, $content): void {
                render('layout', [
                    'current' => ['id' => 3, 'email' => '<script>alert(1)</script>@example.test', 'role' => $role],
                    'title' => 'Zone <unsafe>',
                    'content' => $content,
                    'error' => '<img src=x onerror=alert(1)>',
                    'selected' => $content === 'zone' ? ['name' => 'test.example.', 'state' => 'active'] : null,
                    'zones' => [['name' => 'zone&example.test.', 'state' => 'active', 'mode' => 'none', 'owner_id' => 3]],
                    'dns' => ['dnssec' => false, 'rrsets' => []],
                ]);
            });
        } finally {
            $_SESSION = $old;
        }
    }

    public function testLayoutEscapesDataAndPreservesCsrf(): void
    {
        $html = $this->page('customer', 'zones');
        self::assertStringContainsString('Zone &lt;unsafe&gt;', $html);
        self::assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $html);
        self::assertStringNotContainsString('<script>alert(1)</script>', $html);
        self::assertStringContainsString('&lt;img src=x onerror=alert(1)&gt;', $html);
        self::assertStringContainsString('name="csrf" value="example&lt;&amp;&quot;token"', $html);
        self::assertStringContainsString('href="?zone=zone%26example.test."', $html);
        self::assertStringContainsString('role="alert"', $html);
        self::assertStringContainsString('href="#main-content"', $html);
    }

    public function testRoleSpecificControls(): void
    {
        self::assertStringNotContainsString('Eigentümer-ID', $this->page('customer', 'zones'));
        self::assertStringContainsString('Eigentümer-ID', $this->page('reseller', 'zones'));
        self::assertStringContainsString('Eigentümer-ID', $this->page('admin', 'zones'));
        self::assertStringNotContainsString('DNSSEC aktivieren', $this->page('customer', 'zone'));
        self::assertStringNotContainsString('DNSSEC aktivieren', $this->page('reseller', 'zone'));
        self::assertStringContainsString('DNSSEC aktivieren', $this->page('admin', 'zone'));
    }

    public function testFieldEscapingAndExplicitLabels(): void
    {
        $html = $this->capture(static fn() => field('example', 'Label <unsafe>', 'text', '"><script>', ['placeholder' => '" onfocus="bad']));
        self::assertStringContainsString('for="field-example"', $html);
        self::assertStringContainsString('id="field-example"', $html);
        self::assertStringContainsString('Label &lt;unsafe&gt;', $html);
        self::assertStringContainsString('value="&quot;&gt;&lt;script&gt;"', $html);
        self::assertStringContainsString('placeholder="&quot; onfocus=&quot;bad"', $html);
    }

    public function testUnknownTemplateRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        render('../../public/index', []);
    }

    public function testUnexpectedAttributeRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        field('example', 'Example', 'text', '', ['onclick' => 'alert(1)']);
    }
}
