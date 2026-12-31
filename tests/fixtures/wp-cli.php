<?php
/** Records WP-CLI commands and their messages. */
namespace {
    defined('WP_CLI') || define('WP_CLI', true);
    defined('ABSPATH') || define('ABSPATH', '/wordpress/');

    class WP_CLI {
        /** @var array<string, callable> */
        public static array $commands = [];
        /** @var list<string> */
        public static array $successes = [];
        /** @var list<string> */
        public static array $warnings = [];
        public static function add_command(string $name, callable $command): void { self::$commands[$name] = $command; }
        public static function success(string $message): void { self::$successes[] = $message; }
        public static function warning(string $message): void { self::$warnings[] = $message; }
        public static function error(string $message): never { throw new \RuntimeException($message); }
    }
}

namespace PAUSATF\Results {
    function sanitize_title(string $title): string { return trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower($title)), '-'); }
}
