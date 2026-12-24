<?php
// Check 4, memory that PHP does not count: the C stack of a fiber. Compares the resident memory of N waiting coroutines.
declare(strict_types=1);
$rss = static fn(): int => (int) preg_replace('/\D/', '', preg_grep('/^VmRSS/', file('/proc/self/status'))[array_key_first(preg_grep('/^VmRSS/', file('/proc/self/status')))]);
$n = 1000;
foreach (['generator', 'fiber'] as $style) {
    $held = array_fill(0, $n, null);
    [$php, $all] = [memory_get_usage(), $rss()];
    for ($i = 0; $i < $n; $i++) {
        if ($style === 'fiber') { $held[$i] = new Fiber(static function (): void { Fiber::suspend(1); }); $held[$i]->start(); }
        else { $held[$i] = (static function (): Generator { yield 1; })(); $held[$i]->current(); }
    }
    printf("%s: %.1f KB counted by PHP, %.1f KB resident, each\n", $style, (memory_get_usage() - $php) / 1024 / $n, ($rss() - $all) / $n);
    unset($held);
}
