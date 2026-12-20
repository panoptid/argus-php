<?php

declare(strict_types=1);

namespace Panoptid\Argus\Tests;

use Panoptid\Argus\Tests\Support\TestCase;

/**
 * This repository is public. Nothing that identifies a private deployment may ever be
 * committed: no internal host name, no server address, no home directory path.
 *
 * The forbidden values are assembled at run time so that this file does not contain them.
 */
final class RepositoryHygieneTest extends TestCase
{
    private const SKIP_DIRECTORIES = ['.git', 'vendor', 'node_modules', '.obsidian', '.idea', '.vscode', '.phpstan.cache'];
    private const SKIP_FILES = ['composer.lock', '.phpunit.result.cache'];

    /**
     * @return array<string, string> relative path => contents
     */
    private static function repositoryFiles(): array
    {
        $root = dirname(__DIR__);
        $files = [];
        $walk = static function (string $directory) use (&$walk, &$files, $root): void {
            foreach ((array) scandir($directory) as $entry) {
                if ($entry === '.' || $entry === '..' || !is_string($entry)) {
                    continue;
                }
                $path = $directory . '/' . $entry;
                if (is_dir($path)) {
                    if (!in_array($entry, self::SKIP_DIRECTORIES, true)) {
                        $walk($path);
                    }
                    continue;
                }
                if (in_array($entry, self::SKIP_FILES, true)) {
                    continue;
                }
                $files[substr($path, strlen($root) + 1)] = (string) file_get_contents($path);
            }
        };
        $walk($root);
        ksort($files);

        return $files;
    }

    public function testRepositoryIsScanned(): void
    {
        $files = self::repositoryFiles();

        foreach (['README.md', 'composer.json', 'src/Client.php', 'tests/RepositoryHygieneTest.php', '.github/workflows/ci.yml'] as $expected) {
            self::assertArrayHasKey($expected, $files);
        }
    }

    public function testWorkflowActionsArePinnedToACommit(): void
    {
        $checked = 0;
        foreach (self::repositoryFiles() as $path => $contents) {
            if (strpos($path, '.github/workflows/') !== 0) {
                continue;
            }
            preg_match_all('/^\s*(?:-\s*)?uses:\s*(\S+)/m', $contents, $matches);
            foreach ($matches[1] as $action) {
                $checked++;
                // A tag can be moved to other code; a full commit SHA cannot.
                self::assertMatchesRegularExpression('/\A[A-Za-z0-9_.\-]+\/[A-Za-z0-9_.\-\/]+@[0-9a-f]{40}\z/', $action, $path);
            }
        }
        self::assertGreaterThan(0, $checked);
    }

    public function testNoPrivateInfrastructureIsNamed(): void
    {
        $forbidden = [
            'superuser home directory' => '/' . 'root' . '/',
            'developer home directory' => '/' . 'home' . '/',
            'macOS home directory' => '/' . 'Users' . '/',
            'private key block' => '-----BEGIN ' . 'PRIVATE',
            'private key block (RSA)' => 'BEGIN RSA ' . 'PRIVATE',
        ];

        foreach (self::repositoryFiles() as $path => $contents) {
            foreach ($forbidden as $what => $needle) {
                self::assertFalse(stripos($contents, $needle), sprintf('%s contains a %s', $path, $what));
            }
        }
    }

    public function testOnlyDocumentationAddressesAreUsed(): void
    {
        foreach (self::repositoryFiles() as $path => $contents) {
            if ($path === 'LICENSE') {
                continue;
            }
            preg_match_all('/(?<![\d.])(\d{1,3})\.(\d{1,3})\.(\d{1,3})\.(\d{1,3})(?![\d.]|\.\d)/', $contents, $matches, PREG_SET_ORDER);
            foreach ($matches as $match) {
                $octets = [(int) $match[1], (int) $match[2], (int) $match[3], (int) $match[4]];
                if (max($octets) > 255) {
                    continue;
                }
                self::assertTrue(self::isDocumentationAddress($octets), sprintf('%s contains the address %s', $path, $match[0]));
            }
        }
    }

    public function testOnlyThePublicEndpointAndExampleDomainsAreUsed(): void
    {
        $allowedHosts = [
            'api.panoptid.online',
            'panoptid.online',
            'github.com',
            'packagist.org',
            'repo.packagist.org',
            'asset-packagist.org',
            'getcomposer.org',
            'img.shields.io',
            'shields.io',
            'www.php.net',
            'php.net',
            'wiki.php.net',
            'www.rfc-editor.org',
            'datatracker.ietf.org',
            'keepachangelog.com',
            'semver.org',
            'www.yiiframework.com',
            'editorconfig.org',
            'opensource.org',
            'www.w3.org',
            'localhost',
            'elsewhere.example.com',
        ];

        foreach (self::repositoryFiles() as $path => $contents) {
            preg_match_all('#\bhttps?://(?:[^/\s@\'"]*@)?([A-Za-z0-9.\-]+)#', $contents, $matches);
            foreach (array_unique($matches[1]) as $host) {
                $host = strtolower(rtrim($host, '.'));
                if ($host === '') {
                    continue;
                }
                $reserved = (bool) preg_match('/(^|\.)example(\.com|\.org|\.net)?$/', $host) || substr($host, -8) === '.example';
                $address = filter_var($host, FILTER_VALIDATE_IP) !== false;
                self::assertTrue(
                    $reserved || $address || in_array($host, $allowedHosts, true),
                    sprintf('%s links to the unexpected host %s', $path, $host)
                );
            }
        }
    }

    /**
     * @param array{0: int, 1: int, 2: int, 3: int} $octets
     */
    private static function isDocumentationAddress(array $octets): bool
    {
        [$a, $b, $c, $d] = $octets;

        return $a === 127                                   // loopback
            || $a === 10                                    // RFC 1918 example
            || ($a === 192 && $b === 0 && $c === 2)         // RFC 5737 TEST-NET-1
            || ($a === 198 && $b === 51 && $c === 100)      // RFC 5737 TEST-NET-2
            || ($a === 203 && $b === 0 && $c === 113)       // RFC 5737 TEST-NET-3
            || [$a, $b, $c, $d] === [8, 8, 8, 8]            // public resolver, the doctor probe
            || [$a, $b, $c, $d] === [0, 0, 0, 0];
    }
}
