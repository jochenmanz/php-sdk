<?php

declare(strict_types=1);

namespace Dapr\Actors\Internal;

use Closure;
use Dapr\Actors\ActorReference;
use Dapr\Exceptions\Internal\ActorBusy;
use Dapr\Exceptions\Internal\LockFailure;

/**
 * Keeps the turns of an actor apart that run in different PHP processes of one machine. {@see KeyLedger} does so within a process.
 *
 * The sidecar starts the next call as soon as the caller of the running one has gone, and tells the app nothing.
 *
 * Each process that runs turns of an actor holds a shared lock on the file of the actor, which contains the reentrancy token of
 * the first one. Only who gets the file exclusively may start a new call chain. All steps on it happen under the lock of a gate, so
 * no other process sees them half done. The operating system releases the locks of a process that dies.
 *
 * @internal
 */
final class TurnLock
{
    /** Actors share these files, which stay. The file of an actor is deleted with its last turn. */
    private const int GATES = 64;

    /** Seconds after which the files that dead processes have left at a gate are deleted. */
    private const int SWEEP_AFTER = 60;

    /** @var array<string, resource> the locked file of each actor with turns in this process */
    private array $files = [];

    /** @var array<string, int> how many turns each of them has */
    private array $turns = [];

    /** The process that the turns belong to. */
    private int $process = 0;

    /**
     * @param Closure(): string $sidecar tells sidecars apart: apps on one machine may have actors of the same name, but not the
     *                                   same sidecar
     */
    public function __construct(
        private readonly Closure $sidecar,
    ) {}

