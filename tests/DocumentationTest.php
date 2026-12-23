<?php

declare(strict_types=1);

use Dapr\Client\DaprClient;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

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
            preg_match_all('/\$client->(\w+)->(\w+)(\((?:[^()]++|(?3))*\))/', $code, $calls, PREG_SET_ORDER);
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
        $markdown = (string) file_get_contents(self::path($document));
        preg_match_all('/^```php\n(.*?)^```$/ms', $markdown, $matches, PREG_OFFSET_CAPTURE);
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

    private static function path(string $document): string
    {
        return dirname(__DIR__) . '/' . $document;
    }
}
