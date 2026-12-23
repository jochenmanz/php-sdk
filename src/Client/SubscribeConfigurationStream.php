<?php

declare(strict_types=1);

namespace Dapr\Client;

use Psr\Http\Message\StreamInterface;

/**
 * Server-Sent Events stream of configuration updates returned by the deprecated
 * {@see \Dapr\Client\Handlers\ConfigurationHandler::subscribe()}. Dapr 1.19 no longer streams over HTTP.
 *
 * @deprecated use {@see \Dapr\Client\Handlers\ConfigurationHandler::register()} with a mounted
 *             {@see \Dapr\AppCallback\ConfigurationReceiver}; removed in the next major version
 */
// @mago-expect lint:cyclomatic-complexity — Server-Sent Events require branching by line and event type
class SubscribeConfigurationStream
{
    private bool $stopped = false;

    private string $buffer = '';

    private ?string $subscriptionId = null;

    /**
     * @param ?\Closure(string): bool $unsubscribe ends the subscription on the sidecar, given its ID
     */
    public function __construct(
        private readonly StreamInterface $stream,
        private readonly \Closure $callback,
        private readonly ?\Closure $unsubscribe = null,
    ) {}

    /**
     * Stops reading, unsubscribes on the sidecar if the subscription ID is known, and closes the stream.
     * The stream is always closed even if unsubscribing fails (the failure is rethrown after closing).
     *
     * @throws \Dapr\Exceptions\DaprException when the sidecar rejects the unsubscribe or is unreachable
     */
    public function stop(): void
    {
        if ($this->stopped) {
            return;
        }
        $this->stopped = true;
        try {
            $this->unsubscribeOnSidecar();
        } finally {
            $this->stream->close();
        }
    }

    private function unsubscribeOnSidecar(): void
    {
        if ($this->unsubscribe !== null && $this->subscriptionId !== null) {
            ($this->unsubscribe)($this->subscriptionId);
        }
    }

    public function getSubscriptionId(): ?string
    {
        return $this->subscriptionId;
    }

    public function isStopped(): bool
    {
        return $this->stopped || $this->stream->eof();
    }

    public function process(): void
    {
        while (!$this->isStopped() && ($line = $this->readLine()) !== null) {
            if (str_starts_with($line, 'data: ')) {
                $this->buffer .= substr($line, 6);
                continue;
            }

            if ($line === '' && $this->buffer !== '') {
                $this->dispatch($this->buffer);
                $this->buffer = '';
            }
        }
    }

    private function dispatch(string $json): void
    {
        /** @var array{id?: string, items?: array<array-key, mixed>} $data */
        $data = json_decode($json, true);
        $id = $data['id'] ?? '';
        if ($id !== '') {
            $this->subscriptionId ??= $id;
        }

        ($this->callback)(
            new SubscribeConfigurationResponse(id: $id, items: ConfigurationItem::listFromArray($data['items'] ?? [])),
            $this,
        );
    }

    private function readLine(): ?string
    {
        $line = '';
        while (!$this->stream->eof()) {
            $char = $this->stream->read(1);
            if ($char === '') {
                break;
            }
            if ($char === "\n") {
                return $line;
            }
            if ($char !== "\r") {
                $line .= $char;
            }
        }
        return $line === '' && $this->stream->eof() ? null : $line;
    }
}
