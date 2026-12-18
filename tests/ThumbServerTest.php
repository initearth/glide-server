<?php

declare(strict_types=1);

namespace Initearth\GlideServer\Tests;

use League\Glide\Signatures\SignatureFactory;
use PHPUnit\Framework\TestCase;
use Initearth\GlideServer\RequestException;
use Initearth\GlideServer\ThumbServer;

/** 暴露受保护方法以便测试 */
class TestableThumbServer extends ThumbServer
{
    public function sanitize(array $query): array
    {
        return $this->sanitizeParams($query);
    }

    public function parse(string $uri): array
    {
        return $this->parseRequest($uri);
    }

    public function cacheFile(string $relative, array $params): string
    {
        return $this->resolveCacheFile($this->glide()->getCachePath($relative, $params));
    }

    public function cacheIsFresh(string $relative, array $params): bool
    {
        return $this->isCacheFresh($relative, $params);
    }
}

final class ThumbServerTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/glide-server-test-' . bin2hex(random_bytes(4));
        mkdir($this->root . '/uploads/news', 0777, true);
        file_put_contents($this->root . '/uploads/news/a.jpg', 'placeholder');
    }

    protected function tearDown(): void
    {
        $this->removeDir($this->root);
    }

    private function server(array $config = []): TestableThumbServer
    {
        return new TestableThumbServer(array_merge(['web_root' => $this->root], $config));
    }

    private function assertRequestError(int $code, callable $fn): void
    {
        try {
            $fn();
            $this->fail('Expected RequestException ' . $code);
        } catch (RequestException $e) {
            $this->assertSame($code, $e->getStatusCode());
        }
    }

    /* ---------------- 参数清洗 ---------------- */

    public function testEmptyQueryReturnsOriginal(): void
    {
        $this->assertSame([], $this->server()->sanitize([]));
    }

    public function testUnknownParamsAreDropped(): void
    {
        $this->assertSame([], $this->server()->sanitize(['foo' => '1', 'v' => '2']));
    }

    public function testPresetModeWithoutParamsReturnsOriginal(): void
    {
        $this->assertSame([], $this->server(['preset_sizes_only' => true])->sanitize([]));
    }

    public function testPresetModeRejectsInvalidPreset(): void
    {
        $server = $this->server(['preset_sizes_only' => true]);
        $this->assertRequestError(400, fn () => $server->sanitize(['w' => '300']));
        $this->assertRequestError(400, fn () => $server->sanitize(['p' => 'huge']));
    }

    public function testPresetModeUsesPresetAndAllowsFormat(): void
    {
        $params = $this->server(['preset_sizes_only' => true])->sanitize(['p' => 'small', 'w' => '9999', 'fm' => 'webp']);
        $this->assertSame(['w' => 300, 'h' => 400, 'fit' => 'cover', 'fm' => 'webp'], $params);
    }

    public function testArrayParamIsRejected(): void
    {
        $this->assertRequestError(400, fn () => $this->server()->sanitize(['q' => ['1']]));
    }

    public function testWidthAndHeightAreClamped(): void
    {
        $params = $this->server()->sanitize(['w' => '99999', 'h' => '50']);
        $this->assertSame(4000, $params['w']);
        $this->assertSame(50, $params['h']);
    }

    public function testInvalidWidthIsRejected(): void
    {
        $this->assertRequestError(400, fn () => $this->server()->sanitize(['w' => 'abc']));
        $this->assertRequestError(400, fn () => $this->server()->sanitize(['w' => '0']));
    }

    public function testDprIsClamped(): void
    {
        $this->assertSame(3.0, $this->server()->sanitize(['w' => '100', 'dpr' => '99'])['dpr']);
        $this->assertRequestError(400, fn () => $this->server()->sanitize(['dpr' => '-1']));
    }

    public function testFitAliasCover(): void
    {
        $this->assertSame('crop', $this->server()->sanitize(['w' => '100', 'fit' => 'COVER'])['fit']);
    }

    public function testWatermarkParamsDroppedWhenDisabled(): void
    {
        $params = $this->server()->sanitize(['w' => '100', 'mark' => 'logo.png', 'markw' => '50']);
        $this->assertSame(['w' => 100], $params);
    }

    public function testWatermarkParamsKeptWhenEnabled(): void
    {
        $params = $this->server(['watermarks_enabled' => true])->sanitize(['w' => '100', 'mark' => 'logo.png']);
        $this->assertSame('logo.png', $params['mark']);
    }

    /* ---------------- 请求解析 ---------------- */

    public function testParseRequestReadsQueryFromUri(): void
    {
        [$relative, $query] = $this->server()->parse('/uploads/news/a.jpg?w=300&fit=cover');
        $this->assertSame('news/a.jpg', $relative);
        $this->assertSame(['w' => '300', 'fit' => 'cover'], $query);
    }

    public function testParseRequestRejectsWrongPrefixExtensionAndTraversal(): void
    {
        $server = $this->server();
        $this->assertRequestError(404, fn () => $server->parse('/other/a.jpg'));
        $this->assertRequestError(404, fn () => $server->parse('/uploads/news/a.php'));
        $this->assertRequestError(404, fn () => $server->parse('/uploads/news/missing.jpg'));

        file_put_contents($this->root . '/secret.jpg', 'x');
        $this->assertRequestError(404, fn () => $server->parse('/uploads/../secret.jpg'));
        $this->assertRequestError(404, fn () => $server->parse('/uploads/%2e%2e/secret.jpg'));
    }

    /* ---------------- URL 签名 ---------------- */

    public function testUrlWithoutSignKey(): void
    {
        $server = $this->server();
        $this->assertSame('/uploads/news/a.jpg', $server->url('news/a.jpg'));
        $this->assertSame('/uploads/news/a.jpg?w=300', $server->url('/news/a.jpg', ['w' => 300]));
    }

    public function testSignedUrlPassesValidation(): void
    {
        $key = 'test-key';
        $url = $this->server(['sign_key' => $key])->url('news/a.jpg', ['w' => 300, 'h' => 400]);
        $this->assertStringContainsString('s=', $url);

        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        SignatureFactory::create($key)->validateRequest('/uploads/news/a.jpg', $query);
        $this->addToAssertionCount(1);
    }

    public function testTamperedSignatureFails(): void
    {
        $key = 'test-key';
        $url = $this->server(['sign_key' => $key])->url('news/a.jpg', ['w' => 300]);
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        $query['w'] = '4000';

        $this->expectException(\League\Glide\Signatures\SignatureException::class);
        SignatureFactory::create($key)->validateRequest('/uploads/news/a.jpg', $query);
    }

    /* ---------------- 原图更新检测 ---------------- */

    public function testCacheHitDetection(): void
    {
        $server = $this->server();
        $params = ['w' => 300];
        $cacheFile = $server->cacheFile('news/a.jpg', $params);
        $source = $server->sourceFile('news/a.jpg');

        // 缓存不存在 → MISS
        $this->assertFalse($server->cacheIsFresh('news/a.jpg', $params));

        // 缓存存在且比源图新 → HIT
        mkdir(dirname($cacheFile), 0777, true);
        file_put_contents($cacheFile, 'cached');
        $cacheMtime = time() - 100;
        touch($source, $cacheMtime - 100);
        touch($cacheFile, $cacheMtime);
        clearstatcache();
        $this->assertTrue($server->cacheIsFresh('news/a.jpg', $params));

        // 源图更新后缓存失效 → MISS
        touch($source, time());
        clearstatcache();
        $this->assertFalse($server->cacheIsFresh('news/a.jpg', $params));
    }

    public function testCacheRegeneratedWhenSourceIsNewer(): void
    {
        if (!extension_loaded('gd')) {
            $this->markTestSkipped('GD extension required');
        }

        $source = $this->root . '/uploads/news/real.jpg';
        $img = imagecreatetruecolor(200, 100);
        imagejpeg($img, $source);
        imagedestroy($img);

        $server = $this->server();
        $cached = $server->makeImage('news/real.jpg', ['w' => 50]);
        $this->assertFileExists($cached);

        // 缓存命中：源图比缓存旧时时间戳不变
        $cacheMtime = time() - 100;
        touch($source, $cacheMtime - 100);
        touch($cached, $cacheMtime);
        clearstatcache();
        $server->makeImage('news/real.jpg', ['w' => 50]);
        clearstatcache();
        $this->assertSame($cacheMtime, filemtime($cached), 'should hit cache when source is older than cache');

        // 原图比缓存新：应重新生成
        touch($source, time());
        clearstatcache();
        $again = $server->makeImage('news/real.jpg', ['w' => 50]);
        clearstatcache();
        $this->assertSame($cached, $again);
        $this->assertGreaterThanOrEqual(filemtime($source), filemtime($again));
    }

    private function removeDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($items as $item) {
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($dir);
    }
}
