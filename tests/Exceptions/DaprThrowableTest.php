<?php

declare(strict_types=1);

namespace Dapr\Tests\Exceptions;

use Dapr\AppCallback\Internal\CallbackFailed;
use Dapr\Exceptions\DaprThrowable;
use FilesystemIterator;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Throwable;

final class DaprThrowableTest extends TestCase
{
    /** The client guide promises that `catch (DaprThrowable)` catches whatever the SDK throws itself. */
    public function testCatchingADaprThrowableCatchesEveryExceptionOfTheSdk(): void
    {
        $source = dirname(__DIR__, 2) . '/src/';
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($source, FilesystemIterator::SKIP_DOTS));
        $exceptions = [];
        foreach ($files as $file) {
            $class = 'Dapr\\' . strtr(substr((string) $file, strlen($source), -strlen('.php')), '/', '\\');
            if (class_exists($class) && is_subclass_of($class, Throwable::class)) {
                $exceptions[] = $class;
            }
        }

        self::assertContains(\Dapr\Exceptions\DaprException::class, $exceptions);
        self::assertSame(
            [CallbackFailed::class], // never leaves the app handler
            array_values(array_filter($exceptions, static fn(string $class): bool => !is_a($class, DaprThrowable::class, true))),
        );
    }
}
