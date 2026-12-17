<?php

namespace Dragon;

use DateTime;
use Dragon\controllers\IController;

/**
 * Debug
 * Developer tools
 *
 * @package Dragon
 * @author Michal Stefanak
 * @link https://github.com/stefanak-michal/DragonCore
 */
final class Debug
{
    /**
     * @var array<int, array{value: string, backtrace: string}>
     */
    private static array $dumps = [];

    /**
     * @var array<string, array{path: string, normalized: string, exists: bool, size: int, backtrace: string}>
     */
    private static array $files = [];

    /**
     * @var array<string, float>
     */
    private static array $timers = [];

    /**
     * @var array<int, array{key: string, time: float, backtrace: string}>
     */
    private static array $completedTimers = [];

    /**
     * @var array<int, array{query: string, hidden: array, otherColumns: array}>
     */
    private static array $queries = [];

    /**
     * @var array<int, array{uri: string, date: string, url: string}>
     */
    private static array $history = [];

    /**
     * @var int
     */
    private static int $initialized = 0;

    /**
     * Initialize
     * @return bool True when debug is disabled
     */
    private static function init(): bool
    {
        if (self::$initialized === 0) {
            if (!defined('DRAGON_DEBUG')) {
                return false;
            }

            self::$initialized = DRAGON_DEBUG ? 1 : 2;
        }

        return self::$initialized === 2;
    }

    /**
     * Dump data
     * @param mixed ...$args
     */
    public static function var_dump(...$args): void
    {
        if (self::init()) {
            return;
        }

        foreach ($args as $one) {
            self::$dumps[] = [
                'value' => var_export($one, true),
                'backtrace' => self::backtrace(),
            ];
        }
    }

    /**
     * Log loaded file
     * @param string $file
     */
    public static function file(string $file): void
    {
        if (self::init()) {
            return;
        }

        $normalized = self::normalizePath($file);
        if ($normalized === '' || isset(self::$files[$normalized])) {
            return;
        }

        $exists = file_exists($file);
        self::$files[$normalized] = [
            'path' => $file,
            'normalized' => $normalized,
            'exists' => $exists,
            'size' => $exists && is_file($file) ? (int)filesize($file) : 0,
            'backtrace' => self::backtrace(),
        ];
    }

    /**
     * Measure time
     * @param string $key
     */
    public static function timer(string $key): void
    {
        if (self::init()) {
            return;
        }

        if (!isset(self::$timers[$key])) {
            self::$timers[$key] = microtime(true);
        } else {
            self::$completedTimers[] = [
                'key' => $key,
                'time' => (microtime(true) - self::$timers[$key]) * 1000,
                'backtrace' => self::backtrace(),
            ];
            unset(self::$timers[$key]);
        }
    }

    /**
     * Log database query
     * @param string $query
     * @param array $hidden
     * @param array $otherColumns
     */
    public static function query(string $query, array $hidden = [], array $otherColumns = []): void
    {
        if (self::init()) {
            return;
        }

        self::$queries[] = [
            'query' => $query,
            'hidden' => $hidden,
            'otherColumns' => $otherColumns,
        ];
    }

    /**
     * Generate standalone HTML debug report in tmp/debug/
     */
    public static function generate(): void
    {
        self::prepareData();

        $time = microtime(true);
        $formattedTime = sprintf('%.4F', $time);
        $dt = DateTime::createFromFormat('U.u', $formattedTime);
        $sections = self::getActiveSections();

        $html = new View('/views/elements/debug/report', [
            'uri' => IS_CLI ? ($GLOBALS['_SERVER']['SCRIPT_NAME'] ?? '') : ($_SERVER['REQUEST_URI'] ?? ''),
            'cm' => isset(Application::$controller) && Application::$controller instanceof IController
                ? get_class(Application::$controller) . '->' . Application::$method
                : '',
            'time' => $dt !== false ? $dt->format('Y-m-d H:i:s.u') : $formattedTime,
            'last' => Router::gi()->getHost() . 'tmp/debug/last.html',
            'tabs' => array_keys($sections),
            'counts' => $sections,
            'panels' => self::renderPanels(array_keys($sections)),
        ])->render();

        $filename = $formattedTime . '.html';
        $dir = APP_PATH . DS . 'tmp' . DS . 'debug' . DS;
        file_put_contents($dir . $filename, $html);
        file_put_contents($dir . 'last.html', $html);

        self::reset();
    }

    /**
     * Generate debug toolbar attachable to site
     * @return string
     */
    public static function onsite(): string
    {
        self::prepareData();

        $sections = self::getActiveSections();

        return new View('/views/elements/debug/onsite', [
            'cm' => isset(Application::$controller)
                ? str_replace('controllers\\', '', get_class(Application::$controller)) . '->' . Application::$method
                : '',
            'tabs' => array_keys($sections),
            'counts' => $sections,
            'panels' => self::renderPanels(array_keys($sections)),
        ])->render();
    }

    private static function prepareData(): void
    {
        self::updateHistory();
        self::updateLoadedFiles();

        foreach (array_keys(self::$timers) as $key) {
            self::timer($key);
        }
    }

    private static function reset(): void
    {
        self::$dumps = [];
        self::$files = [];
        self::$timers = [];
        self::$completedTimers = [];
        self::$queries = [];
        self::$history = [];
    }

