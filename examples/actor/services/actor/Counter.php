<?php

use Dapr\Actors\AbstractActor;
use Dapr\Actors\Attributes\Get;
use Dapr\Actors\Attributes\Post;

/**
 * Class Counter
 */
class Counter extends AbstractActor implements ICounter
{
	public function __construct(string $id, private State $state)
	{
		parent::__construct($id);
	}

	public function getType(): string
	{
		return 'Counter';
	}
	
	#[Get]
	function get_count(): int
	{
		return $this->state->count;
	}
	
	#[Post]
	function increment_and_get(): int
	{
		return $this->state->count += 1;
	}
}
