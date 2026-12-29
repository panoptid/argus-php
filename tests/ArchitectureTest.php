<?php

declare(strict_types=1);

namespace Panoptid\Argus\Tests;

use Panoptid\Argus\Client;
use Panoptid\Argus\Config;
use Panoptid\Argus\ContextSanitizer;
use Panoptid\Argus\Crypto\EntityHasher;
use Panoptid\Argus\Log\LoggerAdapter;
use Panoptid\Argus\Phone\PhoneNormalizerInterface;
use Panoptid\Argus\Tests\Support\TestCase;
use Panoptid\Argus\Transport\CurlTransport;
use Panoptid\Argus\Transport\TransportInterface;
use Panoptid\Argus\Yii2\ArgusClient;

/**
 * Structural rules of the package, checked on the source text itself.
 *
 * They guard the properties a code review cannot keep watching for ever: the core
 * stays framework-free, the code stays valid on PHP 7.4 and silent on PHP 8.5, and
 * every public entry point keeps its fail-open guard.
 */
final class ArchitectureTest extends TestCase
{
    private static function root(): string
    {
        return dirname(__DIR__);
    }

    /**
     * @return array<string, string> relative path => contents
     */
    private static function files(string $directory): array
    {
        $files = [];
        $base = self::root() . '/' . $directory;
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($base, \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if ($file instanceof \SplFileInfo && $file->isFile() && $file->getExtension() === 'php') {
                $relative = $directory . '/' . str_replace('\\', '/', substr($file->getPathname(), strlen($base) + 1));
                $files[$relative] = (string) file_get_contents($file->getPathname());
            }
        }
        ksort($files);

        return $files;
    }

    /**
     * Every PHP file that ships in the package.
     *
     * @return array<string, string>
     */
    private static function shippedFiles(): array
    {
        $files = self::files('src') + self::files('config');
        $files['bin/argus-doctor'] = (string) file_get_contents(self::root() . '/bin/argus-doctor');

        return $files;
    }

    /**
     * Every PHP file of the repository, tests and tools included.
     *
     * @return array<string, string>
     */
    private static function allFiles(): array
    {
        return self::shippedFiles() + self::files('tests') + self::files('tools');
    }

    /**
     * The code of a file with comments removed and string literals emptied.
     */
    private static function code(string $source): string
    {
        $code = '';
        foreach (token_get_all($source) as $token) {
            if (!is_array($token)) {
                $code .= $token;
                continue;
            }
            if ($token[0] === T_COMMENT || $token[0] === T_DOC_COMMENT) {
                // Keep line structure; an attribute is a comment on PHP 7.4 and is dropped as well.
                $code .= str_repeat("\n", substr_count($token[1], "\n"));
                continue;
            }
            if (defined('T_ATTRIBUTE') && $token[0] === constant('T_ATTRIBUTE')) {
                $code .= '#[';
                continue;
            }
            if ($token[0] === T_CONSTANT_ENCAPSED_STRING || $token[0] === T_ENCAPSED_AND_WHITESPACE) {
                $code .= "''";
                continue;
            }
            $code .= $token[1];
        }

        return $code;
    }

    public function testThereIsSomethingToCheck(): void
    {
        self::assertGreaterThan(20, count(self::files('src')));
        self::assertArrayHasKey('src/Client.php', self::files('src'));
        self::assertArrayHasKey('src/Yii2/ArgusClient.php', self::files('src'));
        self::assertArrayHasKey('src/Yii3/ArgusFactory.php', self::files('src'));
    }

    public function testCoreIsFreeOfYii2(): void
    {
        foreach (self::shippedFiles() as $path => $source) {
            if (strncmp($path, 'src/Yii2/', 9) === 0) {
                continue;
            }
            // Checked on the raw text: not even a comment or a PHPDoc type may name a Yii2 class.
            self::assertDoesNotMatchRegularExpression('/\byii\\\\/i', $source, $path . ' references the yii\ namespace');
            self::assertDoesNotMatchRegularExpression('/\bYii::/', $source, $path . ' calls the Yii class');
            self::assertDoesNotMatchRegularExpression('/\buse\s+Yii\s*;/', $source, $path . ' imports the Yii class');
        }
    }