    /**
     * @param string $chain reentrancy token of the turn, empty if it belongs to no call chain
     *
     * @throws ActorBusy when another process runs a turn of another call chain
     * @throws LockFailure when the lock files cannot be used
     * @throws \JsonException when the actor type or ID is not valid UTF-8
     */
    public function enter(ActorReference $reference, #[\SensitiveParameter] string $chain): void
    {
        $this->forgetTurnsOfParentProcess();
        $key = KeyLedger::keyOf($reference);
        if (!array_key_exists($key, $this->files)) {
            $this->files[$key] = $this->lock($key, $chain) ?? throw new ActorBusy($reference);
        }
        $this->turns[$key] = ($this->turns[$key] ?? 0) + 1;
    }

    public function leave(ActorReference $reference): void
    {
        $this->forgetTurnsOfParentProcess();
        $key = KeyLedger::keyOf($reference);
        $file = $this->files[$key] ?? null;
        if ($file === null || --$this->turns[$key] > 0) {
            return;
        }
        unset($this->files[$key], $this->turns[$key]);
        $path = stream_get_meta_data($file)['uri'];
        $gate = self::open(self::gateOf($path));
        if ($gate !== null && flock($gate, LOCK_EX)) {
            self::deleteUnused($file, $path);
        }
        // Closing is not enough: a child process of the app may have inherited the file.
        flock($file, LOCK_UN);
        fclose($file);
    }

    /**
     * A child process that the app has forked ends the turns that it finds in its memory, but they still run in the parent. Closing
     * the files here leaves the locks of the parent alone.
     */
    private function forgetTurnsOfParentProcess(): void
    {
        $process = (int) getmypid();
        if ($process !== $this->process) {
            $this->files = [];
            $this->turns = [];
            $this->process = $process;
        }
    }

    /**
     * Returning closes the gate, which unlocks it.
     *
     * @return resource|null null when the actor is busy
     */
    private function lock(string $key, string $chain): mixed
    {
        $directory = self::prepareDirectory();
        $path = $directory . '/' . (crc32($key) % self::GATES) . '-' . hash('xxh128', ($this->sidecar)() . $key);
        $gate = self::open(self::gateOf($path));
        $file = $gate !== null && flock($gate, LOCK_EX) ? self::open($path) : null;
        if ($gate === null || $file === null) {
            throw self::unusable($directory, 'PHP cannot create and lock files there');
        }
        $token = $chain === '' ? '' : hash('xxh128', $chain);
        if (!flock($file, LOCK_EX | LOCK_NB)) {
            $isSameChain = $token !== '' && hash_equals($token, (string) stream_get_contents($file));

            return $isSameChain && flock($file, LOCK_SH | LOCK_NB) ? $file : null;
        }
        if (
            !ftruncate($file, 0)
            || fwrite($file, $token) !== strlen($token)
            || !fflush($file)
            || !flock($file, LOCK_SH)
        ) {
            throw self::unusable($directory, 'PHP cannot write to files there');
        }
        self::sweep($gate, self::gateOf($path));

        return $file;
    }

    /**
     * Deletes the files that dead processes have left at the gate, which the caller has locked.
     *
     * @param resource $gate
     */
    private static function sweep(mixed $gate, string $gatePath): void
    {
        if ((time() - (int) (fstat($gate)['mtime'] ?? 0)) <= self::SWEEP_AFTER) {
            return;
        }
        touch($gatePath);
        $prefix = substr(basename($gatePath), strlen('gate-')) . '-';
        foreach (scandir(dirname($gatePath)) ?: [] as $name) {
            $path = dirname($gatePath) . "/{$name}";
            $file = str_starts_with($name, $prefix) ? self::open($path) : null;
            if ($file !== null) {
                self::deleteUnused($file, $path);
            }
        }
    }

    /**
     * Deletes the file unless another process holds it. If somebody has cleaned up the directory, a turn of another process may
     * have a new file at this path, which stays.
     *
     * @param resource $file
     */
    private static function deleteUnused(mixed $file, string $path): void
    {
        clearstatcache(true, $path);
        $current = self::quietly(static fn(): array|false => lstat($path));
        if (
            flock($file, LOCK_EX | LOCK_NB)
            && $current !== false
            && $current['ino'] === (fstat($file)['ino'] ?? null)
        ) {
            self::quietly(static fn(): bool => unlink($path));
        }
    }

    /** The file of an actor begins with the number of its gate. */
    private static function gateOf(string $path): string
    {
        return dirname($path) . '/gate-' . (int) basename($path);
    }

    /**
     * @return resource|null
     */
    private static function open(string $path): mixed
    {
        // `e` keeps the file from programs that the app starts
        $file = self::quietly(static fn(): mixed => fopen($path, 'c+e'));

        return $file === false ? null : $file;
    }

    /**
     * Other users must not be able to put files or links into the directory. Checked each time, because it may have been cleaned
     * up and created by somebody else since.
     *
     * @throws LockFailure
     */
    private static function prepareDirectory(): string
    {
        $directory = ProxyCachePath::temporaryDirectory('dapr-actor-locks');
        clearstatcache(true, $directory);
        self::quietly(static fn(): bool => is_dir($directory) || mkdir($directory, 0o700));
        $entry = self::quietly(static fn(): array|false => lstat($directory));
        if ($entry === false || ($entry['mode'] & 0o170_000) !== 0o040_000) {
            throw self::unusable($directory, 'PHP cannot create this folder');
        }
        // Windows has neither owners nor permissions of this kind.
        if (
            PHP_OS_FAMILY !== 'Windows'
            && ($entry['uid'] !== ProxyCachePath::effectiveUser() || ($entry['mode'] & 0o022) !== 0)
        ) {
            throw self::unusable($directory, 'it belongs to another user, or others can write to it');
        }

        return $directory;
    }

    private static function unusable(string $directory, string $reason): LockFailure
    {
        return new LockFailure(
            "Cannot lock actors in '{$directory}', so their calls could overlap: {$reason}. To use another folder, set the "
            . 'environment variable TMPDIR, or sys_temp_dir in php.ini.',
        );
    }

    /**
     * @template T
     *
     * @param Closure(): T $call
     *
     * @return T
     */
    private static function quietly(Closure $call): mixed
    {
        set_error_handler(static fn(): bool => true);
        try {
            return $call();
        } finally {
            restore_error_handler();
        }
    }
}
