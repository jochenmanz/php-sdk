<?php

declare(strict_types=1);

// 009/04: the SDK's HTTP configuration subscription against the fixture that up.sh starts. Registers through the
// public client on cfg-receiver (:52520), whose app channel is receiver.php (:52801, a ConfigurationReceiver mounted as
// the Dapr app handler's fallback), and reads the typed updates receiver.php recorded. Every check prints one line
// `PASS|FAIL <name>: <observed>`; the exit status is 1 when any check failed. Synthetic keys only, prefixed with a
// per-run marker; every key is deleted before it ends. Every subscription stays owned until the sidecar confirms its
// unsubscribe or answers that it does not exist; the final cleanup reports any other one on stderr and fails the run.

require __DIR__ . '/../../../../vendor/autoload.php';

use Dapr\Client\ConfigurationSubscription;
use Dapr\Client\DaprClient;
use Dapr\Client\Internal\IdempotentRetry;
use Dapr\Exceptions\ConfigurationStreamUnsupported;
use Dapr\Exceptions\DaprException;
use GuzzleHttp\Client;
use GuzzleHttp\HandlerStack;

$runDir = getenv('RUN_DIR') ?: throw new RuntimeException('RUN_DIR is required');
$redisCli = getenv('REDIS_CLI') ?: throw new RuntimeException('REDIS_CLI is required');
$log = "{$runDir}/receiver/updates.jsonl";
$m = 's' . bin2hex(random_bytes(4));
$failed = false;
/** @var array<string, ConfigurationSubscription> $owned */
$owned = [];

// Keep all requests within this fixture. Exercise the production retry policy with the explicit local client.
$localOptions = ['allow_redirects' => false, 'proxy' => '', 'timeout' => 10];
$stack = HandlerStack::create();
$stack->push(IdempotentRetry::middleware(2), 'dapr_retry');
$sdk = DaprClient::create(new Client(['base_uri' => 'http://127.0.0.1:52520', 'handler' => $stack, ...$localOptions]));
$app = new Client(['base_uri' => 'http://127.0.0.1:52801', 'http_errors' => false, ...$localOptions]);
$headless = DaprClient::create(new Client(['base_uri' => 'http://127.0.0.1:52510', ...$localOptions]));

$check = static function (string $name, bool $passed, mixed $observed) use (&$failed): void {
    $failed = $failed || !$passed;
    echo ($passed ? 'PASS ' : 'FAIL ') . $name . ': ' . json_encode($observed, JSON_UNESCAPED_SLASHES) . "\n";
};
$redis = static function (string $command, string ...$args) use ($redisCli): void {
    exec(escapeshellarg($redisCli) . " -p 52379 {$command} " . implode(' ', array_map(escapeshellarg(...), $args)), $out, $code);
    $code === 0 || throw new RuntimeException("redis-cli {$command} failed");
};
/** @return list<array<string, mixed>> the updates recorded after $since for the subscription $id */
$updates = static function (float $since, string $id, float $wait) use ($log): array {
    usleep((int) ($wait * 1e6));
    $found = [];
    foreach (is_file($log) ? file($log, FILE_IGNORE_NEW_LINES) : [] as $line) {
        $entry = json_decode($line, true);
        if ($entry['at'] > $since && $entry['id'] === $id) {
            $found[] = $entry;
        }
    }
    return $found;
};
// One run lost a change made at once after registration, with no daprd error (50 later immediate tries were all
// delivered). A short settle keeps that race out of the checks below; the hosting guide tells apps to read after
// registering.
$settle = static fn() => usleep(500_000);
$register = static function (array $keys) use ($sdk, &$owned, $settle): ConfigurationSubscription {
    $subscription = $sdk->configuration->register('configstore', $keys);
    $owned[$subscription->id] = $subscription;
    $settle();
    return $subscription;
};
/** @return bool what unsubscribe() answered; the subscription stays owned unless the sidecar resolved it */
$release = static function (ConfigurationSubscription $subscription) use ($sdk, &$owned): bool {
    try {
        $confirmed = $sdk->configuration->unsubscribe($subscription->storeName, $subscription->id);
    } catch (DaprException $e) {
        if ($e->getStatusCode() === 500 && str_contains($e->getMessage(), 'does not exist')) {
            unset($owned[$subscription->id]);
        }
        throw $e;
    }
    if ($confirmed) {
        unset($owned[$subscription->id]);
    }
    return $confirmed;
};

