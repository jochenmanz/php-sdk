<?php

declare(strict_types=1);

namespace Dapr\Tests\Workflow;

use PHPUnit\Framework\TestCase;

/** EXPERIMENT: a slice of `experiment/fuzz.sh`, so that check 1 also runs on the PHP versions of the CI. */
final class WorkflowStylesFuzzTest extends TestCase
{
    public function testRandomWorkflowsGiveTheSameResultInBothStyles(): void
    {
        $root = dirname(__DIR__, 2);
        $hashes = [];
        foreach (['yield', 'fiber', 'mixed'] as $style) {
            $lines = [];
            exec(sprintf('%s %s %s 0 2000 %s 2>/dev/null', escapeshellarg(PHP_BINARY), escapeshellarg("$root/experiment/workflow-fuzz.php"), escapeshellarg($root), $style), $lines);
            self::assertCount(2000, $lines);
            $hashes[$style] = $lines;
        }
        self::assertSame($hashes['yield'], $hashes['fiber']);
        self::assertSame($hashes['yield'], $hashes['mixed']);
    }
}
