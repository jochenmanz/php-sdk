<?php

declare(strict_types=1);

/*
 * Writes src/Grpc/Internal/Schema.php: the messages that the RPCs listed below can reach, and nothing else.
 *
 *     php scripts/generate-grpc-schema.php           from proto/descriptors.binpb
 *     php scripts/generate-grpc-schema.php --print   to standard output, for the test that compares it
 *
 * After a change of a .proto file, first rebuild the descriptors. protoc is needed for this step only:
 *
 *     protoc -Iproto --include_imports --descriptor_set_out=proto/descriptors.binpb proto/orchestrator_service.proto
 *
 * proto/SOURCE.md names the versions.
 */

require __DIR__ . '/../vendor/autoload.php';

const RPCS = [
    'TaskHubSidecarService/Hello',
    'TaskHubSidecarService/GetWorkItems',
    'TaskHubSidecarService/CompleteActivityTask',
    'TaskHubSidecarService/CompleteWorkflowTask',
];

// The part of google/protobuf/descriptor.proto that describes a descriptor set, so our own codec can read one
const DESCRIPTORS = [
    'Set' => [1 => ['file', '@File', 'list']],
    'File' => [
        2 => ['package', 'string', ''],
        4 => ['message', '@Message', 'list'],
        5 => ['enum', '@Enum', 'list'],
        6 => ['service', '@Service', 'list'],
    ],
    'Message' => [
        1 => ['name', 'string', ''],
        2 => ['field', '@Field', 'list'],
        3 => ['nested', '@Message', 'list'],
        4 => ['enum', '@Enum', 'list'],
        7 => ['options', '@Options', 'optional'],
    ],
    'Options' => [7 => ['map_entry', 'bool', '']],
    'Field' => [
        1 => ['name', 'string', ''],
        3 => ['number', 'int', ''],
        4 => ['label', 'int', ''],
        5 => ['type', 'int', ''],
        6 => ['type_name', 'string', ''],
        9 => ['oneof', 'int', 'optional'],
    ],
    'Enum' => [1 => ['name', 'string', ''], 2 => ['value', '@EnumValue', 'list']],
    'EnumValue' => [1 => ['name', 'string', ''], 2 => ['number', 'int', '']],
    'Service' => [1 => ['name', 'string', ''], 2 => ['method', '@Method', 'list']],
    'Method' => [1 => ['name', 'string', ''], 2 => ['input', 'string', ''], 3 => ['output', 'string', '']],
];
const LABEL_REPEATED = 3;
const TYPE_MESSAGE = 11;
const KINDS = [
    1 => 'double', 2 => 'float', 3 => 'int', 4 => 'int', 5 => 'int', 6 => 'fixed64', 7 => 'fixed32', 8 => 'bool',
    9 => 'string', 12 => 'bytes', 13 => 'int', 14 => 'int',
];
const PHP_TYPES = ['double' => 'float', 'fixed32' => 'int', 'fixed64' => 'int', 'bytes' => 'string'];

$set = new Dapr\Grpc\Internal\Codec(DESCRIPTORS)->decode(
    'Set',
    (string) file_get_contents(__DIR__ . '/../proto/descriptors.binpb'),
);

$messages = [];
$rpcs = [];
$collect = static function (string $prefix, array $found) use (&$collect, &$messages): void {
    foreach ($found as $message) {
        $messages[$prefix . $message['name']] = $message;
        $collect($prefix . $message['name'] . '.', $message['nested']);
    }
};
foreach ($set['file'] as $file) {
    $package = $file['package'] === '' ? '' : $file['package'] . '.';
    $collect('.' . $package, $file['message']);
    foreach ($file['service'] as $service) {
        foreach ($service['method'] as $method) {
            $rpcs["{$package}{$service['name']}/{$method['name']}"] = $method;
        }
    }
}

$reached = [];
$reach = static function (string $name) use (&$reach, &$reached, $messages): void {
    if (array_key_exists($name, $reached)) {
        return;
    }
    $reached[$name] = $messages[$name];
    foreach ($messages[$name]['field'] as $field) {
        if ($field['type'] === TYPE_MESSAGE) {
            $reach($field['type_name']);
        }
    }
};
foreach (RPCS as $rpc) {
    $method = $rpcs[$rpc] ?? throw new RuntimeException("The descriptors have no RPC {$rpc}");
    $reach($method['input']);
    $reach($method['output']);
}

$short = static fn(string $name): string => substr($name, (int) strrpos($name, '.') + 1);
$isMap = static fn(array $message): bool => $message['options']['map_entry'] ?? false;
$plain = array_filter($reached, static fn(array $message): bool => !$isMap($message));
$names = array_count_values(array_map($short, array_keys($plain)));
foreach ($names as $name => $count) {
    $count === 1 || throw new RuntimeException("Two messages are called {$name}");
}
ksort($plain);

$type = static fn(array $field): string => $field['type'] === TYPE_MESSAGE
    ? '@' . $short($field['type_name'])
    : KINDS[$field['type']] ?? throw new RuntimeException("{$field['name']} has an unsupported type");

$lines = [];
foreach ($plain as $name => $message) {
    if ($message['field'] === []) {
        $lines[] = "        '{$short($name)}' => [],";
        continue;
    }
    $lines[] = "        '{$short($name)}' => [";
    foreach ($message['field'] as $field) {
        $entry = $field['type'] === TYPE_MESSAGE ? $messages[$field['type_name']] : null;
        [$kind, $shape] = match (true) {
            $entry !== null && $isMap($entry) => [$type($entry['field'][1]), $type($entry['field'][0])],
            $field['label'] === LABEL_REPEATED => [$type($field), 'list'],
            $entry !== null, array_key_exists('oneof', $field) => [$type($field), 'optional'],
            default => [$type($field), ''],
        };
        $lines[] = "            {$field['number']} => ['{$field['name']}', '{$kind}', '{$shape}'],";
    }
    $lines[] = '        ],';
}
$rpcLines = array_map(
    static fn(string $rpc): string => "        '/{$rpc}' => ['{$short($rpcs[$rpc]['input'])}', '{$short($rpcs[$rpc]['output'])}'],",
    RPCS,
);

$php = <<<PHP
    <?php

    declare(strict_types=1);

    namespace Dapr\\Grpc\\Internal;

    /**
     * The gRPC calls the SDK makes and the messages they use. Generated by scripts/generate-grpc-schema.php from the
     * protos in proto/; do not edit.
     *
     * A field is its name, its type (`@Name` for a message) and its shape: empty, `optional` (it is known whether it was
     * sent), `list`, or for a map the type of its keys.
     *
     * @internal
     */
    final class Schema
    {
        /** Request and response message by path. */
        public const array RPCS = [
    %s
        ];

        public const array MESSAGES = [
    %s
        ];
    }

    PHP;
$source = sprintf($php, implode("\n", $rpcLines), implode("\n", $lines));

if (in_array('--print', $argv, true)) {
    echo $source;
    exit(0);
}
file_put_contents(__DIR__ . '/../src/Grpc/Internal/Schema.php', $source);
