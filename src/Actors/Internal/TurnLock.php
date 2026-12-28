<?php

declare(strict_types=1);

namespace Dapr\Actors\Internal;

use Dapr\Actors\ActorReference;
use Dapr\Client\SidecarConfig;
use Dapr\Exceptions\Internal\ActorBusy;
use Dapr\Exceptions\Internal\CacheFailure;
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

    /** @var array<string, resource> the locked file of each actor with turns in this process */
    private array $files = [];

    /** @var array<string, int> how many turns each of them has */
    private array $turns = [];

    private ?string $directory = null;

    /**
     * @param string $chain reentrancy token of the turn, empty if it belongs to no call chain
     *
     * @throws ActorBusy when another process runs a turn of another call chain
     * @throws LockFailure when the lock files cannot be used
     * @throws \JsonException when the actor type or ID is not valid UTF-8
     */
    public function enter(ActorReference $reference, #[\SensitiveParameter] string $chain): void
    {
        $key = KeyLedger::keyOf($reference);
        if (!array_key_exists($key, $this->files)) {
            $this->files[$key] = $this->lock($key, $chain) ?? throw new ActorBusy($reference);
        }
        $this->turns[$key] = ($this->turns[$key] ?? 0) + 1;
    }

    public function leave(ActorReference $reference): void
    {
        $key = KeyLedger::keyOf($reference);
        if (--$this->turns[$key] > 0) {
            return;
        }
        $file = $this->files[$key];
        unset($this->files[$key], $this->turns[$key]);
        $gate = $this->open($this->gate($key));
        if ($gate !== null && flock($gate, LOCK_EX) && flock($file, LOCK_EX | LOCK_NB)) {
            self::quietly(static fn(): bool => unlink(stream_get_meta_data($file)['uri']));
        }
        // Closing is not enough: a child process of the app may have inherited the file.
        flock($file, LOCK_UN);
        fclose($file);
    }

    /**
     * Returning closes the gate, which unlocks it.
     *
     * @return resource|null null when the actor is busy
     */
    private function lock(string $key, string $chain): mixed
    {
        $gate = $this->directory === null ? null : $this->open($this->gate($key));
        if ($gate === null) { // the first time, or the directory was cleaned up
            $this->directory = self::prepareDirectory();
            $gate = $this->open($this->gate($key));
        }
        $file = $gate !== null && flock($gate, LOCK_EX) ? $this->open($this->path($key)) : null;
        if ($file === null) {
            throw self::unusable((string) $this->directory);
        }
        $token = $chain === '' ? '' : hash('xxh128', $chain);
        if (!flock($file, LOCK_EX | LOCK_NB)) {
            $isSameChain = $token !== '' && hash_equals($token, (string) stream_get_contents($file));

            return $isSameChain && flock($file, LOCK_SH | LOCK_NB) ? $file : null;
        }

        return ftruncate($file, 0) && fwrite($file, $token) === strlen($token) && fflush($file) && flock($file, LOCK_SH)
            ? $file
            : throw self::unusable((string) $this->directory);
    }

    /**
     * Apps on one machine may have actors of the same name, but not the same sidecar.
     */
    private function path(string $key): string
    {
        return "{$this->directory}/" . hash('xxh128', SidecarConfig::fromEnvironment()->httpEndpoint . $key);
    }

    private function gate(string $key): string
    {
        return "{$this->directory}/gate-" . (crc32($key) % self::GATES);
    }

    /**
     * @return resource|null
     */
    private function open(string $path): mixed
    {
        // `e` keeps the file from programs that the app starts
        $file = self::quietly(static fn(): mixed => fopen($path, 'c+e'));

        return $file === false ? null : $file;
    }

    /**
     * @throws LockFailure
     */
    private static function prepareDirectory(): string
    {
        $directory = ProxyCachePath::temporaryDirectory('dapr-actor-locks');
        self::quietly(static fn(): bool => is_dir($directory) || mkdir($directory, 0o700));
        try {
            ProxyCachePath::assertDirectory($directory);
        } catch (CacheFailure $untrusted) {
            throw self::unusable($directory, $untrusted);
        }

        return $directory;
    }

    private static function unusable(string $directory, ?\Throwable $cause = null): LockFailure
    {
        return new LockFailure(
            "Cannot lock actors in '{$directory}', so their calls could overlap. PHP needs a folder for temporary files that it can "
            . 'write to: set the environment variable TMPDIR or sys_temp_dir in php.ini.',
            previous: $cause,
        );
    }

    /**
     * @template T
     *
     * @param \Closure(): T $call
     *
     * @return T
     */
    private static function quietly(\Closure $call): mixed
    {
        set_error_handler(static fn(): bool => true);
        try {
            return $call();
        } finally {
            restore_error_handler();
        }
    }
}
