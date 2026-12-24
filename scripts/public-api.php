<?php

declare(strict_types=1);

/*
 * Lists what applications may rely on, and counts it:
 *
 * - every class outside an `Internal` namespace, with the constants, properties and methods that it declares. A protected
 *   member counts only where a subclass can use it. A method that an interface of PHP or of a package prescribes does
 *   not count, because the class names that interface.
 * - every setting: environment variables, the configuration of the Symfony bundle and of Laravel, and the options of
 *   their commands.
 *
 * Values of constants, enum cases and defaults are shown but do not count. What is marked `@internal` is left out.
 * The list is kept in `public-api.txt`, so that a change of the public API is a decision that a reviewer sees. It has
 * no types from PHPDoc; `composer types` checks those.
 *
 *     composer api             # fails if the source and the list differ
 *     composer api -- --update # writes the list
 */

use Dapr\Bridge\Symfony\DependencyInjection\Configuration;
use Symfony\Component\Config\Definition\ArrayNode;
use Symfony\Component\Config\Definition\NodeInterface;
use Symfony\Component\Config\Definition\PrototypedArrayNode;
use Symfony\Component\Console\Command\Command;

$root = dirname(__DIR__);
require "$root/vendor/autoload.php";

const LIST_FILE = __DIR__ . '/public-api.txt';

function isInternal(ReflectionClass|ReflectionMethod|ReflectionProperty|ReflectionClassConstant $symbol): bool
{
    return $symbol instanceof ReflectionClass && str_contains($symbol->getName(), '\\Internal\\')
        || str_contains((string) $symbol->getDocComment(), '@internal');
}

/** @return list<ReflectionClass> every class, interface, trait and enum below `src/` */
function classes(string $source): array
{
    $classes = [];
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($source, FilesystemIterator::SKIP_DOTS));
    foreach ($files as $file) {
        $path = substr($file->getPathname(), strlen($source) + 1);
        $name = 'Dapr\\' . strtr(substr($path, 0, -4), '/', '\\');
        // Configuration files and the hints for PhpStorm hold no class.
        if (str_ends_with($path, '.php') && !preg_match('~(^|/)(Resources/|\.)~', $path)) {
            $classes[$name] = new ReflectionClass($name);
        }
    }
    ksort($classes);

    return array_values($classes);
}

/** Whether PHP or a package prescribes the method, or PHP calls it for a debugger. */
function isPrescribed(ReflectionMethod $method): bool
{
    if (!$method->isUserDefined() || $method->getName() === '__debugInfo') {
        return true;
    }
    foreach ($method->getDeclaringClass()->getInterfaces() as $interface) {
        if (!str_starts_with($interface->getName(), 'Dapr\\') && $interface->hasMethod($method->getName())) {
            return true;
        }
    }

    return false;
}

function modifiers(ReflectionMethod|ReflectionProperty|ReflectionClassConstant $member): string
{
    $names = Reflection::getModifierNames($member->getModifiers());
    // Every method of an interface is abstract, and every readonly property has protected(set).
    $implied = ['virtual', ...($member->getDeclaringClass()->isInterface() ? ['abstract'] : [])];
    if ($member instanceof ReflectionProperty && $member->isReadOnly()) {
        $implied[] = 'protected(set)';
    }

    return implode(' ', array_diff($names, $implied));
}

/** The value of a constant, a default or a setting. Objects are shown as they are written in the code. */
function value(mixed $value): string
{
    return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
}

function parameter(ReflectionParameter $parameter): string
{
    // PHP describes it as `Parameter #0 [ <optional> int $limit = 5 ]`, and names the constant that a default comes from.
    $code = preg_replace(['/^Parameter #\d+ \[ <\w+> /', '/ \]$/'], '', (string) $parameter);
    $isNamedValue = $parameter->isDefaultValueAvailable()
        && $parameter->isDefaultValueConstant()
        && !is_object($parameter->getDefaultValue());

    return $isNamedValue ? explode(' = ', $code)[0] . ' = ' . value($parameter->getDefaultValue()) : $code;
}

