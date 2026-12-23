<?php

declare(strict_types=1);

namespace Dapr\Actors\Internal;

use Dapr\Exceptions\DaprException;
use Dapr\Helpers\Internal\IntervalHelper;
use Dapr\Helpers\Internal\JsonHelper;
use Dapr\Worker\Internal\AppRequest;
use DateInterval;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Turns the app's response to `/dapr/config` into the message that registers its actor types on a stream.
 *
 * @internal
 */
final class ActorRegistration
{
    private function __construct() {}

    /**
     * @return array<string, mixed> a `SubscribeActorEventsRequestInitialAlpha1`
     *
     * @throws DaprException when the app does not return its actor types, or hosts none
     */
    public static function of(RequestHandlerInterface $app): array
    {
        $response = $app->handle(AppRequest::create('GET', '/dapr/config'));
        $body = (string) $response->getBody();
        if ($response->getStatusCode() !== 200 || !json_validate($body)) {
            throw new DaprException(
                "The app did not return its actor types (HTTP {$response->getStatusCode()} for /dapr/config)",
                statusCode: $response->getStatusCode(),
            );
        }
        // @mago-expect analysis:mixed-assignment — the app's JSON; checked below
        $config = JsonHelper::decode($body);
        if (!is_array($config) || !is_array($config['entities'] ?? null)) {
            throw new DaprException('The app did not return its actor types: /dapr/config has no list of entities');
        }
        /** @var array{
         *     entities: list<string>,
         *     actorIdleTimeout?: string,
         *     drainOngoingCallTimeout?: string,
         *     drainRebalancedActors?: bool,
         *     reentrancy?: array{enabled: bool, maxStackDepth?: int},
         * } $config
         */
        if ($config['entities'] === []) {
            throw new DaprException('The app hosts no actors, so there is nothing to serve');
        }
        $reentrancy = $config['reentrancy'] ?? null;

        return [
            'entities' => $config['entities'],
            'actor_idle_timeout' => self::duration($config['actorIdleTimeout'] ?? null),
            'drain_ongoing_call_timeout' => self::duration($config['drainOngoingCallTimeout'] ?? null),
            'drain_rebalanced_actors' => $config['drainRebalancedActors'] ?? null,
            'reentrancy' => $reentrancy === null
                ? null
                : ['enabled' => $reentrancy['enabled'], 'max_stack_depth' => $reentrancy['maxStackDepth'] ?? null],
        ];
    }

    /**
     * @return array{seconds: int, nanos: int}|null
     */
    private static function duration(?string $duration): ?array
    {
        if ($duration === null) {
            return null;
        }
        $interval = IntervalHelper::fromDaprInterval($duration) ?? new DateInterval('PT0S');

        return ['seconds' => self::seconds($interval), 'nanos' => (int) round($interval->f * 1e9)];
    }

    private static function seconds(DateInterval $interval): int
    {
        return ((($interval->d * 24) + $interval->h) * 3600) + ($interval->i * 60) + $interval->s;
    }
}
