<?php

namespace Tests;

use Dragon\Debug;
use Dragon\helpers\Utils;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;

/**
 * DebugTest
 *
 * @author Michal Stefanak
 * @link https://github.com/stefanak-michal/DragonCore
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
class DebugTest extends TestCase
{
    private static string $tmpDir;
    private static string $fixturesDir;

    public static function setUpBeforeClass(): void
    {
        if (!defined('DS')) {
            define('DS', DIRECTORY_SEPARATOR);
        }
        if (!defined('CORE_PATH')) {
            define('CORE_PATH', dirname(__DIR__) . DS . 'src');
        }
        if (!defined('APP_PATH')) {
            define('APP_PATH', __DIR__);
        }
        if (!defined('IS_CLI')) {
            define('IS_CLI', true);
        }
        if (!defined('DRAGON_DEBUG')) {
            define('DRAGON_DEBUG', true);
        }

        self::$tmpDir = APP_PATH . DS . 'tmp';
        self::$fixturesDir = self::$tmpDir . DS . 'debug_fixtures';
    }

    protected function setUp(): void
    {
        parent::setUp();

        $_SERVER['HTTP_HOST'] = 'localhost';
        $_SERVER['REQUEST_URI'] = '/test-uri';
        $_SERVER['SCRIPT_NAME'] = '/test-script.php';

        $this->resetDebug();
        $this->removeDirectory(self::$tmpDir);
    }

    protected function tearDown(): void
    {
        $this->resetDebug();
        $this->removeDirectory(self::$tmpDir);

        parent::tearDown();
    }

    private function resetDebug(): void
    {
        $ref = new ReflectionClass(Debug::class);
        $ref->getProperty('dumps')->setValue(null, []);
        $ref->getProperty('files')->setValue(null, []);
        $ref->getProperty('timers')->setValue(null, []);
        $ref->getProperty('completedTimers')->setValue(null, []);
        $ref->getProperty('queries')->setValue(null, []);
        $ref->getProperty('history')->setValue(null, []);
        $ref->getProperty('initialized')->setValue(null, 0);
    }

    private function removeDirectory(string $dir): void
    {
        if (!file_exists($dir)) {
            return;
        }

        $items = array_diff(scandir($dir), ['.', '..']);
        foreach ($items as $item) {
            $path = $dir . DS . $item;
            is_dir($path) ? $this->removeDirectory($path) : unlink($path);
        }
        rmdir($dir);
    }

    private function invokePrivateStatic(string $method, mixed ...$args): mixed
    {
        $ref = new ReflectionMethod(Debug::class, $method);
        return $ref->invokeArgs(null, $args);
    }

    public function testFileDeduplicatesNormalizedPaths(): void
    {
        Debug::file('C:\\Dev\\App\\src\\File.php');
        Debug::file('C:/Dev/App/src/File.php');
        Debug::file('C:/Dev/App//src/File.php');
        Debug::file('C:/Dev/App/src/File.php/');
        Debug::file('');
        Debug::file('   ');

        $ref = new ReflectionClass(Debug::class);
        $files = $ref->getProperty('files')->getValue();

        $this->assertCount(1, $files);
        $this->assertArrayHasKey('C:/Dev/App/src/File.php', $files);
    }

    public function testBuildFileTreeCreatesOwnLevelForEveryDirectoryWindowsPaths(): void
    {
        $files = [
            'C:/Dev/App/src/sub/B.php' => [
                'path' => 'C:\\Dev\\App\\src\\sub\\B.php',
                'normalized' => 'C:/Dev/App/src/sub/B.php',
                'exists' => true,
                'size' => 2048,
                'backtrace' => '#0 trace',
            ],
            'C:/Dev/App/src/A.php' => [
                'path' => 'C:\\Dev\\App\\src\\A.php',
                'normalized' => 'C:/Dev/App/src/A.php',
                'exists' => true,
                'size' => 1024,
                'backtrace' => '#0 trace',
            ],
        ];

        $tree = $this->invokePrivateStatic('buildFileTree', $files);

        $this->assertSame(2, $tree['count']);
        $this->assertSame(3072, $tree['size']);
        $this->assertArrayHasKey('C:', $tree['dirs']);
        $this->assertArrayHasKey('Dev', $tree['dirs']['C:']['dirs']);
        $this->assertArrayHasKey('App', $tree['dirs']['C:']['dirs']['Dev']['dirs']);
        $this->assertArrayHasKey('src', $tree['dirs']['C:']['dirs']['Dev']['dirs']['App']['dirs']);

        $src = $tree['dirs']['C:']['dirs']['Dev']['dirs']['App']['dirs']['src'];
        $this->assertSame(2, $src['count']);
        $this->assertSame(3072, $src['size']);
        $this->assertArrayHasKey('A.php', $src['files']);
        $this->assertArrayHasKey('sub', $src['dirs']);
        $this->assertSame(1, $src['dirs']['sub']['count']);
        $this->assertSame(2048, $src['dirs']['sub']['size']);
        $this->assertArrayHasKey('B.php', $src['dirs']['sub']['files']);
    }

    public function testBuildFileTreeCreatesOwnLevelForUnixPaths(): void
    {
        $files = [
            '/var/www/app/index.php' => [
                'path' => '/var/www/app/index.php',
                'normalized' => '/var/www/app/index.php',
                'exists' => true,
                'size' => 500,
                'backtrace' => '#0 trace',
            ],
            '/var/www/app/config.php' => [
                'path' => '/var/www/app/config.php',
                'normalized' => '/var/www/app/config.php',
                'exists' => false,
                'size' => 0,
                'backtrace' => '#0 trace',
            ],
        ];

        $tree = $this->invokePrivateStatic('buildFileTree', $files);

        $this->assertArrayHasKey('/', $tree['dirs']);
        $this->assertArrayHasKey('var', $tree['dirs']['/']['dirs']);
        $this->assertArrayHasKey('www', $tree['dirs']['/']['dirs']['var']['dirs']);
        $app = $tree['dirs']['/']['dirs']['var']['dirs']['www']['dirs']['app'];
        $this->assertSame(2, $app['count']);
        $this->assertSame(500, $app['size']);
        $this->assertSame(['config.php', 'index.php'], array_keys($app['files']));
    }

    public function testRenderFilesPanelIsCollapsedByDefaultAndUsesHumanReadableSizes(): void
    {
        mkdir(self::$fixturesDir . DS . 'nested', 0777, true);
        $existingFile = self::$fixturesDir . DS . 'nested' . DS . 'sample.php';
        file_put_contents($existingFile, str_repeat('a', 2048));
        $missingFile = self::$fixturesDir . DS . 'missing.php';

        Debug::file($existingFile);
        Debug::file($missingFile);

        $panels = $this->invokePrivateStatic('renderPanels', ['file']);
        $html = $panels['file'];

        $this->assertStringContainsString('dragon-debug-tree', $html);
        $this->assertStringContainsString('2 files (' . Utils::encodeBytes(2048) . ')', $html);
        $this->assertStringContainsString('<details class="dragon-debug-dir">', $html);
        $this->assertStringContainsString('<details class="dragon-debug-file">', $html);
        $this->assertStringNotContainsString('<details class="dragon-debug-dir" open', $html);
        $this->assertStringNotContainsString('<details class="dragon-debug-file" open', $html);
        $this->assertStringContainsString('<summary class="red">', $html);
        $this->assertStringContainsString('missing.php', $html);
        $this->assertStringContainsString('sample.php', $html);
        $this->assertStringContainsString(Utils::encodeBytes(2048), $html);
        $this->assertStringContainsString('Expand all', $html);
        $this->assertStringContainsString('Collapse all', $html);
    }

    public function testOnsiteRendersPanelsCollapsedAndEscapesHtml(): void
    {
        Debug::var_dump('<script>alert("xss")</script>');
        Debug::timer('render-test');
        Debug::timer('render-test');
        Debug::query('SELECT * FROM users WHERE name = "<admin>"', ['param' => '<b>val</b>'], ['rows' => 3]);

        $html = Debug::onsite();

        $this->assertStringContainsString('id="dragon-debug"', $html);
        $this->assertStringContainsString('data-panel="var_dump"', $html);
        $this->assertStringContainsString('data-panel="timer"', $html);
        $this->assertStringContainsString('data-panel="query"', $html);
        $this->assertStringContainsString('data-panel="file"', $html);
        $this->assertStringNotContainsString('dragon-debug-panel active', $html);
        $this->assertStringNotContainsString('<script>alert("xss")</script>', $html);
        $this->assertStringContainsString('&lt;script&gt;alert(&quot;xss&quot;)&lt;/script&gt;', $html);
        $this->assertStringContainsString('&lt;admin&gt;', $html);
    }

    public function testQueryPanelShowsOnlyParamsWhenProvidedAndNoBacktrace(): void
    {
        Debug::query('SELECT 1');
        Debug::query('SELECT * FROM users WHERE id = :id', [':id' => 42]);

        $panels = $this->invokePrivateStatic('renderPanels', ['query']);
        $html = $panels['query'];

        $this->assertMatchesRegularExpression('/<td>\s*SELECT 1\s*<\/td>/', $html);
        $this->assertStringContainsString('<summary>SELECT * FROM users WHERE id = :id</summary>', $html);
        $this->assertStringContainsString('&#039;:id&#039; =&gt; 42', $html);
        $this->assertStringNotContainsString('#0 ', $html);
    }

    public function testGenerateWritesReportAndLastHtmlAndResetsState(): void
    {
        Debug::var_dump('hello');
        Debug::timer('app');

        Debug::generate();

        $debugDir = self::$tmpDir . DS . 'debug' . DS;
        $this->assertFileExists($debugDir . 'last.html');

        $report = file_get_contents($debugDir . 'last.html');
        $this->assertStringContainsString('dragon-debug-panel active', $report);
        $this->assertStringContainsString('dragon-debug-tree', $report);
        $this->assertStringContainsString('hello', $report);

        $ref = new ReflectionClass(Debug::class);
        $this->assertSame([], $ref->getProperty('dumps')->getValue());
        $this->assertSame([], $ref->getProperty('files')->getValue());
        $this->assertSame([], $ref->getProperty('completedTimers')->getValue());
    }

    public function testHistoryDecodesEscapedUriWithoutDoubleEscaping(): void
    {
        $_SERVER['SCRIPT_NAME'] = '/search?a=1&b=2&q="test"';
        Debug::var_dump('first');
        Debug::generate();

        $html = Debug::onsite();

        $this->assertStringContainsString('data-panel="history"', $html);
        $this->assertStringContainsString('/search?a=1&amp;b=2&amp;q=&quot;test&quot;', $html);
        $this->assertStringNotContainsString('&amp;amp;', $html);
    }

    public function testQueryPanelCollectsAllOtherColumnsAndFormatsNonScalars(): void
    {
        Debug::query('BEGIN');
        Debug::query('SELECT * FROM users', [], ['rows' => 2, 'meta' => ['ok' => true], 'cached' => false]);
        Debug::query('SELECT * FROM posts', [], ['rows' => 3, 'extra' => 'yes']);

        $panels = $this->invokePrivateStatic('renderPanels', ['query']);
        $html = $panels['query'];

        $this->assertStringContainsString('<th>rows</th>', $html);
        $this->assertStringContainsString('<th>meta</th>', $html);
        $this->assertStringContainsString('<th>cached</th>', $html);
        $this->assertStringContainsString('<th>extra</th>', $html);
        $this->assertStringContainsString('<td>false</td>', $html);
        $this->assertStringContainsString('&#039;ok&#039; =&gt; true', $html);
        $this->assertStringContainsString('<td>yes</td>', $html);
    }

    public function testGenerateUsesLocaleIndependentTimestampFormat(): void
    {
        $previousLocale = setlocale(LC_NUMERIC, '0');
        setlocale(LC_NUMERIC, 'de_DE.UTF-8', 'de_DE', 'German', 'cs_CZ.UTF-8', 'Czech');

        try {
            Debug::var_dump('locale-check');
            Debug::generate();

            $debugDir = self::$tmpDir . DS . 'debug' . DS;
            $files = array_values(array_filter(
                glob($debugDir . '*.html') ?: [],
                static fn(string $file): bool => !str_ends_with($file, 'last.html')
            ));

            $this->assertCount(1, $files);
            $this->assertMatchesRegularExpression('/\d+\.\d{4}\.html$/', $files[0]);
        } finally {
            if ($previousLocale !== false) {
                setlocale(LC_NUMERIC, $previousLocale);
            }
        }
    }
}