function method(ReflectionMethod $method): string
{
    $parameters = array_map(parameter(...), $method->getParameters());
    $type = $method->getReturnType() ?? $method->getTentativeReturnType();

    return modifiers($method) . " function {$method->getName()}(" . implode(', ', $parameters) . ')'
        . ($type === null ? '' : ": $type");
}

/** @return list<string> the members that callers, and subclasses if there can be any, may use */
function members(ReflectionClass $class): array
{
    $isPublic = static function (ReflectionMethod|ReflectionProperty|ReflectionClassConstant $member) use ($class): bool {
        $declaring = $member->getDeclaringClass();
        // What another public class or a dependency declares is not listed a second time.
        $isOwn = $declaring->getName() === $class->getName() || str_contains($declaring->getName(), '\\Internal\\');

        return $isOwn && !$member->isPrivate() && ($member->isPublic() || !$class->isFinal()) && !isInternal($member);
    };
    $members = [];
    foreach (array_filter($class->getReflectionConstants(), $isPublic) as $constant) {
        $members[] = $constant->isEnumCase()
            ? "case {$constant->getName()}" . ($constant->getValue() instanceof BackedEnum ? ' = ' . value($constant->getValue()->value) : '')
            : modifiers($constant) . " const {$constant->getName()} = " . value($constant->getValue());
    }
    foreach ($class->isEnum() ? [] : array_filter($class->getProperties(), $isPublic) as $property) {
        $hooks = $property->isVirtual() ? ' { ' . implode('; ', array_keys($property->getHooks())) . '; }' : '';
        $members[] = modifiers($property) . " {$property->getType()} \${$property->getName()}$hooks";
    }
    foreach (array_filter($class->getMethods(), $isPublic) as $method) {
        // A public trait lists its members itself.
        $isFromTrait = array_any(
            $class->getTraits(),
            static fn(ReflectionClass $trait): bool => !isInternal($trait)
                && $trait->hasMethod($method->getName())
                && $trait->getMethod($method->getName())->getFileName() === $method->getFileName(),
        );
        if (!$isFromTrait && !isPrescribed($method)) {
            $members[] = method($method);
        }
    }
    sort($members);

    return $members;
}

function declaration(ReflectionClass $class): string
{
    $kind = match (true) {
        $class->isEnum() => 'enum',
        $class->isInterface() => 'interface',
        $class->isTrait() => 'trait',
        default => ($class->isFinal() ? 'final ' : '') . ($class->isAbstract() ? 'abstract ' : '')
            . ($class->isReadOnly() ? 'readonly ' : '') . 'class',
    };
    $parent = $class->getParentClass();
    // Stringable and Throwable come with every exception, UnitEnum and BackedEnum with every enum.
    $interfaces = array_diff($class->getInterfaceNames(), ['Stringable', 'Throwable', 'UnitEnum', 'BackedEnum']);
    sort($interfaces);

    $traits = array_filter($class->getTraits(), static fn(ReflectionClass $trait): bool => !isInternal($trait));
    // Where an attribute may stand, as the number that PHP gives to `Attribute::TARGET_...`.
    $attribute = $class->getAttributes(Attribute::class)[0] ?? null;

    return ($attribute === null ? '' : "#[Attribute({$attribute->newInstance()->flags})] ")
        . "$kind {$class->getName()}" . ($parent ? " extends {$parent->getName()}" : '')
        . ($interfaces === [] ? '' : ' implements ' . implode(', ', $interfaces))
        . ($traits === [] ? '' : ' uses ' . implode(', ', array_keys($traits)));
}

