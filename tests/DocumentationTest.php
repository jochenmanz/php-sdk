<?php

declare(strict_types=1);

namespace Dapr\Tests;

use Dapr\Client\DaprClient;
use ParseError;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use ReflectionParameter;
use ReflectionProperty;

/**
 * Verifies PHP snippets in the readme, guides, upgrade guide and agent skill against the source code.
 */
class DocumentationTest extends TestCase
{
    private const string SKILL = 'resources/boost/skills/dapr-php-sdk/SKILL.md';

    #[DataProvider('documents')]
    public function testSnippetsParse(string $document): void
    {
        foreach (self::snippets($document) as $line => $code) {
            try {
                self::assertNotSame([], token_get_all($code, TOKEN_PARSE));
            } catch (ParseError $error) {
                self::fail("{$document}, snippet at line {$line}: {$error->getMessage()}");
            }
        }
        self::assertFileExists(self::path($document));
    }

    #[DataProvider('documents')]
    public function testSnippetsNameOnlyExistingClasses(string $document): void
    {
        foreach (self::snippets($document) as $line => $code) {
            foreach (token_get_all($code) as $token) {
                $name = is_array($token) && in_array($token[0], [T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED], true)
                    ? ltrim($token[1], '\\')
                    : '';
                if (str_starts_with($name, 'Dapr\\')) {
                    self::assertTrue(
                        class_exists($name) || interface_exists($name),
                        "{$document}, snippet at line {$line}: {$name} does not exist",
                    );
                }
            }
        }
        self::assertFileExists(self::path($document));
    }

    /**
     * Checks `$client->state->save(...)`: the building block, the method and the names of named arguments.
     */
    #[DataProvider('documents')]
    public function testSnippetsCallTheClientAsItIs(string $document): void
    {
        foreach (self::snippets($document) as $line => $code) {
            preg_match_all('/\$(?:client|dapr|this->dapr)->(\w+)->(\w+)(\((?:[^()]++|(?3))*\))/', $code, $calls, PREG_SET_ORDER);
            foreach ($calls as [, $block, $method, $arguments]) {
                $where = "{$document}, snippet at line {$line}: \$client->{$block}->{$method}()";
                self::assertTrue(property_exists(DaprClient::class, $block), $where);
                $type = (string) new ReflectionProperty(DaprClient::class, $block)->getType();
                self::assertTrue(method_exists($type, $method), $where);

                // Inspect only this call's direct arguments, excluding nested calls and array literals.
                $own = preg_replace('/(?<!^)(\((?:[^()]++|(?1))*\)|\[(?:[^\[\]]++|(?1))*\])/', '', $arguments) ?? '';
                preg_match_all('/[(,]\s*(\w+):(?!:)/', $own, $named);
                $parameters = array_map(
                    static fn(ReflectionParameter $parameter): string => $parameter->getName(),
                    new ReflectionMethod($type, $method)->getParameters(),
                );
                self::assertSame([], array_diff($named[1], $parameters), "{$where} has no such parameter");
            }
        }
        self::assertFileExists(self::path($document));
    }

    #[DataProvider('documents')]
    #[DataProvider('documentsWithLinksOnly')]
    public function testLinksLeadToAFileAndAHeading(string $document): void
    {
        preg_match_all('/\]\((?!https?:)([^)#]*)(?:#([^)]+))?\)/', self::text($document), $links, PREG_SET_ORDER);
        foreach ($links as $link) {
            $file = $link[1] === '' ? $document : dirname($document) . "/{$link[1]}";
            self::assertFileExists(self::path($file), "{$document} links to {$link[0]}");
            if (($link[2] ?? '') !== '') {
                self::assertContains($link[2], self::anchors($file), "{$document} links to {$link[0]}");
            }
        }
        self::assertFileExists(self::path($document));
    }

