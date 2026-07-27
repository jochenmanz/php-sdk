<?php

/**
 * This file was automatically generated.
 */

namespace Dapr\Proxies;

use Dapr\Actors\ActorReference;
use Dapr\Actors\ActorTrait;
use Dapr\Actors\Attributes\DaprType;
use Dapr\Actors\IActor;
use Dapr\Client\Handlers\ActorHandler;

#[DaprType('TestActor')]
final class dapr_proxy_TestActor implements \Fixtures\ITestActor, IActor
{
	use ActorTrait;

	public string $id;
	public string $DAPR_TYPE = 'TestActor';
	private ActorReference $reference;


	#[\Dapr\Deserialization\Attributes\ArrayOf('string')]
	public function aFunction(
		#[\Dapr\Deserialization\Attributes\AsClass('SimpleObject')]
		$value,
	): array
	{
		$data = $value;
		$currentMethod = 'aFunction';
		$httpMethod = 'POST';
		$result = $this->actorHandler->invokeActorMethod($httpMethod, $this->getActorReference(), $currentMethod, $data ?? null, 'array');
		return $result;
	}


	public function emptyFunc()
	{
		$currentMethod = 'emptyFunc';
		$httpMethod = 'GET';
		$result = $this->actorHandler->invokeActorMethod($httpMethod, $this->getActorReference(), $currentMethod, $data ?? null, 'array');
		return $result;
	}


	public function getId(): string
	{
		return $this->id;
	}


	/**
	 * Handle a reminder
	 *
	 * @param string $name The name of the reminder
	 * @param Reminder $data The data from passed when the reminder was setup
	 */
	public function remind(string $name, \Dapr\Actors\Reminder $data): void
	{
		throw new \LogicException("Cannot call 'remind' outside the actor");
	}


	/**
	 * Called when the actor is activated
	 */
	public function onActivation(): void
	{
		throw new \LogicException("Cannot call 'onActivation' outside the actor");
	}


	/**
	 * Called when the actor is deactivated
	 */
	public function onDeactivation(): void
	{
		throw new \LogicException("Cannot call 'onDeactivation' outside the actor");
	}


	public function __construct(
		private ActorHandler $actorHandler,
	) {
	}


	private function getActorReference(): ActorReference
	{
		return $this->reference ??= new ActorReference($this->id, $this->DAPR_TYPE);
	}
}
