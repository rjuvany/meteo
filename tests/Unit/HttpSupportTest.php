<?php

declare(strict_types=1);

namespace Meteo\Tests\Unit;

use Meteo\Http\RateLimiter;
use Meteo\Http\Request;
use Meteo\Http\Response;
use Meteo\Http\SecurityHeaders;
use Meteo\Services\ExportService;
use Meteo\Support\Cache;
use PHPUnit\Framework\TestCase;

final class HttpSupportTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/meteo-test-' . bin2hex(random_bytes(6));
        mkdir($this->dir, 0700, true);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/{,*/}*', GLOB_BRACE) ?: [] as $file) {
            is_file($file) ? unlink($file) : null;
        }
        foreach (array_reverse(glob($this->dir . '/*', GLOB_ONLYDIR) ?: []) as $sub) {
            @rmdir($sub);
        }
        @rmdir($this->dir);
    }

    public function testCsvFormulaInjectionIsNeutralised(): void
    {
        self::assertSame(
            "\"'=HYPERLINK(\"\"x\"\")\",'+1+1,'@SUM(A1)\r\n",
            ExportService::csvLine(['=HYPERLINK("x")', '+1+1', '@SUM(A1)']),
        );
        self::assertSame("-3.5,+2,12\r\n", ExportService::csvLine(['-3.5', '+2', '12']), 'plain numbers are untouched');
        self::assertSame("'-cmd\r\n", ExportService::csvLine(['-cmd']));
        self::assertSame("'\tx\r\n", ExportService::csvLine(["\tx"]));
        self::assertSame("\"a,b\",\"say \"\"hi\"\"\"\r\n", ExportService::csvLine(['a,b', 'say "hi"']));
        self::assertSame("\"'=1;2\"\r\n", ExportService::csvLine(['=1;2']));
    }

    public function testCacheStoresAndExpires(): void
    {
        $cache = new Cache($this->dir);
        self::assertNull($cache->get('k'));
        $cache->set('k', ['a' => 1.5, 'b' => null], 60);
        self::assertSame(['a' => 1.5, 'b' => null], $cache->get('k'));

        $calls = 0;
        $producer = static function () use (&$calls): string {
            $calls++;

            return 'v';
        };
        self::assertSame('v', $cache->remember('r', 60, $producer));
        self::assertSame('v', $cache->remember('r', 60, $producer));
        self::assertSame(1, $calls);

        $cache->set('old', 'x', -1);
        self::assertNull($cache->get('old'), 'expired entries are not returned');

        $cache->delete('k');
        self::assertNull($cache->get('k'));

        $disabled = new Cache($this->dir, false);
        $disabled->set('z', 1, 60);
        self::assertNull($disabled->get('z'));
    }

    public function testRateLimiterWindow(): void
    {
        $limiter = new RateLimiter($this->dir . '/rl', 'salt');
        for ($i = 1; $i <= 3; $i++) {
            $r = $limiter->hit('api', '203.0.113.5', 3, 3600);
            self::assertTrue($r['allowed']);
            self::assertSame(3 - $i, $r['remaining']);
        }
        self::assertFalse($limiter->hit('api', '203.0.113.5', 3, 3600)['allowed']);
        self::assertTrue($limiter->hit('api', '203.0.113.6', 3, 3600)['allowed'], 'separate clients');
        self::assertTrue($limiter->hit('export', '203.0.113.5', 3, 3600)['allowed'], 'separate buckets');

        foreach (glob($this->dir . '/rl/*') ?: [] as $file) {
            self::assertStringNotContainsString('203.0.113.5', (string) file_get_contents($file), 'client IPs are not stored');
            self::assertStringNotContainsString('203.0.113.5', basename($file));
        }
    }

    public function testIpInList(): void
    {
        self::assertTrue(Request::ipInList('10.1.2.3', ['10.0.0.0/8']));
        self::assertTrue(Request::ipInList('172.20.0.5', ['172.16.0.0/12']));
        self::assertFalse(Request::ipInList('172.32.0.5', ['172.16.0.0/12']));
        self::assertTrue(Request::ipInList('192.168.1.1', ['192.168.1.1']));
        self::assertFalse(Request::ipInList('192.168.1.2', ['192.168.1.1']));
        self::assertTrue(Request::ipInList('2001:db8::1', ['2001:db8::/32']));
        self::assertFalse(Request::ipInList('10.0.0.1', ['2001:db8::/32']));
        self::assertFalse(Request::ipInList('not-an-ip', ['10.0.0.0/8']));
    }

    public function testSecurityHeadersHaveStrictCsp(): void
    {
        $response = SecurityHeaders::apply(new Response('x'), true);
        $csp = $response->headers['Content-Security-Policy'];
        self::assertStringContainsString("script-src 'self'", $csp);
        self::assertStringNotContainsString('unsafe-inline', $csp);
        self::assertStringNotContainsString('unsafe-eval', $csp);
        self::assertSame('nosniff', $response->headers['X-Content-Type-Options']);
        self::assertArrayHasKey('Strict-Transport-Security', $response->headers);
        self::assertArrayNotHasKey('Strict-Transport-Security', SecurityHeaders::apply(new Response('x'), false)->headers);
    }
}
