<?php

use Dapr\Actors\Attributes\Post;

/**
 * Interface ICounter
 */
interface ICounter
{
    /**
     * @return int The current count
     */
    function get_count(): int;

    /**
     * @return int The current count after incrementing
     */
    #[Post]
    function increment_and_get(): int;
}
