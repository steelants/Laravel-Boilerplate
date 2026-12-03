<?php

namespace SteelAnts\LaravelBoilerplate\Services;

use Carbon\Carbon;
use Illuminate\Support\Facades\File;
use SplFileInfo;
use SteelAnts\LaravelBoilerplate\Helpers\SizeHelper;

class LogService
{
    /**
     * Files above this size are not rendered in the browser (download only)
     * and are skipped when counting today's stats.
     */
    public const MAX_OPEN_SIZE = 10 * 1024 * 1024;

    public const STATS_LEVELS = ['ERROR', 'WARNING', 'INFO', 'DEBUG'];

    /**
     * Shared log link (system.log.share / log.shared): validity, entry count and shortening.
     */
    public const SHARE_MINUTES = 15;

    public const SHARE_LIMIT = 150;

    public const SHARE_TRACE_LINES = 10;

    public const SHARE_MESSAGE_LENGTH = 2000;

    public const SHARE_READ_SIZE = 2 * 1024 * 1024;

    public const LEVELS = ['EMERGENCY', 'ALERT', 'CRITICAL', 'ERROR', 'WARNING', 'NOTICE', 'INFO', 'DEBUG'];

    public static function directory(): string
    {
        return storage_path('logs');
    }

    /**
     * Log files of all channels from logging.channels that have a "path" (single, daily, custom ...)
     * plus any other file in storage/logs (e.g. of a channel removed from the config), newest first.
     *
     * @return string[] absolute paths
     */
    public static function files(): array
    {
        $files = [];
        foreach (config('logging.channels', []) as $config) {
            array_push($files, ...self::channelFiles($config));
        }

        if (File::isDirectory(self::directory())) {
            foreach (File::files(self::directory()) as $file) {
                $files[] = $file->getRealPath();
            }
        }

        $files = array_unique($files);
        usort($files, fn (string $a, string $b) => filemtime($b) <=> filemtime($a));

        return $files;
    }

    /**
     * Existing files of a channel; a daily channel "logs/debug.log" writes into "logs/debug-Y-m-d.log".
     */
    private static function channelFiles(array $config): array
    {
        $path = $config['path'] ?? null;
        if (!is_string($path)) {
            return [];
        }

        if (($config['driver'] ?? null) !== 'daily') {
            return is_file($path) ? [realpath($path)] : [];
        }

        $info = pathinfo($path);
        $pattern = $info['dirname'] . DIRECTORY_SEPARATOR . $info['filename'] . '-[0-9][0-9][0-9][0-9]-[0-9][0-9]-[0-9][0-9]'
            . (isset($info['extension']) ? '.' . $info['extension'] : '');

        return array_map('realpath', glob($pattern) ?: []);
    }

    /**
     * List of ['fileName', 'size', 'humanReadableSize', 'modified_at' => Carbon].
     */
    public static function list(): array
    {
        $items = [];
        foreach (self::files() as $path) {
            $file = new SplFileInfo($path);
            $items[] = [
                'fileName'          => $file->getFilename(),
                'size'              => $file->getSize(),
                'humanReadableSize' => SizeHelper::getHumanReadableSize($file->getSize()),
                'modified_at'       => Carbon::createFromTimestamp($file->getMTime())->setTimezone(config('app.timezone')),
            ];
        }

        return $items;
    }

    /**
     * STATS_LEVELS without DEBUG when no file channel logs at the debug level.
     */
    public static function statsLevels(): array
    {
        $debug = collect(config('logging.channels', []))
            ->filter(fn (array $config) => is_string($config['path'] ?? null))
            ->contains(fn (array $config) => strtolower($config['level'] ?? 'debug') === 'debug');

        return $debug ? self::STATS_LEVELS : array_values(array_diff(self::STATS_LEVELS, ['DEBUG']));
    }