    public function testNothingOutsideTheYii3AdapterNamesYii3Packages(): void
    {
        foreach (self::shippedFiles() as $path => $source) {
            if (strncmp($path, 'src/Yii3/', 9) === 0) {
                continue;
            }
            self::assertDoesNotMatchRegularExpression('/\bYiisoft\\\\/i', $source, $path . ' references the Yiisoft\ namespace');
        }
    }

    public function testCoreDoesNotDependOnTheAdapters(): void
    {
        foreach (self::files('src') as $path => $source) {
            if (strncmp($path, 'src/Yii2/', 9) === 0 || strncmp($path, 'src/Yii3/', 9) === 0) {
                continue;
            }
            self::assertDoesNotMatchRegularExpression('/Panoptid\\\\Argus\\\\Yii[23]\b/', $source, $path);
        }
        foreach (self::files('src/Yii2') as $path => $source) {
            self::assertStringNotContainsString('Yii3', $source, $path);
        }
        foreach (self::files('src/Yii3') as $path => $source) {
            self::assertStringNotContainsString('Yii2', $source, $path);
        }
    }

    public function testNoHardDependencyOnAnyThirdPartyPackage(): void
    {
        foreach (self::files('src') as $path => $source) {
            $code = self::code($source);
            // PSR interfaces are consumed by duck typing: named in PHPDoc and strings only.
            self::assertDoesNotMatchRegularExpression('/\bPsr\\\\/', $code, $path . ' uses a PSR interface in code');
            preg_match_all('/^use\s+([A-Za-z0-9_\\\\]+)/m', $code, $matches);
            foreach ($matches[1] as $import) {
                $allowed = strncmp($import, 'Panoptid\\Argus\\', 15) === 0
                    || (strncmp($path, 'src/Yii2/', 9) === 0 && ($import === 'Yii' || strncmp($import, 'yii\\', 4) === 0));
                self::assertTrue($allowed, $path . ' imports ' . $import);
            }
        }
    }

    public function testEverySourceFileIsStrictNamespacedAndPsr4(): void
    {
        foreach (self::files('src') as $path => $source) {
            self::assertStringStartsWith("<?php\n\ndeclare(strict_types=1);\n\nnamespace Panoptid\\Argus", $source, $path);

            $class = basename($path, '.php');
            $namespace = 'Panoptid\\Argus' . str_replace('/', '\\', substr(dirname($path), 3));
            self::assertStringContainsString('namespace ' . $namespace . ';', $source, $path);
            self::assertMatchesRegularExpression(
                '/^(final |abstract )?(class|interface|trait) ' . preg_quote($class, '/') . '\b/m',
                $source,
                $path . ' must declare ' . $class
            );
            self::assertTrue(
                class_exists($namespace . '\\' . $class) || interface_exists($namespace . '\\' . $class),
                $namespace . '\\' . $class . ' is not autoloadable'
            );
            self::assertStringEndsWith("}\n", $source, $path . ' must end with a single line break');
            self::assertStringNotContainsString("\r", $source, $path);
            self::assertStringNotContainsString("\t", $source, $path);
            self::assertStringNotContainsString('?>', $source, $path);
        }
    }

    public function testNoImplicitlyNullableParameter(): void
    {
        // "Type $x = null" without "?" is deprecated since PHP 8.4.
        $pattern = '/(?<![?|&\w\\\\$])(?!(?:public|private|protected|static|var|const|return|new|case|echo|print|and|or|xor|global)\b)'
            . '([A-Za-z_\\\\][\w\\\\]*)\s+&?(?:\.\.\.)?\$\w+\s*=\s*null\b/i';

        foreach (self::allFiles() as $path => $source) {
            preg_match_all($pattern, self::code($source), $matches);
            self::assertSame([], $matches[0], $path . ' has an implicitly nullable parameter');
        }

        self::assertSame(1, preg_match($pattern, 'function f(string $a = null) {}'), 'the pattern itself works');
        self::assertSame(1, preg_match($pattern, 'function f(\Foo\Bar $a = null) {}'));
        self::assertSame(0, preg_match($pattern, 'function f(?string $a = null, $b = null) { private $c = null; }'));
    }

