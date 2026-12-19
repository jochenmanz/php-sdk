<?php

use Dapr\Actors\Attributes\Get;
use Dapr\Actors\Attributes\Post;

#[\Dapr\Actors\Attributes\ActorInterface]
interface ICounter
{
	/**
	 * @return int The current count
	 */
	#[Get]
	function get_count(): int;

	/**
	 * @return int The current count after incrementing
	 */
	#[Post]
	function increment_and_get(): int;
}