    /**
     * Today's entry counts per level summed over all channels, null when a file is too large to scan.
     * Entries are matched by their "[Y-m-d" prefix, so it works for both single and daily files.
     */
    public static function todayStats(): array
    {
        $levels = self::statsLevels();
        $stats = array_fill_keys($levels, 0);
        $today = Carbon::now(config('app.timezone'))->startOfDay();
        $prefix = '[' . $today->format('Y-m-d');

        foreach (self::files() as $path) {
            if (filemtime($path) < $today->getTimestamp()) {
                continue;
            }

            if (filesize($path) > self::MAX_OPEN_SIZE) {
                return array_fill_keys($levels, null);
            }

            $handle = fopen($path, 'r');
            while (($line = fgets($handle)) !== false) {
                if (!str_starts_with($line, $prefix)) {
                    continue;
                }

                foreach ($levels as $level) {
                    if (str_contains($line, '.' . $level . ':')) {
                        $stats[$level]++;
                        break;
                    }
                }
            }
            fclose($handle);
        }

        return $stats;
    }

    /**
     * Absolute path of a log file listed by files(), null otherwise.
     */
    public static function path(string $filename): ?string
    {
        foreach (self::files() as $path) {
            if (basename($path) === $filename) {
                return $path;
            }
        }

        return null;
    }

    /**
     * Complete lines written after the byte $offset, at most MAX_OPEN_SIZE bytes.
     * Returns ['lines' => string[], 'offset' => int], where offset is passed to the next call.
     * A partially written last line is left for the next call; a truncated file is read from the start.
     */
    public static function read(string $path, int $offset = 0): array
    {
        clearstatcache(true, $path);
        if ($offset > File::size($path)) {
            $offset = 0;
        }

        $handle = fopen($path, 'r');
        fseek($handle, $offset);
        $content = stream_get_contents($handle, self::MAX_OPEN_SIZE);
        fclose($handle);

        $end = strrpos($content, "\n");
        if ($end === false) {
            return ['lines' => [], 'offset' => $offset];
        }

        return [
            'lines'  => explode("\n", substr($content, 0, $end)),
            'offset' => $offset + $end + 1,
        ];
    }

    /**
     * Newest entries over all log files, newest first.
     * Each entry is ['time' => string, 'level' => string, 'message' => string, 'trace' => string[]].
     * Only the last SHARE_READ_SIZE bytes of every file are scanned.
     */
    public static function recentEntries(int $limit = self::SHARE_LIMIT, ?string $level = null, ?string $search = null): array
    {
        $entries = [];
        foreach (self::files() as $path) {
            array_push($entries, ...self::parseEntries(self::readTail($path, self::SHARE_READ_SIZE)));
        }

        if ($level !== null && $level !== '') {
            $entries = array_filter($entries, fn (array $entry) => strcasecmp($entry['level'], $level) === 0);
        }

        if ($search !== null && $search !== '') {
            $entries = array_filter($entries, fn (array $entry) => stripos($entry['message'] . "\n" . implode("\n", $entry['trace']), $search) !== false);
        }

        usort($entries, fn (array $a, array $b) => strcmp($b['time'], $a['time']));

        return array_slice($entries, 0, $limit);
    }

    /**
     * Plain text of recentEntries() for the shared link: shortened message and trace, secrets masked.
     */
    public static function sharedText(?string $level = null, ?string $search = null): string
    {
        $entries = self::recentEntries(self::SHARE_LIMIT, $level, $search);
        if ($entries === []) {
            return __('No log entries.') . "\n";
        }

        $blocks = [];
        foreach ($entries as $entry) {
            $message = mb_strlen($entry['message']) > self::SHARE_MESSAGE_LENGTH
                ? mb_substr($entry['message'], 0, self::SHARE_MESSAGE_LENGTH) . ' ...'
                : $entry['message'];

            $lines = ['[' . $entry['time'] . '] ' . $entry['level'] . ': ' . $message];
            foreach (array_slice($entry['trace'], 0, self::SHARE_TRACE_LINES) as $traceLine) {
                $lines[] = '    ' . $traceLine;
            }

            $hidden = count($entry['trace']) - self::SHARE_TRACE_LINES;
            if ($hidden > 0) {
                $lines[] = '    ... ' . $hidden . ' more trace lines';
            }

            $blocks[] = implode("\n", $lines);
        }

        return self::maskSecrets(implode("\n\n", $blocks)) . "\n";
    }

