<?php
// Check 2, unusual cases: what code runs when a turn ends while the workflow waits? Compares both styles.
declare(strict_types=1);
require dirname(__DIR__) . '/vendor/autoload.php';

use Dapr\Workflow\Internal\Replay\OrchestrationExecutor;
use Dapr\Workflow\WorkflowContext as C;

$log = [];
$say = static function (string $text) use (&$log): void { $log[] = $text; };

$stepY = static function (C $c): Generator { try { yield $c->callActivity('Work'); } finally { yield $c->callActivity('Unlock'); } };
$stepF = static function (C $c): void { try { $c->callActivity('Work')->await(); } finally { $c->callActivity('Unlock')->await(); } };
$swallowY = static function (C $c): Generator { try { yield $c->callActivity('Work'); } finally { return 'default'; } };
$swallowF = static function (C $c): string { try { $c->callActivity('Work')->await(); } finally { return 'default'; } };

$cases = [
    'finally waits, same function, caught outside' => [
        static function (C $c) use ($say): Generator {
            try { try { yield $c->callActivity('Work'); } finally { yield $c->callActivity('Unlock'); } } catch (Throwable $e) { $say('CATCH ' . $e->getMessage()); }
            $say('CODE AFTER');
        },
        static function (C $c) use ($say): void {
            try { try { $c->callActivity('Work')->await(); } finally { $c->callActivity('Unlock')->await(); } } catch (Throwable $e) { $say('CATCH ' . $e->getMessage()); }
            $say('CODE AFTER');
        },
    ],
    'finally waits in a helper, caught by the workflow' => [
        static function (C $c) use ($say, $stepY): Generator {
            try { yield from $stepY($c); } catch (Throwable $e) { $say('CATCH ' . $e->getMessage()); }
            $say('CODE AFTER');
        },
        static function (C $c) use ($say, $stepF): void {
            try { $stepF($c); } catch (Throwable $e) { $say('CATCH ' . $e->getMessage()); }
            $say('CODE AFTER');
        },
    ],
    'the same in a loop that retries for ever (stopped after 1000 rounds)' => [
        static function (C $c) use ($say, $stepY): Generator {
            for ($i = 0; $i < 1000; $i++) { try { yield from $stepY($c); return; } catch (Throwable) {} }
            $say('WOULD LOOP FOR EVER');
        },
        static function (C $c) use ($say, $stepF): void {
            for ($i = 0; $i < 1000; $i++) { try { $stepF($c); return; } catch (Throwable) {} }
            $say('WOULD LOOP FOR EVER');
        },
    ],
    'the same loop, all in one function' => [
        static function (C $c) use ($say): Generator {
            for ($i = 0; $i < 1000; $i++) { try { try { yield $c->callActivity('Work'); } finally { yield $c->callActivity('Unlock'); } return; } catch (Throwable) {} }
            $say('WOULD LOOP FOR EVER');
        },
        static function (C $c) use ($say): void {
            for ($i = 0; $i < 1000; $i++) { try { try { $c->callActivity('Work')->await(); } finally { $c->callActivity('Unlock')->await(); } return; } catch (Throwable) {} }
            $say('WOULD LOOP FOR EVER');
        },
    ],
    'a finally that polls until an activity says yes' => [
        static function (C $c): Generator { try { yield $c->callActivity('Work'); } finally { while (!yield $c->callActivity('IsClean')) {} } },
        static function (C $c): void { try { $c->callActivity('Work')->await(); } finally { while (!$c->callActivity('IsClean')->await()) {} } },
    ],
    'a finally that uses the result, caught by the workflow' => [
        static function (C $c) use ($say): Generator { try { try { yield $c->callActivity('Work'); } finally { (yield $c->callActivity('Clean'))->ok(); } } catch (Throwable $e) { $say('CATCH ' . $e->getMessage()); } },
        static function (C $c) use ($say): void { try { try { $c->callActivity('Work')->await(); } finally { $c->callActivity('Clean')->await()->ok(); } } catch (Throwable $e) { $say('CATCH ' . $e->getMessage()); } },
    ],
    'a finally of a helper that polls, and a loop that retries for ever (stopped after 1000 rounds)' => [
        static function (C $c) use ($say): Generator {
            $step = static function () use ($c): Generator { try { yield $c->callActivity('Work'); } finally { while (!yield $c->callActivity('IsClean')) {} } };
            for ($i = 0; $i < 1000; $i++) { try { yield from $step(); return; } catch (Throwable) {} }
            $say('WOULD LOOP FOR EVER');
        },
        static function (C $c) use ($say): void {
            $step = static function () use ($c): void { try { $c->callActivity('Work')->await(); } finally { while (!$c->callActivity('IsClean')->await()) {} } };
            for ($i = 0; $i < 1000; $i++) { try { $step(); return; } catch (Throwable) {} }
            $say('WOULD LOOP FOR EVER');
        },
    ],
    'return inside the finally of a helper' => [
        static function (C $c) use ($say, $swallowY): Generator { $say('CODE AFTER, helper returned ' . (yield from $swallowY($c))); },
        static function (C $c) use ($say, $swallowF): void { $say('CODE AFTER, helper returned ' . $swallowF($c)); },
    ],
];
foreach ($cases as $title => $styles) {
    echo $title, "\n";
    foreach (['yield' => $styles[0], 'fiber' => $styles[1]] as $style => $workflow) {
        $log = [];
        $result = new OrchestrationExecutor('i')->execute($workflow, null);
        $names = array_map(static fn(object $a): string => $a->name ?? $a::class, $result->actions);
        printf("  %s: runs [%s], asks Dapr for [%s]\n", $style, implode(' | ', $log), implode(', ', $names));
    }
}
