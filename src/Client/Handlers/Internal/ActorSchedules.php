<?php

declare(strict_types=1);

namespace Dapr\Client\Handlers\Internal;

use Closure;
use Dapr\Actors\ActorReference;
use Dapr\Actors\Reminder;
use Dapr\Actors\Timer;
use Dapr\Client\Internal\ResponseJson;
use Dapr\Exceptions\DaprException;
use Dapr\Exceptions\MalformedResponse;
use Dapr\Helpers\Internal\JsonHelper;
use InvalidArgumentException;
use Psr\Http\Message\ResponseInterface;
use Throwable;

/**
 * Reads the timers or the reminders of an actor from the sidecar's responses.
 *
 * @template T of Reminder|Timer
 *
 * @phpstan-type Fields array{
 *     name?: string,
 *     actorID?: string,
 *     dueTime?: string,
 *     period?: string,
 *     repetitions?: int|null,
 *     callback?: string,
 *     data?: mixed,
 * }
 *
 * @internal
 */
final readonly class ActorSchedules
{
    private const array NOT_FOUND = ['ERR_ACTOR_REMINDER_NOT_FOUND', 'ERR_ACTOR_TIMER_NOT_FOUND'];

    private const array TYPES = [
        'actorID' => ['string'],
        'dueTime' => ['string'],
        'period' => ['string'],
        'repetitions' => ['int'],
        'callback' => ['string'],
    ];

    /**
     * @param string $kind plural, as in the API
     * @param Closure(Fields): T $create
     */
    private function __construct(
        private string $kind,
        private Closure $create,
    ) {}

    /** @return self<Reminder> */
    public static function reminders(): self
    {
        // `data` is decoded JSON here, whereas Reminder::fromArray() expects a JSON string, as in reminder callbacks:
        // encode it again so that payloads like "hello" or "123" stay strings.
        return new self('reminders', static fn(array $fields): Reminder => Reminder::fromArray([
            ...$fields,
            'data' => array_key_exists('data', $fields) ? JsonHelper::encode($fields['data']) : '[]',
        ]));
    }

    /** @return self<Timer> */
    public static function timers(): self
    {
        return new self('timers', Timer::fromArray(...));
    }

    /**
     * Turns the error for a timer or reminder that does not exist into null, and rethrows any other failure.
     */
    public static function absent(Throwable $failure): null
    {
        return $failure instanceof DaprException && in_array($failure->getDaprErrorCode(), self::NOT_FOUND, true)
            ? null
            : throw $failure;
    }

    /**
     * @return T|null
     *
     * @throws MalformedResponse
     */
    public function one(string $name, ResponseInterface $response): Reminder|Timer|null
    {
        if ($response->getStatusCode() !== 200) {
            return null;
        }
        $body = $response->getBody()->getContents();
        // @mago-expect analysis:mixed-assignment — Dapr supplies the fields; checked right below
        $value = ResponseJson::parse($response, $body, 'a JSON object or null');
        if ($value === null) {
            return null;
        }
        if (!is_array($value) || !ResponseJson::optional($value, self::TYPES)) {
            throw MalformedResponse::expected(
                "a JSON object with the fields of {$this->kind}, or null",
                $response,
                $body,
            );
        }

        return $this->create([[...$value, 'name' => $name]], $response, $body)[0];
    }

    /**
     * @return list<T>
     *
     * @throws MalformedResponse
     */
    public function all(ActorReference $actor, ResponseInterface $response): array
    {
        $body = $response->getBody()->getContents();
        $expected = "a JSON object with a list of {$this->kind}";
        // @mago-expect analysis:mixed-assignment — Dapr supplies the fields; checked right below
        $value = ResponseJson::parse($response, $body, $expected);
        if (!is_array($value) || !ResponseJson::listOfRecords($value, $this->kind, ['name'], self::TYPES)) {
            throw MalformedResponse::expected($expected, $response, $body);
        }
        /** @var list<Fields> $list */
        $list = $value[$this->kind] ?? [];

        // Dapr looks reminders up by a prefix, so those of the actor `a||b` come along with those of `a`.
        $own = array_values(array_filter(
            $list,
            static fn(array $fields): bool => ($fields['actorID'] ?? $actor->getActorId()) === $actor->getActorId(),
        ));

        return $this->create($own, $response, $body);
    }

    /**
     * @param list<Fields> $list
     *
     * @return list<T>
     */
    private function create(array $list, ResponseInterface $response, string $body): array
    {
        try {
            return array_map($this->create, $list);
        } catch (InvalidArgumentException) {
            throw MalformedResponse::expected("{$this->kind} with a readable dueTime and period", $response, $body);
        }
    }
}