    public function testNoSyntaxOrFunctionNewerThanPhp74(): void
    {
        $forbidden = [
            'match expression' => '/\bmatch\s*\(/',
            'nullsafe operator' => '/\?->/',
            'readonly modifier' => '/\breadonly\b/',
            'enum declaration' => '/^\s*enum\s+\w+/m',
            'union or intersection type' => '/\bfunction\b[^(]*\((?:[^()]|\([^()]*\))*?[A-Za-z_\\\\][\w\\\\]*\s*[|&]\s*[A-Za-z_\\\\?][\w\\\\]*\s+[&.]*\$/',
            'union return type' => '/\bfunction\b[^{;]*\)\s*:\s*\??[A-Za-z_\\\\][\w\\\\]*\s*\|/',
            'mixed type' => '/(\bmixed\s+[&.]*\$|\bfunction\b[^{;]*\)\s*:\s*\??mixed\b)/',
            'static, never or null return type' => '/\bfunction\b[^{;]*\)\s*:\s*\??(static|never|null|false|true)\b/',
            'constructor property promotion' => '/__construct\s*\((?:[^()]|\([^()]*\))*\b(public|protected|private)\b/',
            'catch without a variable' => '/\bcatch\s*\([^$()]*\)/',
            'trailing comma in a parameter list' => '/\bfunction\b[^(]*\((?:[^()]|\([^()]*\))*,\s*\)/',
            'trailing comma in a closure use list' => '/\buse\s*\([^()]*,\s*\)/',
            '::class on an object' => '/\$\w+::class\b/',
            'throw expression' => '/(\?\?|\?:|=>)\s*throw\b/',
            'named argument' => '/[(,]\s*[a-zA-Z_]\w*:\s+(?!:)/',
            'first-class callable' => '/\(\s*\.\.\.\s*\)/',
            'new in initializer or enum const' => '/\bnew\s+class\s*\(.*\)\s*extends\s+\w+\s*implements\b.*\breadonly\b/',
            'PHP 8 string function' => '/\b(str_contains|str_starts_with|str_ends_with|array_is_list|get_debug_type|get_resource_id|fdiv|array_find|array_any|array_all|json_validate|mb_str_pad|str_increment)\s*\(/',
            'numeric literal with an explicit octal prefix' => '/\b0o[0-7]+\b/i',
        ];

        foreach (self::allFiles() as $path => $source) {
            $code = self::code($source);
            foreach ($forbidden as $what => $pattern) {
                self::assertDoesNotMatchRegularExpression($pattern, $code, $path . ': ' . $what);
            }
        }
    }

    public function testNoFunctionThatNeedsAnUndeclaredExtension(): void
    {
        // composer.json requires ext-curl and ext-json only (plus what is always compiled in).
        $pattern = '/(?<![\w>:\\\\$])(mb_\w+|iconv\w*|ctype_\w+|intl\w*|bc\w+|gmp_\w+|openssl_\w+|sodium_\w+|simplexml_\w+|utf8_encode|utf8_decode|posix_\w+|pcntl_\w+)\s*\(/';

        foreach (self::shippedFiles() as $path => $source) {
            preg_match_all($pattern, self::code($source), $matches);
            self::assertSame([], $matches[1], $path . ' calls a function of an extension the package does not require');
        }
    }

    public function testCurlHandlesAreNeverClosedOrProbedOnPhp8(): void
    {
        $closes = 0;
        foreach (self::shippedFiles() as $path => $source) {
            $code = self::code($source);
            self::assertDoesNotMatchRegularExpression('/\bis_resource\s*\(/', $code, $path . ': a cURL handle is an object on PHP 8');
            self::assertDoesNotMatchRegularExpression('/\bcurl_(share_close|multi_close)\s*\(/', $code, $path);

            $offset = 0;
            while (preg_match('/\bcurl_close\s*\(/', $code, $match, PREG_OFFSET_CAPTURE, $offset) === 1) {
                $position = (int) $match[0][1];
                $before = substr($code, max(0, $position - 200), min(200, $position));
                self::assertMatchesRegularExpression(
                    '/if\s*\(\s*PHP_VERSION_ID\s*<\s*80000\s*\)\s*\{[^}]*\z/',
                    $before,
                    $path . ': curl_close() must sit inside "if (PHP_VERSION_ID < 80000) { ... }"'
                );
                $closes++;
                $offset = $position + 10;
            }
        }
        self::assertSame(1, $closes, 'exactly one guarded curl_close() is expected, in CurlTransport');
    }

