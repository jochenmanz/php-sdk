<?php

declare(strict_types=1);

namespace Dapr\Tests\Fixtures\AppCallback;

use Closure;
use Dapr\Actors\AbstractActor;
use Dapr\Actors\ActorReference;
use Dapr\Actors\Reminder;
use Dapr\Client\Handlers\ActorHandler;
use Psr\Log\LoggerInterface;
use RuntimeException;

class CallbackActor extends AbstractActor implements CallbackActorApi
{
    /** @var list<array{string, mixed}> */
    public static array $log = [];

    /** @var (Closure(Reminder): mixed)|null */
    public static ?Closure $onRemind = null;

    public function __construct(
        protected string $id,
        private readonly CallbackActorState $state,
        private readonly ActorHandler $actors,
        private readonly LoggerInterface $logger,
    ) {
        parent::__construct($id);
    }

    public function getType(): string
    {
        return 'CallbackActor';
    }

    public function echo(array $value): array
    {
        return $value;
    }

    public function reflect(bool|string $value): array
    {
        return ['type' => get_debug_type($value), 'value' => $value];
    }

    public function whoAmI(): string
    {
        return $this->id;
    }

    public function bump(): int
    {
        return ++$this->state->count;
    }

    public function bumpAndFail(): never
    {
        $this->state->count++;

        throw new RuntimeException('boom');
    }

    public function fail(): never
    {
        throw new RuntimeException('boom');
    }

    public function relay(): mixed
    {
        return $this->actors->invoke('POST', new ActorReference('other', 'CallbackActor'), 'whoAmI', as: 'string');
    }

    public function tick(mixed $data = null): void
    {
        self::$log[] = ['tick', $data];
    }

    #[\Override]
    public function remind(string $name, Reminder $data): void
    {
        if (self::$onRemind !== null) {
            (self::$onRemind)($data);
        }
        self::$log[] = ['remind:' . $name, $data->data];
    }

    #[\Override]
    public function onDeactivation(): void
    {
        self::$log[] = ['deactivate', $this->id];
    }

    public function localLabel(): string
    {
        return 'local';
    }

    protected function hidden(): string
    {
        return 'secret';
    }
}
