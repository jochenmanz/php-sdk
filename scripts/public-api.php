<?php

declare(strict_types=1);

/*
 * Shows how the public API differs from another version, and counts it. Nothing is stored: both lists are built from the
 * source each time.
 *
 *     composer api                    # the working tree against the commit where this branch left origin/main
 *     composer api -- v2.0.0          # against any other commit, branch or tag
 *     composer api -- --strict v2.0.0 # fails when something public was removed or changed; for releases after 2.0.
 *                                     # What is marked `@experimental` may change
 *
 * What counts:
 *
 * - every class outside an `Internal` namespace, with the constants, properties and methods that it declares. A protected
 *   member counts only where a subclass can use it. A method that an interface of PHP or of a package prescribes does
 *   not count, because the class names that interface.
 * - every setting: environment variables, the configuration of the Symfony bundle and of Laravel, and the options of
 *   their commands.
 *
 * What is marked `@internal` is left out. Types that stand only in PHPDoc do not show; `composer types` checks those.
 */

use Dapr\Bridge\Symfony\DependencyInjection\Configuration;
use Symfony\Component\Config\Definition\ArrayNode;
use Symfony\Component\Config\Definition\NodeInterface;
use Symfony\Component\Config\Definition\PrototypedArrayNode;
use Symfony\Component\Console\Command\Command;

const EXPERIMENTAL = ' (experimental)';

function isInternal(ReflectionClass|ReflectionMethod|ReflectionProperty|ReflectionClassConstant $symbol): bool
{
    return $symbol instanceof ReflectionClass && str_contains($symbol->getName(), '\\Internal\\')
        || str_contains((string) $symbol->getDocComment(), '@internal');
}

function stability(ReflectionClass|ReflectionMethod|ReflectionProperty $symbol): string
{
    return str_contains((string) $symbol->getDocComment(), '@experimental') ? EXPERIMENTAL : '';
}

/** @return list<ReflectionClass> every class, interface, trait and enum below `$source` */
function classes(string $source): array
{
    $classes = [];
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($source, FilesystemIterator::SKIP_DOTS));
    foreach ($files as $file) {
        $path = substr($file->getPathname(), strlen($source) + 1);
        // Configuration files and the hints for PhpStorm hold no class.
        if (str_ends_with($path, '.php') && !preg_match('~(^|/)(Resources/|\.)~', $path)) {
            $class = new ReflectionClass('Dapr\\' . strtr(substr($path, 0, -4), '/', '\\'));
            if ($class->getFileName() !== $file->getPathname()) {
                throw new LogicException("{$class->getName()} was loaded from {$class->getFileName()}, not from $source");
            }
            $classes[] = $class;
        }
    }

    return $classes;
}

