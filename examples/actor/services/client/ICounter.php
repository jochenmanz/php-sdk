<?php

use Dapr\Actors\Attributes\Post;

interface ICounter
{
    function get_count(): int;

    #[Post]
    function increment_and_get(): int;
}