    public function testPersistentShareIsUsedOnlyBehindFunctionExists(): void
    {
        $source = self::files('src')['src/Transport/CurlTransport.php'];

        self::assertSame(1, preg_match_all('/[^\'"]\bcurl_share_init_persistent\s*\(/', self::code($source)));
        self::assertMatchesRegularExpression(
            '/function_exists\(\'curl_share_init_persistent\'\)\)\s*\{.*curl_share_init_persistent\(\$locks\)/s',
            $source
        );
    }

    public function testCurlRequestsAreHardened(): void
    {
        $source = self::files('src')['src/Transport/CurlTransport.php'];

        foreach ([
            'CURLOPT_FOLLOWLOCATION => false',
            'CURLOPT_MAXREDIRS => 0',
            'CURLOPT_SSL_VERIFYPEER => true',
            'CURLOPT_SSL_VERIFYHOST => 2',
            'CURLOPT_CONNECTTIMEOUT_MS => $connectTimeoutMs',
            'CURLOPT_TIMEOUT_MS => $timeoutMs',
            'CURLOPT_NOSIGNAL => true',
            "'Expect:'",
            '$timeoutMs = max(1, $timeoutMs);',
            '$connectTimeoutMs = max(1, min($connectTimeoutMs, $timeoutMs));',
        ] as $needle) {
            self::assertStringContainsString($needle, $source);
        }
        // The second-granularity options would round a sub-second timeout down to "no timeout".
        self::assertDoesNotMatchRegularExpression('/CURLOPT_(CONNECT)?TIMEOUT\b(?!_MS)/', $source);
        self::assertStringNotContainsString('CURLOPT_SSL_VERIFYPEER => false', $source);
    }

    public function testAddressesAreNeverPercentEncoded(): void
    {
        foreach (self::files('src') as $path => $source) {
            self::assertDoesNotMatchRegularExpression(
                '/\b(rawurlencode|urlencode|http_build_query)\s*\(/',
                self::code($source),
                $path . ': an IPv6 address must reach the URL path verbatim'
            );
        }

        $client = self::files('src')['src/Client.php'];
        self::assertStringContainsString("'/v1/netintel/' . \$ip", $client);
        self::assertStringContainsString("'/lookup/' . \$ip", $client);
        self::assertSame(3, substr_count($client, 'filter_var($ip, FILTER_VALIDATE_IP) === false'));
    }

    public function testSensitiveParameterAttributeIsAlwaysAloneOnItsLine(): void
    {
        $count = 0;
        foreach (self::allFiles() as $path => $source) {
            foreach (explode("\n", $source) as $number => $line) {
                if (strpos($line, '#[') === false || strpos($line, "'#[") !== false || strpos($line, '/#[') !== false) {
                    continue;
                }
                if (strncmp($path, 'tests/', 6) === 0 && strpos(ltrim($line), '#[') !== 0) {
                    continue;
                }
                // On PHP 7.4 "#[" starts a comment that runs to the end of the line, so
                // anything else on that line would silently disappear.
                self::assertSame('#[\SensitiveParameter]', trim($line), sprintf('%s:%d', $path, $number + 1));
                $count++;
            }
        }
        self::assertGreaterThan(20, $count);
    }

