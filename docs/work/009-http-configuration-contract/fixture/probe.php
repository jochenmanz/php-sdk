<?php

declare(strict_types=1);

// Characterizes the Dapr 1.19 HTTP configuration contract against the fixture that up.sh starts. Every check prints
// one line `PASS|FAIL <name>: <observed>`; the exit status is 1 when any check failed. Synthetic keys only, all
// prefixed with a per-run marker. Every subscription this script learns of stays owned until the sidecar confirms its
// unsubscribe or answers that it does not exist; the final cleanup reports any other ID on stderr and fails the run.

require __DIR__ . '/../../../../vendor/autoload.php';

use Dapr\Client\DaprClient;
use Dapr\Exceptions\DaprException;
use GuzzleHttp\Client;

$runDir = getenv('RUN_DIR') ?: throw new RuntimeException('RUN_DIR is required');
$redisCli = getenv('REDIS_CLI') ?: throw new RuntimeException('REDIS_CLI is required');
$log = "{$runDir}/recorder/requests.jsonl";
$statusFile = "{$runDir}/recorder/status";
$marker = 'p' . bin2hex(random_bytes(4));
$failed = false;
$owned = [];

$localOptions = ['http_errors' => false, 'timeout' => 10, 'allow_redirects' => false, 'proxy' => ''];
$raw = new Client(['base_uri' => 'http://127.0.0.1:52500', ...$localOptions]);
$headless = new Client(['base_uri' => 'http://127.0.0.1:52510', ...$localOptions]);

$check = static function (string $name, bool $passed, mixed $observed) use (&$failed): void {
    $failed = $failed || !$passed;
    echo ($passed ? 'PASS ' : 'FAIL ') . $name . ': ' . json_encode($observed, JSON_UNESCAPED_SLASHES) . "\n";
};
$set = static function (string ...$pairs) use ($redisCli): void {
    exec(
        escapeshellarg($redisCli) . ' -p 52379 mset ' . implode(' ', array_map(escapeshellarg(...), $pairs)),
        $out,
        $code,
    );
    $code === 0 || throw new RuntimeException('redis-cli failed');
};
$del = static function (string ...$keys) use ($redisCli): void {
    exec(escapeshellarg($redisCli) . ' -p 52379 del ' . implode(' ', array_map(escapeshellarg(...), $keys)));
};
/** @return list<array<string, mixed>> the callbacks recorded after $since whose body names a subscription in $ids */
$callbacks = static function (float $since, array $ids, float $wait) use ($log): array {
    usleep((int) ($wait * 1e6));
    $found = [];
    foreach (is_file($log) ? file($log, FILE_IGNORE_NEW_LINES) : [] as $line) {
        $entry = json_decode($line, true);
        $body = json_decode((string) ($entry['body'] ?? ''), true);
        if ($entry['at'] > $since && in_array($body['id'] ?? null, $ids, true)) {
            $found[] = [
                'method' => $entry['method'],
                'uri' => $entry['uri'],
                'body' => $entry['body'],
                'id' => $body['id'],
                'items' => $body['items'],
                'answered' => $entry['answered'],
            ];
        }
    }
    return $found;
};
/** Whether $answer is the sidecar's `500` for a subscription it does not know */
$doesNotExist = static fn(array $answer): bool => $answer[0] === 500 && str_contains($answer[1], 'does not exist');
// $owned maps each registered ID to the API version that registered it. One sdk-probe run lost a change made at once
// after registration, with no daprd error; its cause is unknown. A short settle after each registration keeps that
// race out of the checks below.
$subscribe = static function (string $query, string $version = 'v1.0') use ($raw, &$owned): array {
    $response = $raw->get("/{$version}/configuration/configstore/subscribe?{$query}");
    $body = (string) $response->getBody();
    $id = json_decode($body, true)['id'] ?? null;
    if (is_string($id)) {
        $owned[$id] = $version;
    }
    usleep(500_000);
    return [$response, $body, $id];
};
// An ID stays owned until the sidecar confirms the unsubscribe or answers that the ID does not exist
$unsubscribe = static function (string $id, string $version = 'v1.0') use ($raw, &$owned, $doesNotExist): array {
    $response = $raw->get("/{$version}/configuration/configstore/" . rawurlencode($id) . '/unsubscribe');
    $answer = [$response->getStatusCode(), (string) $response->getBody()];
    if ($answer[0] === 200 || $doesNotExist($answer)) {
        unset($owned[$id]);
    }
    return $answer;
};