    /**
     * Builds the project of the getting-started guide from its text and runs the test that the reader writes.
     */
    public function testTheFirstAppWorksAsWritten(): void
    {
        $project = sys_get_temp_dir() . '/dapr-first-app-' . bin2hex(random_bytes(4));
        foreach (self::snippets('docs/getting-started.md') as $code) {
            if (preg_match('~^<\?php\n// (\S+)\n~', $code, $file) === 1) {
                $path = "{$project}/{$file[1]}";
                is_dir(dirname($path)) || mkdir(dirname($path), recursive: true);
                file_put_contents($path, $code);
            }
        }
        $autoload = var_export(dirname(__DIR__) . '/vendor/autoload.php', true);
        file_put_contents("{$project}/bootstrap.php", <<<PHP
            <?php
            \$loader = require {$autoload};
            \$loader->addPsr4('Acme\\\\Shop\\\\', __DIR__ . '/src');
            PHP);

        $phpunit = [PHP_BINARY, dirname(__DIR__) . '/vendor/bin/phpunit', '--no-configuration', '--do-not-cache-result'];
        $command = [...$phpunit, '--bootstrap', "{$project}/bootstrap.php", "{$project}/tests"];
        exec(implode(' ', array_map(escapeshellarg(...), $command)) . ' 2>&1', $output, $status);
        array_map(unlink(...), glob("{$project}/{,*/}*.php", GLOB_BRACE) ?: []);
        array_map(rmdir(...), [...(glob("{$project}/*") ?: []), $project]);

        self::assertSame(0, $status, implode("\n", $output));
        self::assertStringContainsString('OK (1 test', implode("\n", $output));
    }

    /** @return iterable<string, array{string}> */
    public static function documentsWithLinksOnly(): iterable
    {
        foreach (['GLOSSARY.md', 'CONTRIBUTING.md', 'examples/README.md'] as $document) {
            yield $document => [$document];
        }
    }

    /** @return iterable<string, array{string}> */
    public static function documents(): iterable
    {
        $guides = array_map(basename(...), glob(dirname(__DIR__) . '/docs/*.md') ?: []);
        foreach (['readme.md', 'UPGRADE-2.0.md', self::SKILL, ...array_map(static fn(string $name): string => "docs/{$name}", $guides)] as $document) {
            yield $document => [$document];
        }
    }

    public function testTheSkillIsOneAgentsCanLoad(): void
    {
        $skill = (string) file_get_contents(self::path(self::SKILL));

        self::assertSame(1, preg_match('/\A---\nname: (\S+)\ndescription: (.+)\n(?:\w+: .+\n)*---\n/', $skill, $matter));
        self::assertSame(basename(dirname(self::SKILL)), $matter[1]);
        self::assertLessThanOrEqual(1024, strlen($matter[2]), 'exceeds Agent Skills description limit');

        // Referenced documentation files must ship with the package.
        preg_match_all('/^\| `([\w.\/-]+\.md)` \|/m', $skill, $files);
        self::assertNotSame([], $files[1]);
        foreach ($files[1] as $file) {
            self::assertFileExists(self::path($file));
        }
        // scripts/check-package.php checks the archive itself.
        self::assertDoesNotMatchRegularExpression(
            '~^/(docs|resources)/?\s~m',
            (string) file_get_contents(self::path('.gitattributes')),
        );
    }

    /**
     * @return array<int, string> PHP snippets as complete files, keyed by starting line number
     */
    private static function snippets(string $document): array
    {
        $markdown = self::text($document);
        preg_match_all('/^ *```php\n(.*?)^ *```$/ms', $markdown, $matches, PREG_OFFSET_CAPTURE);
        $snippets = [];
        foreach ($matches[1] as [$code, $offset]) {
            if (str_starts_with($code, '// 1.x')) {
                continue; // the upgrade guide shows the old code next to the new one
            }
            $code = str_starts_with($code, '<?php') ? $code : "<?php\n{$code}";
            // `[...]` marks omitted snippet content.
            $snippets[substr_count($markdown, "\n", 0, $offset) + 1] = str_replace(['[...]', ', ...)'], ['[]', ')'], $code);
        }

        return $snippets;
    }

    /**
     * @return list<string> the anchors that GitHub gives to the headings of a document
     */
    private static function anchors(string $document): array
    {
        $prose = preg_replace('/^ *```.*?^ *```$/ms', '', self::text($document)) ?? '';
        preg_match_all('/^#+ (.+)$/m', $prose, $headings);

        return array_map(
            static fn(string $heading): string => str_replace(
                ' ',
                '-',
                preg_replace('/[^\w\- ]/u', '', mb_strtolower($heading)) ?? '',
            ),
            $headings[1],
        );
    }

    private static function text(string $document): string
    {
        return (string) file_get_contents(self::path($document));
    }

    private static function path(string $document): string
    {
        return dirname(__DIR__) . '/' . $document;
    }
}
