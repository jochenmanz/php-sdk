<?php

declare(strict_types=1);

namespace App\Controller;

use Dapr\Actors\ActorProxy;
use Dapr\Actors\ActorReference;
use Dapr\Actors\IActorReference;
use Dapr\Actors\Reminder;
use Dapr\Actors\Timer;
use Dapr\Client\BindingRequest;
use Dapr\Client\DaprClient;
use Dapr\Client\StateTransactionRequest;
use Dapr\Helpers\IntervalHelper;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

// @mago-expect lint:too-many-methods — Demo controller exposing every Dapr building block
#[Route('/dapr/demo')]
class DaprDemoController extends AbstractController
{
    public function __construct(
        private DaprClient $dapr,
    ) {}

    #[Route('/state/save/{key}/{value}', methods: ['GET'])]
    public function stateSave(string $key, string $value): JsonResponse
    {
        $this->dapr->state->saveState('statestore', $key, $value);
        return new JsonResponse(['saved' => true, 'key' => $key, 'value' => $value]);
    }

    #[Route('/state/get/{key}', methods: ['GET'])]
    public function stateGet(string $key): JsonResponse
    {
        $value = $this->dapr->state->getState('statestore', $key);
        return new JsonResponse(['key' => $key, 'value' => $value]);
    }

    #[Route('/state/delete/{key}', methods: ['GET'])]
    public function stateDelete(string $key): JsonResponse
    {
        $this->dapr->state->deleteState('statestore', $key);
        return new JsonResponse(['deleted' => true, 'key' => $key]);
    }

    #[Route('/state/bulk', methods: ['GET'])]
    public function stateBulk(): JsonResponse
    {
        $results = $this->dapr->state->getBulkState('statestore', ['key1', 'key2', 'key3']);
        return new JsonResponse($results);
    }

    #[Route('/state/query', methods: ['GET'])]
    public function stateQuery(): JsonResponse
    {
        $results = $this->dapr->state->query('statestore', [
            'filter' => ['EQ' => ['key' => 'value']],
            'page' => ['limit' => 10],
        ]);
        return new JsonResponse($results);
    }

    #[Route('/state/transaction', methods: ['GET'])]
    public function stateTransaction(): JsonResponse
    {
        $this->dapr->state->executeStateTransaction('statestore', [
            StateTransactionRequest::upsert('tx-key', 'tx-value'),
            StateTransactionRequest::upsert('tx-key2', ['nested' => 'data']),
        ]);
        return new JsonResponse(['transaction' => 'completed']);
    }

    #[Route('/actor/increment/{actorId}', methods: ['GET'])]
    public function actorIncrement(string $actorId): JsonResponse
    {
        $ref = new ActorReference($actorId, 'DemoActor');
        $result = $this->dapr->actor->invokeActorMethod('POST', $ref, 'increment');
        return new JsonResponse(['actorId' => $actorId, 'counter' => $result]);
    }

    #[Route('/actor/get/{actorId}', methods: ['GET'])]
    public function actorGet(string $actorId): JsonResponse
    {
        $ref = new ActorReference($actorId, 'DemoActor');
        $counter = $this->dapr->actor->invokeActorMethod('GET', $ref, 'getCounter');
        return new JsonResponse(['actorId' => $actorId, 'counter' => $counter]);
    }

    #[Route('/actor/reminder/{actorId}/{name}', methods: ['GET'])]
    public function actorCreateReminder(string $actorId, string $name): JsonResponse
    {
        $ref = new ActorReference($actorId, 'DemoActor');
        $reminder = new Reminder(
            name: $name,
            dueTime: IntervalHelper::fromSeconds(5),
            period: IntervalHelper::fromSeconds(10),
        );
        $this->dapr->actor->createActorReminder($ref, $reminder);
        return new JsonResponse(['reminder' => 'created', 'name' => $name]);
    }