try {
    // 009/01: a missing key, through the SDK's blocking and async reads
    $sdk = DaprClient::create($raw);
    $missing = $raw->get("/v1.0/configuration/configstore?key={$marker}-missing");
    $check(
        'missing read is 204 without a body',
        $missing->getStatusCode() === 204 && (string) $missing->getBody() === '',
        $missing->getStatusCode(),
    );
    $check('SDK get of a missing key', $sdk->configuration->get('configstore', ["{$marker}-missing"]) === [], []);
    $check(
        'SDK getAsync of a missing key',
        $sdk->configuration->getAsync('configstore', ["{$marker}-missing"])->wait() === [],
        [],
    );
    $set("{$marker}-present", 'v||7');
    $present = $sdk->configuration->get('configstore', ["{$marker}-present", "{$marker}-missing"]);
    $check(
        'SDK get of one present and one missing key',
        array_keys($present) === ["{$marker}-present"] && $present["{$marker}-present"]->version === '7',
        array_keys($present),
    );

    // Registration: a finite JSON body holding only the ID
    [$response, $body, $id] = $subscribe("key={$marker}-a&key={$marker}-b");
    $check(
        'registration answers 200 application/json {"id"}',
        $response->getStatusCode() === 200
        && $response->getHeaderLine('Content-Type') === 'application/json'
        && array_keys(json_decode($body, true)) === ['id'],
        [$response->getStatusCode(), $response->getHeaderLine('Content-Type'), $body],
    );

    // Multi-key: one callback per changed key, routed by key in the path, carrying only that key
    $since = microtime(true);
    $set("{$marker}-a", 'one||1', "{$marker}-b", 'two||2', "{$marker}-unsubscribed", 'x||1');
    $seen = $callbacks($since, [$id], 2.0);
    usort($seen, static fn(array $l, array $r): int => strcmp($l['uri'], $r['uri']));
    $check(
        'one POST per changed key to /configuration/{store}/{key}',
        array_column($seen, 'method') === ['POST', 'POST']
        && array_column($seen, 'uri') === [
            "/configuration/configstore/{$marker}-a",
            "/configuration/configstore/{$marker}-b",
        ],
        $seen,
    );
    $check(
        'payload is {id, items: {key: {value, version}}}',
        ($seen[0]['items'] ?? null) === ["{$marker}-a" => ['value' => 'one', 'version' => '1']],
        $seen[0] ?? null,
    );

    // A deleted key. The marker is an empty JSON object: decoded to objects, so that `{}` and `[]` differ.
    $since = microtime(true);
    $del("{$marker}-a");
    $deleted = $callbacks($since, [$id], 2.0);
    $deletedItems = (array) (json_decode($deleted[0]['body'] ?? '{}')->items ?? []);
    $deletedItem = $deletedItems["{$marker}-a"] ?? null;
    $check(
        'deleting a subscribed key sends one POST with an empty item',
        count($deleted) === 1
        && $deleted[0]['method'] === 'POST'
        && $deleted[0]['uri'] === "/configuration/configstore/{$marker}-a"
        && array_keys($deletedItems) === ["{$marker}-a"]
        && $deletedItem instanceof stdClass
        && get_object_vars($deletedItem) === [],
        $deleted,
    );

    // Acknowledgement: a non-2xx answer from the app
    file_put_contents($statusFile, '500');
    $since = microtime(true);
    $set("{$marker}-b", 'three||3');
    $nack = $callbacks($since, [$id], 3.0);
    $check('a 500 from the app is not redelivered', count($nack) === 1 && $nack[0]['answered'] === 500, $nack);
    unlink($statusFile);
    $since = microtime(true);
    $set("{$marker}-b", 'four||4');
    $check('the subscription survives a 500 answer', count($callbacks($since, [$id], 2.0)) === 1, null);

    // Unsubscribe with the registration ID, then no more callbacks
    [$status, $unsubscribed] = $unsubscribe($id);
    $check('unsubscribe answers 200', $status === 200, [$status, $unsubscribed]);
    $since = microtime(true);
    $set("{$marker}-b", 'five||5');
    $check('no callback after unsubscribe', $callbacks($since, [$id], 3.0) === [], null);
    $again = $unsubscribe($id);
    $check('unsubscribing again answers 500 "does not exist"', $doesNotExist($again), $again);
    $unknownId = $unsubscribe('00000000-0000-0000-0000-000000000000');
    $check('unsubscribing an unknown ID answers 500 "does not exist"', $doesNotExist($unknownId), $unknownId);

    // Key path encoding: Dapr puts the raw key in the callback path. The body's `items` is the only reliable key.
    $keys = ["{$marker}/slash", "{$marker} space", "{$marker}%25pct", "{$marker}?q#h", "{$marker}-ü"];
    [, , $encodedId] = $subscribe(implode('&', array_map(
        static fn(string $k): string => 'key=' . rawurlencode($k),
        $keys,
    )));
    $since = microtime(true);
    $set(...array_merge(...array_map(static fn(string $k): array => [$k, 'e||1'], $keys)));
    $encoded = array_column(
        array_map(
            static fn(array $c): array => ['key' => array_key_first($c['items']), 'uri' => $c['uri']],
            $callbacks($since, [$encodedId], 3.0),
        ),
        'uri',
        'key',
    );
    ksort($encoded);
    $expected = [
        "{$marker} space" => "/configuration/configstore/{$marker}%20space",
        "{$marker}%25pct" => "/configuration/configstore/{$marker}%25pct",
        "{$marker}-ü" => "/configuration/configstore/{$marker}-%C3%BC",
        "{$marker}/slash" => "/configuration/configstore/{$marker}/slash",
        "{$marker}?q#h" => "/configuration/configstore/{$marker}?q",
    ];
    ksort($expected);
    $check(
        'callback paths carry the raw key: "/" splits, "?" starts a query, "#" is lost',
        $encoded === $expected,
        $encoded,
    );

    // A key that is not a valid URL escape is never delivered; the subscription's other keys still are
    $since = microtime(true);
    $set("{$marker}%zz", 'e||1');
    usleep(500_000);
    $set("{$marker} space", 'e||2');
    $afterBad = array_map(
        static fn(array $c): string => (string) array_key_first($c['items']),
        $callbacks($since, [$encodedId], 2.0),
    );
    $check('a key with a bare "%" is dropped', !in_array("{$marker}%zz", $afterBad, true), $afterBad);
    $unsubscribe($encodedId);
    [, , $badId] = $subscribe('key=' . rawurlencode("{$marker}%zz") . '&key=' . rawurlencode("{$marker}-ok"));
    $since = microtime(true);
    $set("{$marker}%zz", 'e||3');
    usleep(500_000);
    $set("{$marker}-ok", 'e||1');
    $afterBad = array_map(
        static fn(array $c): string => (string) array_key_first($c['items']),
        $callbacks($since, [$badId], 2.0),
    );
    $check('a dropped key does not end the subscription', $afterBad === ["{$marker}-ok"], $afterBad);
    $unsubscribe($badId);

    // No keys: what a subscription without keys delivers
    [$noKeysResponse, $noKeysBody, $noKeysId] = $subscribe('');
    $since = microtime(true);
    $set("{$marker}-any", 'any||1');
    $noKeysSeen = $callbacks($since, [$noKeysId], 2.0);
    $check(
        'registration without keys answers an ID and delivers a change of any key',
        $noKeysResponse->getStatusCode() === 200
        && is_string($noKeysId)
        && in_array(["{$marker}-any" => ['value' => 'any', 'version' => '1']], array_column($noKeysSeen, 'items'), true),
        [$noKeysResponse->getStatusCode(), $noKeysBody, $noKeysSeen],
    );
    if (is_string($noKeysId)) {
        $unsubscribe($noKeysId);
    }

    // The v1.0-alpha1 paths: the same finite registration, delivery and unsubscribe
    [$alphaResponse, $alphaBody, $alphaId] = $subscribe("key={$marker}-alpha", 'v1.0-alpha1');
    $check(
        'v1.0-alpha1 registration answers 200 application/json {"id"}',
        $alphaResponse->getStatusCode() === 200
        && $alphaResponse->getHeaderLine('Content-Type') === 'application/json'
        && is_string($alphaId),
        [$alphaResponse->getStatusCode(), $alphaResponse->getHeaderLine('Content-Type'), $alphaBody],
    );
    if (is_string($alphaId)) {
        $since = microtime(true);
        $set("{$marker}-alpha", 'alpha||1');
        $alphaSeen = $callbacks($since, [$alphaId], 2.0);
        $check(
            'a v1.0-alpha1 registration delivers like v1.0',
            array_column($alphaSeen, 'items') === [["{$marker}-alpha" => ['value' => 'alpha', 'version' => '1']]],
            $alphaSeen,
        );
        $alphaUnsubscribed = $unsubscribe($alphaId, 'v1.0-alpha1');
        $check('v1.0-alpha1 unsubscribe answers 200', $alphaUnsubscribed[0] === 200, $alphaUnsubscribed);
    }

    // Failures
    $unknown = $raw->get("/v1.0/configuration/no-such-store/subscribe?key={$marker}-a");
    $check(
        'registration with an unknown store fails',
        $unknown->getStatusCode() >= 400,
        [$unknown->getStatusCode(), (string) $unknown->getBody()],
    );
    $nil = $headless->get("/v1.0/configuration/configstore/subscribe?key={$marker}-a");
    $check(
        'registration without an app channel fails with ERR_APP_CHANNEL_NIL',
        $nil->getStatusCode() === 500 && str_contains((string) $nil->getBody(), 'ERR_APP_CHANNEL_NIL'),
        [$nil->getStatusCode(), (string) $nil->getBody()],
    );

    // The deprecated SDK SSE API against the real sidecar. Historical result at 5ade459 (before 009/04): subscribe()
    // returned at once with no events and a null ID, and the registration kept POSTing to the app under an ID the
    // caller never saw. Since 009/04 it fails with the migration path and unsubscribes the registration it was given.
    $events = [];
    $legacy = null;
    try {
        $sdk->configuration->subscribe(
            'configstore',
            static function ($event) use (&$events): void {
                $events[] = $event;
            },
            ["{$marker}-sdk"],
        );
    } catch (Dapr\Exceptions\ConfigurationStreamUnsupported $legacy) {
    }
    if (is_string($legacy?->subscriptionId)) {
        // Owned until the cleanup below gets the sidecar's answer, whatever cleanedUp claims
        $owned[$legacy->subscriptionId] = 'v1.0';
    }
    $check(
        'SDK subscribe of a finite registration fails with the migration and unsubscribes it (was: silent leak)',
        $events === [] && $legacy?->cleanedUp === true && is_string($legacy->subscriptionId),
        [count($events), $legacy?->subscriptionId, $legacy?->cleanedUp],
    );
    $since = microtime(true);
    $set("{$marker}-sdk", 'leak||1');
    usleep(2_000_000);
    $leaked = [];
    foreach (file($log, FILE_IGNORE_NEW_LINES) as $line) {
        $entry = json_decode($line, true);
        if ($entry['at'] > $since && $entry['uri'] === "/configuration/configstore/{$marker}-sdk") {
            $leaked[] = json_decode($entry['body'], true)['id'];
        }
    }
    $check('the legacy SDK registration no longer delivers to the app', $leaked === [], $leaked);
    foreach ($leaked as $leakedId) {
        $owned[$leakedId] = 'v1.0';
    }
    try {
        DaprClient::create($headless)->configuration->subscribe(
            'configstore',
            static fn() => null,
            ["{$marker}-sdk"],
        );
        $check('SDK subscribe without an app channel throws', false, null);
    } catch (DaprException $e) {
        $check(
            'SDK subscribe without an app channel throws',
            $e->getDaprErrorCode() === 'ERR_APP_CHANNEL_NIL',
            [$e->getStatusCode(), $e->getDaprErrorCode()],
        );
    }
} finally {
    // Try every outstanding ID, even after another one failed, and report each one the sidecar did not resolve
    foreach ($owned as $id => $version) {
        try {
            $answer = $unsubscribe($id, $version);
        } catch (Throwable $e) {
            $answer = $e->getMessage();
        }
        if (isset($owned[$id])) {
            fwrite(STDERR, "UNRESOLVED cleanup of {$version} subscription {$id}: " . json_encode($answer) . "\n");
            $failed = true;
        }
    }
    $del(...array_map(static fn(string $s): string => "{$marker}{$s}", [
        '-present',
        '-a',
        '-b',
        '-unsubscribed',
        '-any',
        '-alpha',
        '-sdk',
        '/slash',
        ' space',
        '%25pct',
        '?q#h',
        '-ü',
        '%zz',
        '-ok',
    ]));
    @unlink($statusFile);
}

exit($failed ? 1 : 0);
