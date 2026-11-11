<?php

declare(strict_types=1);

namespace Dapr\Client;

use Psr\Http\Message\StreamInterface;

// @mago-expect lint:cyclomatic-complexity — Server-Sent Events require branching by line and event type
class SubscribeConfigurationStream
{
    private bool $stopped = false;

    private string $buffer = '';

    public function __construct(
        private readonly StreamInterface $stream,
        private readonly \Closure $callback,
    ) {}

    public function stop(): void
    {
        $this->stopped = true;
        $this->stream->close();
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
                /** @var array{id?: string, items?: array<array-key, array{value?: string, version?: scalar|null, metadata?: array<array-key, mixed>}>} $data */
                $data = json_decode($this->buffer, true);
                $items = [];
                foreach ($data['items'] ?? [] as $key => $item) {
                    $items[$key] = new ConfigurationItem(
                        value: $item['value'] ?? '',
                        version: (string) ($item['version'] ?? ''),
                        metadata: $item['metadata'] ?? [],
                    );
                }
                $event = new SubscribeConfigurationResponse(id: $data['id'] ?? '', items: $items);
                ($this->callback)($event, $this);
                $this->buffer = '';
            }
        }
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
