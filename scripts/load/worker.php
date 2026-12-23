<?php

declare(strict_types=1);

/*
 * Usage: php worker.php topic|actor|workflow|configuration [concurrency] [URL of web.php]
 */

require __DIR__ . '/app.php';

use Dapr\Actors\ActorWorker;
use Dapr\AppCallback\ConfigurationUpdate;
use Dapr\Configuration\ConfigurationWorker;
use Dapr\PubSub\TopicWorker;
use Dapr\Workflow\WorkflowWorker;

$kind = $argv[1] ?? '';
$concurrency = (int) ($argv[2] ?? 8);
$url = $argv[3] ?? null;
$app = $url === null && in_array($kind, ['topic', 'actor'], true) ? app(explode(',', getenv('TOPICS') ?: 'load')) : null;
$worker = match (true) {
    $kind === 'topic' && $app !== null => TopicWorker::inProcess($app, $concurrency, logger: logger()),
    $kind === 'topic' => TopicWorker::dispatchingTo($url, $concurrency, logger: logger()),
    $kind === 'actor' && $app !== null => ActorWorker::inProcess($app, $concurrency, logger: logger()),
    $kind === 'actor' => ActorWorker::dispatchingTo($url, $concurrency, logger: logger()),
    $kind === 'workflow' && $url === null => WorkflowWorker::inProcess(registry(), $concurrency, logger: logger()),
    $kind === 'workflow' => WorkflowWorker::dispatchingTo($url, $concurrency, logger: logger()),
    $kind === 'configuration' => new ConfigurationWorker(
        'configstore',
        static function (ConfigurationUpdate $update): void {
            foreach ($update->items as $key => $item) {
                redis()->call('HSET', counter('configuration'), (string) $key, $item->value);
            }
            done('updates', 'configuration');
        },
        logger: logger(),
    ),
};
report('start');
try {
    $worker->run();
} finally {
    report('end');
}
