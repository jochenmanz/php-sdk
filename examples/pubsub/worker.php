<?php

declare(strict_types=1);

require_once __DIR__ . '/../../vendor/autoload.php';

use Dapr\PubSub\TopicWorker;

TopicWorker::inProcess(require __DIR__ . '/handler.php')->run();
