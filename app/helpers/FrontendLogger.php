<?php

namespace App\Helpers;

use Nette\Utils\Json;
use Tracy\Debugger;
use DateTime;

/**
 * Logs errors reported by frontend universal error handler into file(s).
 * The logger uses one text log (one line per error) and details are stored to separate JSON files
 * (one file per error-type, first occurrence is stored).
 */
class FrontendLogger
{
    private const ERROR_LOG = 'error.log';

    /** Default max. number of detailed reports (JSON files) created per day. */
    private const DEFAULT_MAX_DAILY_DETAILS = 100;

    /** Default max. size of the error log (in bytes); when exceeded, all error reporting is aborted. */
    private const DEFAULT_MAX_LOG_SIZE = 100 * 1024 * 1024;

    /** How many top stack frames are used for computing the error hash. */
    private const HASH_STACK_FRAMES = 3;

    /** Length of the error hash (number of hex digits). */
    private const HASH_LENGTH = 16;

    /** Max. length of the (normalized) message used in the hash and in the log. */
    private const MAX_MESSAGE_LENGTH = 200;

    /** Max. length of other fields written into the log. */
    private const MAX_FIELD_LENGTH = 500;

    private string $logDirectory;

    private int $maxDailyDetails;

    private int $maxLogSize;

    /**
     * @param array $config may contain 'logDirectory', 'maxDailyDetails', and 'maxLogSize' (in bytes)
     */
    public function __construct(array $config)
    {
        $this->logDirectory = $config['logDirectory'] ?? Debugger::$logDirectory;
        $this->maxDailyDetails = (int)($config['maxDailyDetails'] ?? self::DEFAULT_MAX_DAILY_DETAILS);
        if ($config['maxLogSize'] && is_numeric($config['maxLogSize'])) {
            $this->maxLogSize = (int)$config['maxLogSize'] * 1024; // convert KiB to bytes
        } else {
            $this->maxLogSize = self::DEFAULT_MAX_LOG_SIZE;
        }
    }

