<?php

declare(strict_types=1);

namespace Dapr\Client\Internal;

/**
 * Runs cURL handles at the same time and tells who added one when it has ended.
 *
 * @internal
 */
final class CurlLoop
{
    private readonly \CurlMultiHandle $multi;

    /** @var array<int, \Closure(int): void> by the ID of the handle */
    private array $listeners = [];

    public function __construct()
    {
        $this->multi = curl_multi_init();
    }

    /**
     * @param \Closure(int): void $ended receives cURL's error number, `0` for none
     */
    public function add(\CurlHandle $handle, \Closure $ended): void
    {
        $this->listeners[spl_object_id($handle)] = $ended;
        curl_multi_add_handle($this->multi, $handle);
    }

    public function remove(\CurlHandle $handle): void
    {
        unset($this->listeners[spl_object_id($handle)]);
        curl_multi_remove_handle($this->multi, $handle);
    }

    /** Sends and receives what is possible now. */
    public function proceed(): void
    {
        $running = 0;
        $queued = 0;
        curl_multi_exec($this->multi, $running);
        while (($message = curl_multi_info_read($this->multi, $queued)) !== false) {
            /** @var array{result: int, handle: \CurlHandle} $message */
            $listener = $this->listeners[spl_object_id($message['handle'])] ?? null;
            $this->remove($message['handle']);
            if ($listener !== null) {
                $listener($message['result']);
            }
        }
    }

    /** Waits until something may have arrived, or for the given time. */
    public function wait(float $seconds): void
    {
        if ($this->listeners === [] || curl_multi_select($this->multi, $seconds) === -1) {
            usleep(max(0, (int) ($seconds * 1e6)));
        }
    }
}
