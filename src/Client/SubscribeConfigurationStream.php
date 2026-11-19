<?php

declare(strict_types=1);

namespace Dapr\Client;

use Psr\Http\Message\StreamInterface;

/**
 * A Server-Sent Events stream of configuration changes, from the deprecated
 * {@see \Dapr\Client\Handlers\ConfigurationHandler::subscribe()}. Dapr 1.19 does not stream over HTTP.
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
     * Stops reading, unsubscribes on the sidecar once the subscription ID is known, and closes the stream. The stream
     * is closed even when the sidecar cannot be told: the unsubscribe failure is then thrown after the cleanup, and
     * the subscription ends on the sidecar when it notices the closed connection.
     *
     * @throws \Dapr\Exceptions\DaprException when the sidecar rejects the unsubscribe or cannot be reached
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

    /**
     * The ID the sidecar gave this subscription; null until the first event arrived.
     */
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
            if ($char === "\r") {
                continue;
            }
            if ($char === "\n") {
                return $line;
            }
            $line .= $char;
        }
        return $line === '' && $this->stream->eof() ? null : $line;
    }
}
