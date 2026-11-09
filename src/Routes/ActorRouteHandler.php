<?php

declare(strict_types=1);

namespace Dapr\Routes;

use Dapr\Actors\ActorReference;
use Dapr\Actors\ActorRuntime;
use Dapr\Actors\IActor;
use Dapr\Actors\Reminder;
use GuzzleHttp\Psr7\Utils;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

class ActorRouteHandler
{
    public function __construct(
        private ActorRuntime $runtime,
    ) {}

    // @mago-expect lint:excessive-parameter-list — Dapr actor route signature
    public function __invoke(
        string $actorType,
        string $actorId,
        string $methodName,
        ?string $reminderName,
        RequestInterface $request,
        ResponseInterface $response,
    ): ResponseInterface {
        $arg = json_decode($request->getBody()->getContents(), true);

        if ($methodName === 'remind') {
            $this->runtime->resolveActor(
                new ActorReference($actorId, $actorType),
                static fn(IActor $actor) => $actor->remind($reminderName, Reminder::fromApi($reminderName, $arg)),
            );

            return $response;
        }

        if ($methodName === 'timer') {
            return $this->runtime->resolveActor(
                new ActorReference($actorId, $actorType),
                fn(IActor $actor) => $response->withBody(Utils::streamFor(json_encode($this->runtime->doMethod(
                    $actor,
                    $arg['callback'],
                    $arg['data'],
                )))),
            );
        }

        return $this->runtime->resolveActor(
            new ActorReference($actorId, $actorType),
            fn(IActor $actor) => $response->withBody(Utils::streamFor(json_encode($this->runtime->doMethod(
                $actor,
                $methodName,
                $arg,
            )))),
        );
    }

    public function deactivate(string $actorType, string $actorId): void
    {
        $this->runtime->resolveActor(
            new ActorReference($actorId, $actorType),
            fn(IActor $actor) => $this->runtime->deactivateActor($actor, $actorType),
        );
    }
}
