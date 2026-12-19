<?php

use Dapr\Actors\Attributes\Get;
use Dapr\Actors\Attributes\Post;

#[\Dapr\Actors\Attributes\ActorInterface]
interface ICounter
{
	#[Get]
	function get_count(): int;

	#[Post]
	function increment_and_get(): int;
}
