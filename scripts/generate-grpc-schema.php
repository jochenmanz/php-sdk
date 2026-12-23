<?php

declare(strict_types=1);

/*
 * Generates src/Grpc/Internal/Schema.php containing only the messages reachable from the RPCs listed below.
 *
 *     php scripts/generate-grpc-schema.php           from proto/descriptors.binpb
 *     php scripts/generate-grpc-schema.php --print   to stdout (used by the test that checks it stays in sync)
 *
 * After modifying a .proto file, rebuild the descriptors first (protoc is required only for this step):
 *
 *     protoc -Iproto --include_imports --descriptor_set_out=proto/descriptors.binpb \
 *         proto/orchestrator_service.proto proto/dapr/proto/runtime/v1/dapr.proto
 *
 * See proto/SOURCE.md for upstream versions.
 */

require __DIR__ . '/../vendor/autoload.php';

const RPCS = [
    'TaskHubSidecarService/Hello',
    'TaskHubSidecarService/GetWorkItems',
    'TaskHubSidecarService/CompleteActivityTask',
    'TaskHubSidecarService/CompleteWorkflowTask',
    'TaskHubSidecarService/ListInstanceIDs',
    'TaskHubSidecarService/GetInstanceHistory',
    'TaskHubSidecarService/RerunWorkflowFromEvent',
    'dapr.proto.runtime.v1.Dapr/StartWorkflowBeta1',
    'dapr.proto.runtime.v1.Dapr/ListJobs',
    'dapr.proto.runtime.v1.Dapr/DeleteJobsByPrefix',
    'dapr.proto.runtime.v1.Dapr/RegisterActorReminder',
    'dapr.proto.runtime.v1.Dapr/UnregisterActorRemindersByType',
    'dapr.proto.runtime.v1.Dapr/SubscribeTopicEventsAlpha1',
    'dapr.proto.runtime.v1.Dapr/SubscribeConfiguration',
    'dapr.proto.runtime.v1.Dapr/SubscribeActorEventsAlpha1',
];

// Messages that travel inside a google.protobuf.Any, which no RPC reaches by type.
const EXTRA_MESSAGES = [
    'google.protobuf.Value',
    'google.protobuf.BoolValue',
    'google.protobuf.BytesValue',
    'google.protobuf.DoubleValue',
    'google.protobuf.FloatValue',
    'google.protobuf.Int32Value',
    'google.protobuf.Int64Value',
    'google.protobuf.UInt32Value',
    'google.protobuf.UInt64Value',
];

// Subset of google/protobuf/descriptor.proto needed to parse a descriptor set with our own codec.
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
foreach (EXTRA_MESSAGES as $name) {
    $reach(".{$name}");
}
foreach (RPCS as $rpc) {
    $method = $rpcs[$rpc] ?? throw new RuntimeException("Descriptor set is missing RPC {$rpc}");
    $reach($method['input']);
    $reach($method['output']);
}

$short = static fn(string $name): string => substr($name, (int) strrpos($name, '.') + 1);
$isMap = static fn(array $message): bool => $message['options']['map_entry'] ?? false;
$plain = array_filter($reached, static fn(array $message): bool => !$isMap($message));
$names = array_count_values(array_map($short, array_keys($plain)));
foreach ($names as $name => $count) {
    $count === 1 || throw new RuntimeException("Duplicate message name: {$name}");
}
ksort($plain);

$type = static fn(array $field): string => $field['type'] === TYPE_MESSAGE
    ? '@' . $short($field['type_name'])
    : KINDS[$field['type']] ?? throw new RuntimeException("Field '{$field['name']}' has an unsupported type");

$lines = [];
foreach ($plain as $name => $message) {
    $fields = [];
    foreach ($message['field'] as $field) {
        $entry = $field['type'] === TYPE_MESSAGE ? $messages[$field['type_name']] : null;
        [$kind, $shape] = match (true) {
            $entry !== null && $isMap($entry) => [$type($entry['field'][1]), $type($entry['field'][0])],
            $field['label'] === LABEL_REPEATED => [$type($field), 'list'],
            $entry !== null, array_key_exists('oneof', $field) => [$type($field), 'optional'],
            default => [$type($field), ''],
        };
        $group = array_key_exists('oneof', $field) ? ", {$field['oneof']}" : '';
        $fields[] = "{$field['number']} => ['{$field['name']}', '{$kind}', '{$shape}'{$group}]";
    }
    $lines[] = count($fields) < 2
        ? "        '{$short($name)}' => [" . implode('', $fields) . '],'
        : "        '{$short($name)}' => [\n            " . implode(",\n            ", $fields) . ",\n        ],";
}
$rpcLines = array_map(static function (string $rpc) use ($rpcs, $short): string {
    [$input, $output] = [$short($rpcs[$rpc]['input']), $short($rpcs[$rpc]['output'])];
    $line = "        '/{$rpc}' => ['{$input}', '{$output}'],";

    // Wrap where the formatter does
    return strlen($line) <= 120
        ? $line
        : "        '/{$rpc}' => [\n            '{$input}',\n            '{$output}',\n        ],";
}, RPCS);

$php = <<<PHP
    <?php

    declare(strict_types=1);

    namespace Dapr\\Grpc\\Internal;

    /**
     * gRPC RPCs used by the SDK and their reachable message schemas. Generated by scripts/generate-grpc-schema.php
     * from proto/; do not edit manually.
     *
     * Each field entry is [name, type (`@Name` for messages), shape, optional oneof index], where shape is empty, `optional` (tracks
     * presence), `list`, or the key type for a map.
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