    #[Route('/actor/timer/{actorId}/{name}', methods: ['GET'])]
    public function actorCreateTimer(string $actorId, string $name): JsonResponse
    {
        $ref = new ActorReference($actorId, 'DemoActor');
        $timer = new Timer(
            name: $name,
            dueTime: IntervalHelper::fromSeconds(3),
            period: IntervalHelper::fromSeconds(10),
            callback: 'increment',
            data: null,
        );
        $this->dapr->actor->createActorTimer($ref, $timer);
        return new JsonResponse(['timer' => 'created', 'name' => $name]);
    }

    #[Route('/actor/save-state/{actorId}', methods: ['GET'])]
    public function actorSaveState(string $actorId): JsonResponse
    {
        $ref = new ActorReference($actorId, 'DemoActor');
        $transaction = new \Dapr\State\Internal\Transaction();
        $transaction->upsert('counter', 42);
        $success = $this->dapr->actor->saveActorState($ref, $transaction);
        return new JsonResponse(['saved' => $success]);
    }

    #[Route('/pubsub/publish/{topic}', methods: ['GET'])]
    public function pubsubPublish(string $topic): JsonResponse
    {
        $this->dapr->pubsub->publishEvent('pubsub', $topic, [
            'message' => 'Hello from Symfony!',
            'timestamp' => date('c'),
        ]);
        return new JsonResponse(['published' => true, 'topic' => $topic]);
    }

    #[Route('/pubsub/bulk/{topic}', methods: ['GET'])]
    public function pubsubPublishBulk(string $topic): JsonResponse
    {
        $this->dapr->pubsub->publishBulk('pubsub', $topic, [
            ['event' => ['id' => 1, 'msg' => 'first']],
            ['event' => ['id' => 2, 'msg' => 'second']],
        ]);
        return new JsonResponse(['published' => true, 'count' => 2]);
    }

    #[Route('/pubsub/orders', methods: ['POST'])]
    public function pubsubHandleOrder(Request $request): JsonResponse
    {
        $data = json_decode($request->getContent(), true);
        $this->dapr->state->saveState('statestore', 'last-order', $data);
        return new JsonResponse(['received' => true, 'order' => $data]);
    }

    #[Route('/invoke/{appId}/{method}', methods: ['GET'])]
    public function serviceInvoke(string $appId, string $method): JsonResponse
    {
        $response = $this->dapr->invoke->invokeMethod(
            'GET',
            new \Dapr\Client\AppId($appId),
            $method,
        );
        return new JsonResponse([
            'status' => $response->getStatusCode(),
            'body' => json_decode($response->getBody()->getContents(), true),
        ]);
    }

    #[Route('/secrets/{storeName}/{key}', methods: ['GET'])]
    public function getSecret(string $storeName, string $key): JsonResponse
    {
        $secret = $this->dapr->secret->getSecret($storeName, $key);
        return new JsonResponse(['secret' => $secret]);
    }

    #[Route('/secrets/{storeName}', methods: ['GET'])]
    public function getBulkSecret(string $storeName): JsonResponse
    {
        $secrets = $this->dapr->secret->getBulkSecret($storeName);
        return new JsonResponse($secrets);
    }

    #[Route('/binding/{bindingName}', methods: ['GET'])]
    public function invokeBinding(string $bindingName): JsonResponse
    {
        $response = $this->dapr->binding->invokeBinding(
            new BindingRequest($bindingName, 'create', json_encode(['data' => 'test'])),
        );
        return new JsonResponse([
            'binding' => $bindingName,
            'response' => $response->data,
        ]);
    }

    #[Route('/config/{storeName}', methods: ['GET'])]
    public function getConfiguration(string $storeName): JsonResponse
    {
        $config = $this->dapr->configuration->getConfiguration($storeName);
        return new JsonResponse($config);
    }

    #[Route('/lock/{storeName}/{resourceId}', methods: ['GET'])]
    public function tryLock(string $storeName, string $resourceId): JsonResponse
    {
        $owner = 'symfony-demo-' . getmypid();
        $acquired = $this->dapr->lock->tryLock($storeName, $resourceId, $owner, 30);
        return new JsonResponse([
            'acquired' => $acquired,
            'owner' => $owner,
            'resourceId' => $resourceId,
        ]);
    }