    public function testSecretsAndIdentifiersAreMarkedSensitive(): void
    {
        if (PHP_VERSION_ID < 80000) {
            self::markTestSkipped('Attributes can be reflected from PHP 8.0.');
        }

        $expected = [
            [Config::class, '__construct', ['apiKey', 'hmacSecret', 'options']],
            [Config::class, 'fromArray', ['options']],
            [Config::class, 'fromEnv', ['overrides', 'env']],
            [EntityHasher::class, '__construct', ['secret']],
            [EntityHasher::class, 'hash', ['canonical']],
            [EntityHasher::class, 'hashPhone', ['e164']],
            [EntityHasher::class, 'hashAccount', ['accountId']],
            [EntityHasher::class, 'hashDevice', ['deviceId']],
            [Client::class, 'evaluate', ['params']],
            [Client::class, 'evaluateOtpSend', ['params']],
            [Client::class, 'evaluateLoginAttempt', ['params']],
            [Client::class, 'normalizePhone', ['raw']],
            [Client::class, 'resolveIp', ['params']],
            [Client::class, 'scalarString', ['value']],
            [ContextSanitizer::class, 'sanitize', ['raw']],
            [PhoneNormalizerInterface::class, 'normalize', ['raw']],
            [TransportInterface::class, 'request', ['headers']],
            [CurlTransport::class, 'request', ['headers']],
            [LoggerAdapter::class, '__construct', ['secrets']],
            [ArgusClient::class, 'evaluateOtpSend', ['params']],
            [ArgusClient::class, 'evaluateLoginAttempt', ['params']],
            [ArgusClient::class, 'normalizeE164', ['raw']],
            [ArgusClient::class, 'hmacEntity', ['canonical']],
        ];

        foreach ($expected as [$class, $method, $parameters]) {
            $reflection = new \ReflectionMethod($class, $method);
            $sensitive = [];
            foreach ($reflection->getParameters() as $parameter) {
                foreach ($parameter->getAttributes() as $attribute) {
                    if ($attribute->getName() === 'SensitiveParameter') {
                        $sensitive[] = $parameter->getName();
                    }
                }
            }
            foreach ($parameters as $name) {
                self::assertContains($name, $sensitive, sprintf('%s::%s($%s) must be #[\SensitiveParameter]', $class, $method, $name));
            }
        }
    }

    public function testEveryPublicBoundaryCatchesThrowable(): void
    {
        $boundaries = [
            [Client::class, ['evaluate', 'recordOutcome', 'netIntel', 'lookup', 'flushDeferredEvents', 'handleShutdown', 'normalizePhone']],
            [ArgusClient::class, ['recordOutcome', 'netIntel', 'lookup', 'flushDeferredEvents', 'normalizeE164', 'evaluateEvent']],
            [CurlTransport::class, ['request']],
            [LoggerAdapter::class, ['log']],
        ];

        foreach ($boundaries as [$class, $methods]) {
            foreach ($methods as $name) {
                $method = new \ReflectionMethod($class, $name);
                $lines = array_slice(
                    (array) file((string) $method->getFileName()),
                    (int) $method->getStartLine() - 1,
                    (int) $method->getEndLine() - (int) $method->getStartLine() + 1
                );
                $body = implode('', $lines);
                self::assertStringContainsString('} catch (\Throwable $', $body, $class . '::' . $name . '() must not let anything escape');
                self::assertStringNotContainsString('throw ', self::code('<?php ' . $body), $class . '::' . $name . '() must not throw');
            }
        }

        // The convenience methods are thin wrappers around the guarded ones.
        foreach (['evaluateOtpSend', 'evaluateLoginAttempt'] as $name) {
            self::assertSame(Client::class, (new \ReflectionMethod(Client::class, $name))->getDeclaringClass()->getName());
        }
    }

    public function testComposerManifestKeepsItsPromises(): void
    {
        $composer = json_decode((string) file_get_contents(self::root() . '/composer.json'), true);

        self::assertSame('panoptid/argus-php', $composer['name']);
        self::assertSame('library', $composer['type']);
        self::assertSame('MIT', $composer['license']);
        self::assertSame(['php' => '^7.4 || ^8.0', 'ext-curl' => '*', 'ext-json' => '*'], $composer['require']);
        self::assertSame(['yiisoft/yii2' => '<2.0.14'], $composer['conflict']);
        self::assertArrayNotHasKey('replace', $composer);
        self::assertArrayNotHasKey('provide', $composer);
        self::assertSame(['bin/argus-doctor'], $composer['bin']);
        self::assertSame(['Panoptid\\Argus\\' => 'src/'], $composer['autoload']['psr-4']);
        foreach (['yiisoft/yii2', 'yiisoft/config', 'psr/log', 'psr/simple-cache', 'giggsey/libphonenumber-for-php'] as $package) {
            self::assertArrayHasKey($package, $composer['suggest']);
        }
        self::assertSame('^9.6', $composer['require-dev']['phpunit/phpunit']);
        self::assertArrayHasKey('phpstan/phpstan', $composer['require-dev']);
        self::assertArrayHasKey('yiisoft/yii2', $composer['require-dev']);
        self::assertSame(
            [['type' => 'composer', 'url' => 'https://asset-packagist.org']],
            $composer['repositories']
        );
        self::assertTrue(is_executable(self::root() . '/bin/argus-doctor') || DIRECTORY_SEPARATOR === '\\');
        self::assertStringStartsWith("#!/usr/bin/env php\n<?php\n", (string) file_get_contents(self::root() . '/bin/argus-doctor'));
    }