    /**
     * Safely retrieve a string value from the report (non-scalar values are ignored).
     * @param array $report
     * @param string $key
     * @return string|null
     */
    private static function getString(array $report, string $key): ?string
    {
        $value = $report[$key] ?? null;
        if ($value === null || !is_scalar($value)) {
            return null;
        }
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }
        $value = (string)$value;
        return $value === '' ? null : $value;
    }

    /**
     * Replace variable parts of the error message (IDs, numbers) by placeholders,
     * so that the same error with different data yields the same hash.
     */
    private static function normalizeMessage(string $message): string
    {
        // production React replaces messages by an error code and a URL (with possibly variable arguments);
        // the code alone identifies the error
        if (preg_match('/Minified React error #(\d+)/', $message, $matches)) {
            return "Minified React error #$matches[1]";
        }

        $message = preg_replace(
            '/[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}/i',
            '<uuid>',
            $message
        ) ?? $message;
        $message = preg_replace('/\b[0-9a-f]{8,}\b/i', '<hex>', $message) ?? $message;
        $message = preg_replace('/\d+/', '<n>', $message) ?? $message;
        return mb_substr($message, 0, self::MAX_MESSAGE_LENGTH);
    }

    /**
     * Extract top stack frames in a browser-independent form "file:line:col"
     * (file is reduced to its base name without query and fragment).
     * @return string[]
     */
    private static function getStackFrames(?string $stack, ?string $name, ?string $message): array
    {
        if (!$stack) {
            return [];
        }

        // V8 stacks start with "<name>: <message>" (which may span multiple lines), strip it
        $header = ($name ?? '') . ': ' . ($message ?? '');
        if (str_starts_with($stack, $header)) {
            $stack = substr($stack, strlen($header));
        }

        $frames = [];
        foreach (preg_split('/\R/', $stack) ?: [] as $line) {
            if (!preg_match('/([^\s()@]+):(\d+):(\d+)/', $line, $matches)) {
                continue;
            }
            $file = preg_replace('/[?#].*$/', '', $matches[1]) ?? $matches[1];
            $slash = strrpos($file, '/');
            if ($slash !== false) {
                $file = substr($file, $slash + 1);
            }
            $frames[] = "$file:$matches[2]:$matches[3]";
            if (count($frames) >= self::HASH_STACK_FRAMES) {
                break;
            }
        }
        return $frames;
    }

    /**
     * Compute a hash that identifies the type (cause) of the error.
     * It is composed of error name, normalized message, and top stack frames
     * (redux action type is used as a fallback when no stack frames are available).
     */
    private static function computeHash(array $report): string
    {
        $name = self::getString($report, 'name');
        $message = self::getString($report, 'message');
        $parts = [$name ?? '', self::normalizeMessage($message ?? '')];

        $frames = self::getStackFrames(self::getString($report, 'stack'), $name, $message);
        if ($frames) {
            $parts = array_merge($parts, $frames);
        } else {
            $parts[] = 'action:' . (self::getString($report, 'actionType') ?? '');
        }

        return substr(sha1(implode("\n", $parts)), 0, self::HASH_LENGTH);
    }

    /**
     * Sanitize a value for the one-line log (remove control chars, truncate, '-' for empty values).
     * @param string|null $value
     * @param int $maxLength
     * @param bool $token if true, all whitespace is replaced by '_' (so the value forms a single token)
     */
    private static function clean(?string $value, int $maxLength = self::MAX_FIELD_LENGTH, bool $token = true): string
    {
        if ($value === null) {
            return '-';
        }
        // control chars (including newlines) are replaced by spaces (byte-wise, safe for UTF-8)
        $value = trim(preg_replace('/[\x00-\x1F\x7F]+/', ' ', $value) ?? '');
        if ($token) {
            $value = preg_replace('/\s+/', '_', $value) ?? '';
        }
        $value = mb_substr($value, 0, $maxLength);
        return $value === '' ? '-' : $value;
    }

    /**
     * Store detailed report into a JSON file unless a report of the same type already exists
     * or the daily limit of detailed reports was reached.
     * @return bool true if a new detail file was created
     */
    private function storeDetails(array $report, string $hash, DateTime $now, ?string $remoteAddr): bool
    {
        if (glob($this->logDirectory . "/*-$hash.json")) {
            return false; // this type of error has already been stored
        }

        $todayFiles = glob($this->logDirectory . '/' . $now->format('Y-m-d') . '-*.json') ?: [];
        if (count($todayFiles) >= $this->maxDailyDetails) {
            return false;
        }

        $fileName = $this->logDirectory . '/' . $now->format('Y-m-d-His') . "-$hash.json";
        $content = Json::encode([
            'hash' => $hash,
            'serverTime' => $now->format(DateTime::ATOM),
            'remoteAddr' => $remoteAddr,
            'report' => $report,
        ], pretty: true);

        return @file_put_contents($fileName, $content, LOCK_EX) !== false;
    }

    /**
     * Log an error reported by frontend universal error handler.
     * @param array $report decoded JSON report produced by the frontend (reportError function)
     * @param string|null $remoteAddr IP address of the client
     * @return bool true if the error was logged
     */
    public function log(array $report, ?string $remoteAddr = null): bool
    {
        if (!Debugger::isEnabled()) {
            // debugger is not enabled, this means log directory is not accessible
            return false;
        }

        if (!is_dir($this->logDirectory)) {
            if (!@mkdir($this->logDirectory, 0775, true)) {
                throw new \RuntimeException("Logging directory '" . $this->logDirectory
                    . "' not found and cannot be created.");
            }
        }

        $logFile = $this->logDirectory . '/' . self::ERROR_LOG;
        clearstatcache(true, $logFile);
        if (is_file($logFile) && filesize($logFile) > $this->maxLogSize) {
            return false; // log is too large, all error reporting is aborted
        }

        $now = new DateTime();
        $hash = self::computeHash($report);
        $isNew = $this->storeDetails($report, $hash, $now, $remoteAddr);

        $name = self::getString($report, 'name');
        $message = self::getString($report, 'message');
        $line = sprintf(
            "[%s] %s %s user=%s ip=%s src=%s url=%s action=%s %s | %s\n",
            $now->format('Y-m-d H:i:s'),
            $hash,
            $isNew ? 'new' : 'dup',
            self::clean(self::getString($report, 'userId')),
            self::clean($remoteAddr),
            self::clean(self::getString($report, 'source')),
            self::clean(self::getString($report, 'url')),
            self::clean(self::getString($report, 'actionType')),
            self::clean(($name ?? '-') . ': ' . ($message ?? ''), self::MAX_MESSAGE_LENGTH, false),
            self::clean(self::getString($report, 'userAgent'), self::MAX_FIELD_LENGTH, false),
        );

        return @file_put_contents($logFile, $line, FILE_APPEND | LOCK_EX) !== false;
    }
}