    #[Route('/unlock/{storeName}/{resourceId}', methods: ['GET'])]
    public function unlock(string $storeName, string $resourceId): JsonResponse
    {
        $owner = 'symfony-demo-' . getmypid();
        $status = $this->dapr->lock->unlock($storeName, $resourceId, $owner);
        return new JsonResponse([
            'status' => $status,
            'resourceId' => $resourceId,
        ]);
    }

    #[Route('/metadata', methods: ['GET'])]
    public function metadata(): JsonResponse
    {
        $metadata = $this->dapr->metadata->getMetadata();
        return new JsonResponse([
            'id' => $metadata?->id,
            'actors' => $metadata?->actors,
            'components' => $metadata?->components,
        ]);
    }

    #[Route('/health', methods: ['GET'])]
    public function health(): JsonResponse
    {
        $healthy = $this->dapr->sidecar->isHealthy();
        return new JsonResponse(['healthy' => $healthy]);
    }

    #[Route('/workflow/start/{workflowName}', methods: ['GET'])]
    public function workflowStart(string $workflowName): JsonResponse
    {
        $instanceId = $this->dapr->workflow->startWorkflow($workflowName, [
            'orderId' => 123,
            'product' => 'Widget',
            'quantity' => 5,
        ], 'wf-' . uniqid());
        return new JsonResponse(['instanceId' => $instanceId]);
    }

    #[Route('/workflow/state/{instanceId}', methods: ['GET'])]
    public function workflowState(string $instanceId): JsonResponse
    {
        $state = $this->dapr->workflow->getWorkflowState($instanceId);
        return new JsonResponse([
            'instanceId' => $state->instanceId,
            'workflowName' => $state->workflowName,
            'runtimeStatus' => $state->runtimeStatus->value,
            'createdAt' => $state->createdAt->format('c'),
        ]);
    }

    #[Route('/workflow/pause/{instanceId}', methods: ['GET'])]
    public function workflowPause(string $instanceId): JsonResponse
    {
        $this->dapr->workflow->pauseWorkflow($instanceId);
        return new JsonResponse(['paused' => true]);
    }

    #[Route('/workflow/resume/{instanceId}', methods: ['GET'])]
    public function workflowResume(string $instanceId): JsonResponse
    {
        $this->dapr->workflow->resumeWorkflow($instanceId);
        return new JsonResponse(['resumed' => true]);
    }

    #[Route('/workflow/raise-event/{instanceId}/{eventName}', methods: ['GET'])]
    public function workflowRaiseEvent(string $instanceId, string $eventName): JsonResponse
    {
        $this->dapr->workflow->raiseWorkflowEvent($instanceId, $eventName, ['approved' => true]);
        return new JsonResponse(['eventRaised' => true]);
    }

    #[Route('/workflow/terminate/{instanceId}', methods: ['GET'])]
    public function workflowTerminate(string $instanceId): JsonResponse
    {
        $this->dapr->workflow->terminateWorkflow($instanceId);
        return new JsonResponse(['terminated' => true]);
    }

    #[Route('/workflow/purge/{instanceId}', methods: ['GET'])]
    public function workflowPurge(string $instanceId): JsonResponse
    {
        $this->dapr->workflow->purgeWorkflow($instanceId);
        return new JsonResponse(['purged' => true]);
    }

    #[Route('/all', methods: ['GET'])]
    public function allInOne(): JsonResponse
    {
        $results = [];

        $results['health'] = $this->dapr->sidecar->isHealthy();

        $this->dapr->state->saveState('statestore', 'demo-key', 'demo-value');
        $results['state_get'] = $this->dapr->state->getState('statestore', 'demo-key');
        $this->dapr->state->deleteState('statestore', 'demo-key');

        $results['metadata'] = $this->dapr->metadata->getMetadata()?->id;

        return new JsonResponse($results);
    }
}