    /**
     * Return active (non-empty) tab names mapped to their item counts
     * @return array<string, int>
     */
    private static function getActiveSections(): array
    {
        $all = [
            'var_dump' => count(self::$dumps),
            'timer' => count(self::$completedTimers),
            'query' => count(self::$queries),
            'file' => count(self::$files),
            'history' => count(self::$history),
        ];

        return array_filter($all, fn(int $count): bool => $count > 0);
    }

    private static function backtrace(): string
    {
        $values = [];
        foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS) as $i => $entry) {
            $line = '#' . $i . ' ';
            if (array_key_exists('file', $entry)) {
                $line .= $entry['file'] . '(' . $entry['line'] . '): ';
            }
            if (array_key_exists('class', $entry)) {
                $line .= $entry['class'] . $entry['type'];
            }
            $line .= $entry['function'];
            $values[] = $line;
        }

        return implode("\n", $values);
    }

    private static function normalizePath(string $path): string
    {
        $normalized = str_replace('\\', '/', trim($path));
        $normalized = preg_replace('#/+#', '/', $normalized) ?? $normalized;
        if ($normalized !== '/') {
            $normalized = rtrim($normalized, '/');
        }
        return $normalized;
    }

    private static function updateHistory(): void
    {
        $path = APP_PATH . DS . 'tmp' . DS . 'debug' . DS;
        if (!file_exists($path)) {
            mkdir($path, 0777, true);
        }

        if (file_exists($path . 'last.html')) {
            unlink($path . 'last.html');
        }

        $files = glob($path . '*.html') ?: [];
        rsort($files);

        if (count($files) > 10) {
            for ($i = count($files) - 1; $i >= 10; $i--) {
                unlink($files[$i]);
                unset($files[$i]);
            }
        }

        self::history($files);
    }

    private static function updateLoadedFiles(): void
    {
        foreach (get_included_files() as $file) {
            self::file($file);
        }
    }

    private static function history(array $files): void
    {
        self::$history = [];

        foreach ($files as $file) {
            if (str_ends_with($file, 'last.html')) {
                continue;
            }

            $data = file_get_contents($file);
            if ($data === false) {
                continue;
            }

            preg_match('/URI: <b>([^<]*)/', $data, $match);
            if (!preg_match('/(\d+(?:\.\d+)?)\.html$/', $file, $time)) {
                continue;
            }

            $dt = DateTime::createFromFormat('U.u', sprintf('%.4F', (float)$time[1]));
            self::$history[] = [
                'uri' => htmlspecialchars_decode($match[1] ?? '', ENT_QUOTES | ENT_SUBSTITUTE),
                'date' => $dt !== false ? $dt->format('Y-m-d H:i:s.u') : $time[1],
                'url' => Router::gi()->getHost() . 'tmp/debug/' . $time[1] . '.html',
            ];
        }
    }

    /**
     * Render each active panel through its dedicated view template
     * @param string[] $tabs
     * @return array<string, string>
     */
    private static function renderPanels(array $tabs): array
    {
        $panels = [];

        foreach ($tabs as $tab) {
            $vars = match ($tab) {
                'var_dump' => ['items' => self::$dumps],
                'timer' => ['items' => self::$completedTimers],
                'query' => ['items' => self::$queries],
                'file' => ['tree' => self::buildFileTree(self::$files)],
                'history' => ['items' => self::$history],
                default => null,
            };

            if ($vars === null) {
                continue;
            }

            $panels[$tab] = new View('/views/elements/debug/panels/' . $tab, $vars)->render();
        }

        return $panels;
    }

    /**
     * Build a nested directory/file tree where each path level is its own node
     *
     * @param array<string, array{path: string, normalized: string, exists: bool, size: int, backtrace: string}> $files
     * @return array{dirs: array, files: array, count: int, size: int}
     */
    private static function buildFileTree(array $files): array
    {
        $root = [
            'dirs' => [],
            'files' => [],
            'count' => 0,
            'size' => 0,
        ];

        foreach ($files as $file) {
            $parts = self::splitPath($file['normalized']);
            if (empty($parts)) {
                continue;
            }

            $fileName = array_pop($parts);
            $node = &$root;
            $node['count']++;
            $node['size'] += $file['size'];

            foreach ($parts as $dir) {
                if (!isset($node['dirs'][$dir])) {
                    $node['dirs'][$dir] = [
                        'dirs' => [],
                        'files' => [],
                        'count' => 0,
                        'size' => 0,
                    ];
                }
                $node = &$node['dirs'][$dir];
                $node['count']++;
                $node['size'] += $file['size'];
            }

            $node['files'][$fileName] = [
                'name' => $fileName,
                'path' => $file['path'],
                'exists' => $file['exists'],
                'size' => $file['size'],
                'backtrace' => $file['backtrace'],
            ];
            unset($node);
        }

        self::sortFileTree($root);

        return $root;
    }

    /**
     * Split a normalized path into individual directory/file segments
     * @param string $normalizedPath
     * @return string[]
     */
    private static function splitPath(string $normalizedPath): array
    {
        $isUnixRoot = str_starts_with($normalizedPath, '/');
        $trimmed = trim($normalizedPath, '/');
        if ($trimmed === '') {
            return $isUnixRoot ? ['/'] : [];
        }

        $parts = explode('/', $trimmed);
        if ($isUnixRoot) {
            array_unshift($parts, '/');
        }

        return $parts;
    }

    private static function sortFileTree(array &$node): void
    {
        uksort($node['dirs'], 'strnatcasecmp');
        uksort($node['files'], 'strnatcasecmp');

        foreach ($node['dirs'] as &$child) {
            self::sortFileTree($child);
        }
        unset($child);
    }
}
