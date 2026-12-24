<?php
// Check 6: php worker.php <yield|fiber>. Both styles are the same workflow; the log shows what really ran.
declare(strict_types=1);
require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Dapr\Workflow\ActivityContext;
use Dapr\Workflow\Registry;
use Dapr\Workflow\WorkflowContext;
use Dapr\Workflow\WorkflowWorker;

final readonly class Receipt { public function __construct(public string $id, public int $amount) {} }

$style = $argv[1];
$say = static function (string $line) use ($style): void { fprintf(STDOUT, "%s %d %s %s\n", date('H:i:s'), getmypid(), $style, $line); };

/** A helper that waits: with fibers an ordinary function with an ordinary return type. */
function charge(WorkflowContext $ctx, int $amount): Receipt
{
    return $ctx->callActivity('Charge', $amount, as: Receipt::class)->await() ?? throw new RuntimeException('no receipt');
}

$fiber = static function (WorkflowContext $ctx, array $order) use ($say): array {
    $say('turn starts');
    $ctx->callActivity('Lock', $order['id'])->await();
    try {
        $receipt = charge($ctx, $order['amount']);
        $ctx->createTimer(5)->await();
        $parcel = $ctx->callChildWorkflow('Ship', $receipt->id, as: 'string')->await();
        [$mail, $invoice] = $ctx->whenAll([$ctx->callActivity('Mail', $parcel), $ctx->callActivity('Invoice', $receipt->amount)])->await();
    } finally {
        $ctx->callActivity('Unlock', $order['id'])->await();
    }
    $say('workflow ends');

    return [$receipt->id, $parcel, $mail, $invoice];
};
$yield = static function (WorkflowContext $ctx, array $order) use ($say): Generator {
    $say('turn starts');
    yield $ctx->callActivity('Lock', $order['id']);
    try {
        $receipt = yield $ctx->callActivity('Charge', $order['amount'], as: Receipt::class);
        yield $ctx->createTimer(5);
        $parcel = yield $ctx->callChildWorkflow('Ship', $receipt->id, as: 'string');
        [$mail, $invoice] = yield $ctx->whenAll([$ctx->callActivity('Mail', $parcel), $ctx->callActivity('Invoice', $receipt->amount)]);
    } finally {
        yield $ctx->callActivity('Unlock', $order['id']);
    }
    $say('workflow ends');

    return [$receipt->id, $parcel, $mail, $invoice];
};

$activity = static fn(Closure $work): Closure => static function (ActivityContext $ctx, mixed $input) use ($work, $say): mixed {
    $say("activity {$ctx->getActivityName()} starts");
    $result = $work($input);
    $say("activity {$ctx->getActivityName()} ends");

    return $result;
};
$registry = new Registry()
    ->workflow('Order', $style === 'fiber' ? $fiber : $yield)
    ->workflow('Ship', $style === 'fiber'
        ? static fn(WorkflowContext $ctx, string $id): string => $ctx->callActivity('Pack', $id, as: 'string')->await()
        : static function (WorkflowContext $ctx, string $id): Generator { return yield $ctx->callActivity('Pack', $id, as: 'string'); })
    ->activity('Lock', $activity(static fn(string $id): string => "lock $id"))
    ->activity('Charge', $activity(static function (int $amount): array { sleep(3); return ['id' => "r-$amount", 'amount' => $amount]; }))
    ->activity('Pack', $activity(static function (string $id): string { sleep(2); return "parcel of $id"; }))
    ->activity('Mail', $activity(static fn(string $parcel): string => "mailed $parcel"))
    ->activity('Invoice', $activity(static fn(int $amount): string => "invoice over $amount"))
    ->activity('Unlock', $activity(static fn(string $id): string => "unlock $id"));
$say('worker starts');
WorkflowWorker::inProcess($registry)->run();