    public function testDistributionArchiveLeavesDevelopmentFilesOut(): void
    {
        $attributes = (string) file_get_contents(self::root() . '/.gitattributes');

        foreach (['/.github', '/tests', '/tools', '/phpunit.xml.dist', '/phpstan.neon.dist', '/.gitattributes', '/.gitignore', '/.editorconfig'] as $path) {
            self::assertMatchesRegularExpression('/^' . preg_quote($path, '/') . '\s+export-ignore$/m', $attributes, $path);
        }
        foreach (['/src', '/config', '/bin', '/README.md', '/LICENSE', '/composer.json'] as $path) {
            self::assertDoesNotMatchRegularExpression('/^' . preg_quote($path, '/') . '\s+export-ignore$/m', $attributes, $path);
        }
    }

    public function testDefaultsDocumentedInTheReadmeMatchTheCode(): void
    {
        $readme = (string) file_get_contents(self::root() . '/README.md');

        self::assertSame(300, Config::DEFAULT_CONNECT_TIMEOUT_MS);
        self::assertSame(500, Config::DEFAULT_TIMEOUT_MS);
        self::assertSame(1000, Config::DEFAULT_EVENTS_TIMEOUT_MS);
        self::assertSame(20, Config::MIN_TIMEOUT_MS);
        self::assertSame(10000, Config::MAX_TIMEOUT_MS);
        self::assertSame('https://api.panoptid.online', Config::DEFAULT_BASE_URL);

        foreach (array_keys((new Config('k', 's', ['enabled' => false]))->toArray()) as $option) {
            self::assertStringContainsString('`' . $option . '`', $readme, 'README must document the ' . $option . ' option');
        }
        foreach (array_keys(Config::ENV_MAP) as $variable) {
            self::assertStringContainsString($variable, $readme, 'README must document ' . $variable);
        }
        // The golden vectors of the hashing specification.
        self::assertStringContainsString('v1:923fb98cfaf77595120b6d2b1fe09e6f1c58c322e5036ff330a9b3cb00fdd895', $readme);
        self::assertStringContainsString('v1:24363bf60b9ba37e0bcb2951948937c5c5baf68e9f2a58ab066033c1b377c7b5', $readme);
        self::assertStringContainsString('v1:abbdffc03dc5b79c796e787ce1c5732ccb59ac0d40ea60e1ab9b0b03fc695a08', $readme);
        self::assertStringContainsString('maskVars', $readme);
        self::assertStringContainsString('argus-doctor', $readme);

        $changelog = (string) file_get_contents(self::root() . '/CHANGELOG.md');
        self::assertStringContainsString('## [' . Client::VERSION . ']', $changelog, 'CHANGELOG must describe the current version');
    }

    public function testSecurityPolicyListsCurrentMajorVersion(): void
    {
        self::assertSame(1, preg_match('/\A([0-9]+)\./', Client::VERSION, $match));
        $major = $match[1];
        $security = (string) file_get_contents(self::root() . '/SECURITY.md');

        self::assertMatchesRegularExpression(
            '/^\|\s*' . preg_quote($major, '/') . '\.x\s*\|\s*yes\s*\|\r?$/m',
            $security,
            sprintf('SECURITY.md must list %s.x as supported (matching Client::VERSION %s)', $major, Client::VERSION)
        );
    }
}