/** Whether PHP or a package prescribes the method, or PHP calls it for a debugger. */
function isPrescribed(ReflectionMethod $method): bool
{
    $class = $method->getDeclaringClass();
    $parent = $class->getParentClass();

    return !$method->isUserDefined() || $method->getName() === '__debugInfo' || array_any(
        [...$class->getInterfaces(), ...($parent ? [$parent] : [])],
        static fn(ReflectionClass $origin): bool => !str_starts_with($origin->getName(), 'Dapr\\')
            && $origin->hasMethod($method->getName())
            && !$origin->getMethod($method->getName())->isConstructor(),
    );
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

/** The value of a constant, a default or a setting. */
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

/** @return list<string> the members that callers, and subclasses if there can be any, may use */
function members(ReflectionClass $class): array
{
    $isPublic = static function (ReflectionMethod|ReflectionProperty|ReflectionClassConstant $member) use ($class): bool {
        $declaring = $member->getDeclaringClass();
        // What another public class or a dependency declares is not listed a second time.
        $isOwn = $declaring->getName() === $class->getName() || str_contains($declaring->getName(), '\\Internal\\');

        return $isOwn && !$member->isPrivate() && ($member->isPublic() || !$class->isFinal()) && !isInternal($member);
    };
    // A public trait lists its members itself.
    $isFromTrait = static fn(ReflectionMethod $method): bool => array_any(
        $class->getTraits(),
        static fn(ReflectionClass $trait): bool => !isInternal($trait)
            && $trait->hasMethod($method->getName())
            && $trait->getMethod($method->getName())->getFileName() === $method->getFileName(),
    );
    $members = [];
    foreach (array_filter($class->getReflectionConstants(), $isPublic) as $constant) {
        $value = $constant->getValue();
        $members[] = $constant->isEnumCase()
            ? "case {$constant->getName()}" . ($value instanceof BackedEnum ? ' = ' . value($value->value) : '')
            : modifiers($constant) . " const {$constant->getName()} = " . value($value);
    }
    foreach ($class->isEnum() ? [] : array_filter($class->getProperties(), $isPublic) as $property) {
        $hooks = $property->isVirtual() ? ' { ' . implode('; ', array_keys($property->getHooks())) . '; }' : '';
        $members[] = modifiers($property) . " {$property->getType()} \${$property->getName()}$hooks" . stability($property);
    }
    foreach (array_filter($class->getMethods(), $isPublic) as $method) {
        if (!$isFromTrait($method) && !isPrescribed($method)) {
            $parameters = implode(', ', array_map(parameter(...), $method->getParameters()));
            $type = $method->hasReturnType() ? ": {$method->getReturnType()}" : '';
            $members[] = modifiers($method) . " function {$method->getName()}($parameters)$type" . stability($method);
        }
    }

    return $members;
}

function declaration(ReflectionClass $class): string
{
    $kind = match (true) {
        $class->isEnum() => 'enum',
        $class->isInterface() => 'interface',
        $class->isTrait() => 'trait',
        default => implode(' ', [...Reflection::getModifierNames($class->getModifiers()), 'class']),
    };
    $parent = $class->getParentClass();
    // Stringable and Throwable come with every exception, UnitEnum and BackedEnum with every enum.
    $interfaces = array_diff($class->getInterfaceNames(), ['Stringable', 'Throwable', 'UnitEnum', 'BackedEnum']);
    sort($interfaces);
    $traits = array_filter($class->getTraits(), static fn(ReflectionClass $trait): bool => !isInternal($trait));
    // Where an attribute may stand, as the number that PHP gives to `Attribute::TARGET_...`.
    $attribute = $class->getAttributes(Attribute::class)[0] ?? null;

    return ($attribute === null ? '' : "#[Attribute({$attribute->newInstance()->flags})] ") . $kind
        . ($parent ? " extends {$parent->getName()}" : '')
        . ($interfaces === [] ? '' : ' implements ' . implode(', ', $interfaces))
        . ($traits === [] ? '' : ' uses ' . implode(', ', array_keys($traits)));
}

/** @return list<string> */
function symfonySettings(NodeInterface $node, string $path): array
{
    if ($node instanceof PrototypedArrayNode && $node->getPrototype() instanceof ArrayNode) {
        return symfonySettings($node->getPrototype(), "$path.*");
    }
    if ($node instanceof ArrayNode && !$node instanceof PrototypedArrayNode) {
        return array_merge(...array_values(array_map(
            static fn(NodeInterface $child): array => symfonySettings($child, "$path.{$child->getName()}"),
            $node->getChildren(),
        )));
    }

    return [$path . ($node->isRequired() ? ' (required)' : ($node->hasDefaultValue() ? ' = ' . value($node->getDefaultValue()) : ''))];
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

/** @return list<string> the command with its arguments and options */
function commands(ReflectionClass $class): array
{
    $command = $class->newInstanceWithoutConstructor();
    $class->getParentClass()->getConstructor()->invoke($command); // reads the definition, needs no service
    $inputs = [...$command->getDefinition()->getArguments(), ...$command->getDefinition()->getOptions()];

    return [$command->getName(), ...array_map(
        static fn(object $input): string => "{$command->getName()} --{$input->getName()} = " . value($input->getDefault()),
        array_values($inputs),
    )];
}

/** @return array{classes: list<string>, members: list<string>, settings: list<string>} */
function publicApi(string $source): array
{
    $api = ['classes' => [], 'members' => [], 'settings' => []];
    foreach (classes($source) as $class) {
        if (!isInternal($class)) {
            $stability = stability($class);
            $api['classes'][] = "{$class->getName()}: " . declaration($class) . $stability;
            array_push($api['members'], ...array_map(
                static fn(string $member): string => "{$class->getName()}: $member$stability",
                members($class),
            ));
        }
        if ($class->isSubclassOf(Command::class)) {
            $bridge = explode('\\', $class->getName())[2];
            array_push($api['settings'], ...array_map(static fn(string $line): string => "$bridge command: $line", commands($class)));
        }
        preg_match_all('/Environment::get\(\'(\w+)\'/', file_get_contents((string) $class->getFileName()), $variables);
        array_push($api['settings'], ...array_map(static fn(string $name): string => "Environment: $name", $variables[1]));
    }
    $symfony = symfonySettings(new Configuration()->getConfigTreeBuilder()->buildTree(), 'dapr');
    $laravel = laravelSettings(require "$source/Bridge/Laravel/Resources/config/dapr.php", 'dapr');
    foreach (['Symfony' => $symfony, 'Laravel' => $laravel] as $name => $settings) {
        array_push($api['settings'], ...array_map(static fn(string $setting): string => "$name: $setting", $settings));
    }

    return array_map(static fn(array $lines): array => array_values(array_unique($lines)), $api);
}

/** @param list<string> $command */
function run(array $command): string
{
    $process = proc_open($command, [1 => ['pipe', 'w']], $pipes);
    $output = stream_get_contents($pipes[1]);
    if (proc_close($process) !== 0) {
        fwrite(STDERR, $output . "\nFailed: " . implode(' ', $command) . "\n");
        exit(2);
    }

    return trim($output);
}

function isExperimental(string $line): bool
{
    return str_ends_with($line, EXPERIMENTAL);
}

/** @param array<string, list<string>> $api */
function counts(array $api): string
{
    $count = array_map(count(...), $api);

    $experimental = count(array_filter(array_merge(...array_values($api)), isExperimental(...)));

    return array_sum($count) . " ({$count['classes']} classes, {$count['members']} members, {$count['settings']} settings)"
        . ($experimental === 0 ? '' : ", $experimental of them experimental");
}

$root = dirname(__DIR__);
$loader = require "$root/vendor/autoload.php";

// PHP can load a class only once, so each side is read in a process of its own.
if (($argv[1] ?? '') === '--list') {
    ini_set('display_errors', 'stderr'); // the output is JSON
    $loader->setPsr4('Dapr\\', $argv[2]);
    exit(json_encode(publicApi($argv[2]), JSON_THROW_ON_ERROR));
}

$isStrict = in_array('--strict', $argv, true);
$ref = array_values(array_diff(array_slice($argv, 1), ['--strict']))[0] ?? run(['git', '-C', $root, 'merge-base', 'origin/main', 'HEAD']);
$base = sys_get_temp_dir() . '/dapr-api-' . bin2hex(random_bytes(4));
mkdir($base);
register_shutdown_function(static fn() => exec('rm -rf ' . escapeshellarg($base)));
run(['git', '-C', $root, 'archive', '-o', "$base/src.tar", $ref, 'src']);
run(['tar', '-xf', "$base/src.tar", '-C', $base]);

$list = static fn(string $source): array => json_decode(run([PHP_BINARY, __FILE__, '--list', $source]), true, flags: JSON_THROW_ON_ERROR);
[$before, $after] = [$list("$base/src"), $list("$root/src")];
$removed = array_diff(array_merge(...array_values($before)), array_merge(...array_values($after)));
$added = array_diff(array_merge(...array_values($after)), array_merge(...array_values($before)));
$changes = [...array_fill_keys($removed, '-'), ...array_fill_keys($added, '+')];
ksort($changes);
foreach ($changes as $line => $sign) {
    echo "$sign $line\n";
}
echo $changes === [] ? "The public API is the same.\n" : "\n", 'Public symbols before: ', counts($before), "\n", 'Public symbols now:    ', counts($after), "\n";
exit($isStrict && !array_all($removed, isExperimental(...)) ? 1 : 0);