$keys = [
    'a' => "{$m}-a",
    'slash' => "{$m}/team/flag",
    'query' => "{$m}-q?x=1",
    'empty' => "{$m}-empty",
    'fail' => "{$m}-fail",
    'async' => "{$m}-async",
    'legacy' => "{$m}-legacy",
];

try {
    // Registration through the public SDK: a typed subscription with the sidecar's opaque ID
    $sub = $register([$keys['a'], $keys['slash'], $keys['query'], $keys['empty'], $keys['fail']]);
    $check('register() returns the store and a nonempty ID', $sub->storeName === 'configstore' && $sub->id !== '', $sub);

    // An update reaches the mounted receiver as a typed ConfigurationUpdate
    $since = microtime(true);
    $redis('set', $keys['a'], 'one||1');
    $seen = $updates($since, $sub->id, 2.0);
    $check(
        'an update arrives typed with store, subscription ID and item',
        count($seen) === 1
        && $seen[0]['store'] === 'configstore'
        && $seen[0]['items'] === [$keys['a'] => ['value' => 'one', 'version' => '1']]
        && $seen[0]['deleted'] === [],
        $seen,
    );

    // Keys come from the body even where the path cannot carry them
    $since = microtime(true);
    $redis('mset', $keys['slash'], 's||1', $keys['query'], 'q||1');
    $seen = $updates($since, $sub->id, 3.0);
    $byKey = array_column(
        array_map(static fn(array $u): array => ['key' => array_key_first($u['items']), 'uri' => $u['uri']], $seen),
        'uri',
        'key',
    );
    ksort($byKey);
    $expected = [
        $keys['query'] => "/configuration/configstore/{$m}-q?x=1",
        $keys['slash'] => "/configuration/configstore/{$m}/team/flag",
    ];
    ksort($expected);
    $check('a key with "/" or "?" is read from the body, not the path', $byKey === $expected, $byKey);

    // Dapr 1.19 omits empty fields, and the Redis store reports an empty value as absent: the callback carries the
    // same `{}` as a deletion and a read answers 204. The receiver reports what the wire says. (A present empty
    // string, `{"value":""}`, stays a value; the unit tests cover it, since this sidecar never sends one.)
    $since = microtime(true);
    $redis('set', $keys['empty'], '||3');
    $seen = $updates($since, $sub->id, 2.0);
    $check(
        'an empty Redis value arrives as {} like a deletion, and reads as absent',
        count($seen) === 1 && $seen[0]['items'] === [] && $seen[0]['deleted'] === [$keys['empty']]
        && $sdk->configuration->get('configstore', [$keys['empty']]) === [],
        $seen,
    );
    $since = microtime(true);
    $redis('del', $keys['a']);
    $seen = $updates($since, $sub->id, 2.0);
    $check(
        'a deleted key arrives as a deletion',
        count($seen) === 1 && $seen[0]['items'] === [] && $seen[0]['deleted'] === [$keys['a']],
        $seen,
    );

    // A failing handler answers 500; the subscription survives and the next change is delivered
    $since = microtime(true);
    $redis('set', $keys['fail'], 'x||1');
    $failedOnce = $updates($since, $sub->id, 2.0);
    $since = microtime(true);
    $redis('set', $keys['a'], 'two||2');
    $after = $updates($since, $sub->id, 2.0);
    $check(
        'a failing handler does not end the subscription',
        count($failedOnce) === 1 && count($after) === 1 && $after[0]['items'][$keys['a']]['value'] === 'two',
        [$failedOnce, $after],
    );
    $daprLog = (string) file_get_contents("{$runDir}/daprd-receiver.log");
    $check(
        'the sidecar saw the 500 of the failing handler',
        str_contains($daprLog, 'error sending configuration item to the app') && str_contains($daprLog, '500'),
        null,
    );

    // The receiver's own answers, posted to the app directly as the sidecar would
    /** @return array{int, ?string} the status and the errorCode of the receiver's answer */
    $post = static function (string $path, string $body, string $method = 'POST') use ($app): array {
        $response = $app->request($method, $path, ['body' => $body, 'headers' => ['Content-Type' => 'application/json']]);

        return [$response->getStatusCode(), json_decode((string) $response->getBody(), true)['errorCode'] ?? null];
    };
    $check('malformed JSON answers 400', $post('/configuration/configstore/x', '{') === [400, 'ERR_MALFORMED_REQUEST'], null);
    $check(
        'an item that is a list answers 400',
        $post('/configuration/configstore/x', '{"id":"s","items":{"x":[]}}') === [400, 'ERR_MALFORMED_REQUEST'],
        null,
    );
    $check(
        'a failing handler answers 500',
        $post('/configuration/configstore/x', '{"id":"s","items":{"' . $m . '-fail":{}}}') === [500, 'ERR_CALLBACK_FAILED'],
        null,
    );
    $check('another store answers 404', $post('/configuration/other/x', '{}') === [404, 'ERR_NOT_FOUND'], null);
    $check('GET answers 405', $post('/configuration/configstore/x', '', 'GET') === [405, 'ERR_METHOD_NOT_ALLOWED'], null);

    // registerAsync() resolves to a subscription that is delivered to as well
    $async = $sdk->configuration->registerAsync('configstore', [$keys['async']])->wait();
    $owned[$async->id] = $async;
    $settle();
    $since = microtime(true);
    $redis('set', $keys['async'], 'z||1');
    $check('registerAsync() delivers too', count($updates($since, $async->id, 2.0)) === 1, $async->id);

    // Unsubscribe with the kept ID, then nothing more arrives
    $check('unsubscribe() answers true', $release($sub), $sub->id);
    $since = microtime(true);
    $redis('set', $keys['a'], 'three||3');
    $check('no update after unsubscribe', $updates($since, $sub->id, 3.0) === [], null);
    try {
        $sdk->configuration->unsubscribe($sub->storeName, $sub->id);
        $check('a second unsubscribe reports the sidecar error', false, null);
    } catch (DaprException $e) {
        $check(
            'a second unsubscribe reports the sidecar error',
            $e->getStatusCode() === 500 && str_contains($e->getMessage(), 'does not exist'),
            $e->getMessage(),
        );
    }

    // The deprecated stream API: the finite registration is unsubscribed and the migration is named
    $legacy = null;
    try {
        $sdk->configuration->subscribe('configstore', static fn() => null, [$keys['legacy']]);
    } catch (ConfigurationStreamUnsupported $legacy) {
    }
    if ($legacy?->subscriptionId !== null) {
        // Owned until the sidecar answers for it, whatever cleanedUp claims
        $owned[$legacy->subscriptionId] = new ConfigurationSubscription('configstore', $legacy->subscriptionId);
    }
    $check(
        'legacy subscribe() fails with the migration and unsubscribes its registration',
        $legacy?->cleanedUp === true
        && is_string($legacy->subscriptionId)
        && str_contains($legacy->getMessage(), 'register()'),
        [$legacy?->subscriptionId, $legacy?->cleanedUp, $legacy?->getMessage()],
    );
    if ($legacy?->subscriptionId !== null) {
        $since = microtime(true);
        $redis('set', $keys['legacy'], 'l||1');
        $check('the legacy registration delivers nothing', $updates($since, $legacy->subscriptionId, 2.0) === [], null);
        try {
            $release($owned[$legacy->subscriptionId]);
            $check('the legacy registration no longer exists on the sidecar', false, null);
        } catch (DaprException $e) {
            $check('the legacy registration no longer exists on the sidecar', str_contains($e->getMessage(), 'does not exist'), null);
        }
    }

    // Without an app channel, registration fails with the sidecar's error
    try {
        $headless->configuration->register('configstore', [$keys['a']]);
        $check('register() without an app channel fails with ERR_APP_CHANNEL_NIL', false, null);
    } catch (DaprException $e) {
        $check(
            'register() without an app channel fails with ERR_APP_CHANNEL_NIL',
            $e->getDaprErrorCode() === 'ERR_APP_CHANNEL_NIL',
            $e->getDaprErrorCode(),
        );
    }
} finally {
    // Try every outstanding subscription, even after another one failed, and report each one the sidecar did not resolve
    foreach ($owned as $id => $subscription) {
        try {
            $answer = $release($subscription);
        } catch (Throwable $e) {
            $answer = $e->getMessage();
        }
        if (isset($owned[$id])) {
            fwrite(STDERR, "UNRESOLVED cleanup of subscription {$id} in {$subscription->storeName}: " . json_encode($answer) . "\n");
            $failed = true;
        }
    }
    $redis('del', ...array_values($keys));
}

exit($failed ? 1 : 0);
