<?php
/** Every place that states or tests a minimum PHP version must say the same one. */

namespace PAUSATF\Results\Tests;

use PHPUnit\Framework\TestCase;

final class PhpFloorTest extends TestCase {
    private const FLOOR = '8.5';

    public function test_every_declaration_and_runtime_uses_the_floor(): void {
        $expected = [
            'composer.json' => '/"php": ">=([\d.]+)"/',
            'composer.lock' => '/"platform": \{\s*"php": ">=([\d.]+)"/',
            'pausatf-results.php' => '/Requires PHP:\s*([\d.]+)/',
            'readme.txt' => '/Requires PHP:\s*([\d.]+)/',
            'README.md' => '/PHP ([\d.]+) or newer/',
            'CLAUDE.md' => '/\| PHP \| >= ([\d.]+) \|/',
            'docs/development.md' => '/PHP ([\d.]+) or newer/',
            'tests/e2e/Dockerfile' => '/FROM php:([\d.]+)-cli/',
        ];
        foreach (glob(dirname(__DIR__) . '/.github/workflows/*.yml') ?: [] as $workflow) {
            if (str_contains((string) file_get_contents($workflow), 'php-version:')) {
                $expected['.github/workflows/' . basename($workflow)] = "/php-version: '([\d.]+)'/";
            }
        }
        foreach ($expected as $file => $pattern) {
            preg_match_all($pattern, $this->read($file), $matches);
            self::assertNotSame([], $matches[1], $file);
            self::assertSame([self::FLOOR], array_values(array_unique($matches[1])), $file);
        }

        self::assertMatchesRegularExpression('/phpVersion: 80500\b/', $this->read('phpstan.neon'));
        preg_match_all('/php(\d+\.\d+)/', $this->read('docker-compose.yml'), $images);
        self::assertSame([self::FLOOR], array_values(array_unique($images[1])));
    }

    private function read(string $file): string {
        return (string) file_get_contents(dirname(__DIR__) . '/' . $file);
    }
}
