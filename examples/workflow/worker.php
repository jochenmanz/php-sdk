<?php

declare(strict_types=1);

require_once __DIR__ . '/../../vendor/autoload.php';

use Dapr\Workflow\ActivityContext;
use Dapr\Workflow\Registry;
use Dapr\Workflow\WorkflowContext;
use Dapr\Workflow\WorkflowWorker;

$registry = new Registry()
    ->workflow('ApprovalWorkflow', static function (WorkflowContext $context, array $document): array {
        $reviewer = $context->callActivity('AssignReviewer', $document['documentId'])->await();
        $decision = $context->waitForExternalEvent('approval')->await();
        if ($document['waitForFinish'] ?? false) {
            $context->waitForExternalEvent('finish')->await();
        }

        return ['reviewer' => $reviewer, 'approved' => $decision['approved']];
    })
    ->activity('AssignReviewer', static fn(ActivityContext $context, string $documentId): string => "reviewer of {$documentId}");

WorkflowWorker::inProcess($registry)->run();