/** @return list<string> */
function symfonySettings(NodeInterface $node, string $path): array
{
    $default = $node->hasDefaultValue() ? ' = ' . value($node->getDefaultValue()) : '';
    $setting = $path . ($node->isRequired() ? ' (required)' : $default);
    if ($node instanceof PrototypedArrayNode) {
        // A list of settings has a line for each of them, a list of values has one.
        $prototype = $node->getPrototype();

        return $prototype instanceof ArrayNode ? symfonySettings($prototype, "$path.*") : [$setting];
    }
    if (!$node instanceof ArrayNode) {
        return [$setting];
    }

    return array_merge(...array_values(array_map(
        static fn(NodeInterface $child): array => symfonySettings($child, "$path.{$child->getName()}"),
        $node->getChildren(),
    )));
}

/** @return list<string> */
function laravelSettings(array $config, string $path): array
{
    $settings = [];
    foreach ($config as $key => $value) {
        $isGroup = is_array($value) && $value !== [] && !array_is_list($value);
        array_push($settings, ...($isGroup ? laravelSettings($value, "$path.$key") : ["$path.$key = " . value($value)]));
    }

    return $settings;
}

/** @param list<ReflectionClass> $classes
 *  @return list<string> the commands of a bridge with their arguments and options */
function commands(array $classes, string $bridge): array
{
    $commands = [];
    foreach ($classes as $class) {
        if (!$class->isSubclassOf(Command::class) || !str_starts_with($class->getName(), "Dapr\\Bridge\\$bridge\\")) {
            continue;
        }
        $command = $class->newInstanceWithoutConstructor();
        $class->getParentClass()->getConstructor()->invoke($command); // reads the definition, needs no service
        $commands[] = $command->getName();
        foreach ([...$command->getDefinition()->getArguments(), ...$command->getDefinition()->getOptions()] as $input) {
            $commands[] = "{$command->getName()} --{$input->getName()} = " . value($input->getDefault());
        }
    }

    return $commands;
}

/** @param list<ReflectionClass> $classes
 *  @return array<string, list<string>> */
function settings(array $classes, string $source): array
{
    $variables = [];
    foreach ($classes as $class) {
        preg_match_all('/Environment::get\(\'(\w+)\'/', file_get_contents((string) $class->getFileName()), $matches);
        array_push($variables, ...$matches[1]);
    }

    return [
        'environment' => array_values(array_unique($variables)),
        'Symfony' => symfonySettings(new Configuration()->getConfigTreeBuilder()->buildTree(), 'dapr'),
        'Symfony commands' => commands($classes, 'Symfony'),
        'Laravel' => laravelSettings(require "$source/Bridge/Laravel/Resources/config/dapr.php", 'dapr'),
        'Laravel commands' => commands($classes, 'Laravel'),
    ];
}

$classes = classes("$root/src");
$sections = [];
$count = ['classes' => 0, 'members' => 0, 'settings' => 0];
foreach ($classes as $class) {
    if (!isInternal($class)) {
        $members = members($class);
        $count['classes']++;
        $count['members'] += count($members);
        $sections[] = implode("\n    ", [declaration($class), ...$members]);
    }
}
foreach (settings($classes, "$root/src") as $name => $settings) {
    sort($settings);
    $count['settings'] += count($settings);
    $sections[] = implode("\n    ", ["settings: $name", ...$settings]);
}
$list = implode("\n\n", $sections) . "\n";
printf("%d public symbols: %d classes, %d members, %d settings\n", array_sum($count), ...array_values($count));

if (in_array('--update', $argv, true)) {
    file_put_contents(LIST_FILE, $list);
} elseif ($list !== file_get_contents(LIST_FILE)) {
    $actual = tempnam(sys_get_temp_dir(), 'api');
    file_put_contents($actual, $list);
    passthru('diff -U0 ' . escapeshellarg(LIST_FILE) . ' ' . escapeshellarg($actual));
    unlink($actual);
    fwrite(STDERR, "\nThe public API differs from scripts/public-api.txt. If this is an accident, mark the symbol `@internal` or move it into an"
        . "\n`Internal` namespace. If applications need it, run `composer api -- --update` and mention it in CHANGELOG.md.\n");
    exit(1);
}