    /**
     * Replaces values of passwords, tokens, API keys and Authorization headers with "***".
     */
    public static function maskSecrets(string $text): string
    {
        $key = '[\w-]*(?:password|passwd|pwd|secret|token|api[_-]?key|authorization|private[_-]?key|cookie)[\w-]*';

        return preg_replace([
            // "key":"value" also inside escaped JSON (\"key\":\"value\")
            '/(\\\\?"' . $key . '\\\\?"\s*:\s*\\\\?")(?:\\\\.|[^"\\\\])*(\\\\?")/i',
            // "key":123 / "key":true
            '/(\\\\?"' . $key . '\\\\?"\s*:\s*)(?!\\\\?")[^\s,}\]]+/i',
            // Authorization: Bearer xxx, Basic xxx
            '/\b(Bearer|Basic)\s+[A-Za-z0-9\-._~+\/]+=*/i',
            // key=value, key: value
            '/\b(' . $key . ')(\s*[=:]\s*)(?!\*\*\*)(?!\\\\?")[^\s,&;"\'}\]]+/i',
        ], [
            '$1***$2',
            '$1***',
            '$1 ***',
            '$1$2***',
        ], $text);
    }

    /**
     * Last $bytes of a file, starting at a line boundary.
     */
    private static function readTail(string $path, int $bytes): string
    {
        clearstatcache(true, $path);
        $size = File::size($path);
        $offset = max(0, $size - $bytes);

        $handle = fopen($path, 'r');
        fseek($handle, $offset);
        $content = stream_get_contents($handle);
        fclose($handle);

        if ($offset > 0 && ($newLine = strpos($content, "\n")) !== false) {
            $content = substr($content, $newLine + 1);
        }

        return $content;
    }

    /**
     * Splits Monolog line formatter output ("[time] channel.LEVEL: message {context}" + "#0 ..." trace lines) into entries.
     */
    private static function parseEntries(string $content): array
    {
        $entries = [];
        $current = null;

        foreach (preg_split('/\r?\n/', $content) as $line) {
            if (preg_match('/^\[(\d{4}-\d{2}-\d{2}[T ][^\]]+)\] [^\s.]+\.([A-Z]+): (.*)$/', $line, $match)) {
                if ($current !== null) {
                    $entries[] = $current;
                }
                $current = ['time' => $match[1], 'level' => $match[2], 'message' => $match[3], 'trace' => []];

                continue;
            }

            if ($current === null) {
                continue;
            }

            if (preg_match('/^#\d+ /', $line)) {
                $current['trace'][] = $line;
            } elseif ($current['trace'] === [] && trim($line) !== '' && trim($line) !== '[stacktrace]') {
                // Multi-line message before the trace
                $current['message'] .= "\n" . $line;
            }
        }

        if ($current !== null) {
            $entries[] = $current;
        }

        return $entries;
    }

    public static function delete(string $filename): bool
    {
        $path = self::path($filename);

        return $path !== null && File::delete($path);
    }

    /**
     * Clears all log files. Files touched today are truncated instead of deleted,
     * because long-running processes (queue workers) keep them open and would keep
     * writing into the deleted file.
     */
    public static function clear(): void
    {
        $today = Carbon::now(config('app.timezone'))->startOfDay()->getTimestamp();

        foreach (self::files() as $path) {
            if (filemtime($path) >= $today) {
                File::put($path, '');
            } else {
                File::delete($path);
            }
        }
    }
}
