<?php

declare(strict_types=1);

/*
 * Usage: php topic-worker.php <topic>
 */

require_once __DIR__ . '/../../vendor/autoload.php';

use Dapr\AppCallback\DaprAppBuilder;
use Dapr\AppCallback\DeliveryStatus;
use Dapr\AppCallback\TopicEvent;
use Dapr\Concurrency\Concurrent;
use Dapr\PubSub\Subscription;
use Dapr\PubSub\TopicWorker;
use Psr\Log\AbstractLogger;

$log = static fn(string $line): int|false => file_put_contents((string) getenv('SEEN'), "{$line}\n", FILE_APPEND);
$record = static function (TopicEvent $event) use ($log): ?DeliveryStatus {
    $data = $event->event->data;
    if (is_array($data) && array_key_exists('trace', $data)) {
        $data['trace'] = explode('-', $event->metadata['traceparent'] ?? '')[1] ?? null;
    }
    $log("{$event->topic} " . json_encode($data, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    if (is_array($data) && array_key_exists('slow', $data)) {
        Concurrent::delay(1.0);
        $log("{$event->topic} finished");
    }

    return is_array($data) && array_key_exists('drop', $data) && !str_ends_with($event->topic, '-dead')
        ? DeliveryStatus::Drop
        : null;
};
$handler = new DaprAppBuilder()
    ->topic(new Subscription('pubsub', $argv[1], deadLetterTopic: "{$argv[1]}-dead"), $record)
    ->topic(new Subscription('pubsub', "{$argv[1]}-dead"), $record)
    ->build();
$logger = new class() extends AbstractLogger {
    #[\Override]
    public function log(mixed $level, string|\Stringable $message, array $context = []): void
    {
        fwrite(STDERR, "{$message}\n");
    }
};
TopicWorker::inProcess($handler, logger: $logger)->run();
