<?php

declare(strict_types=1);

namespace Dapr\AppCallback;

use Dapr\AppCallback\Internal\PayloadType;
use Dapr\Exceptions\Http\MalformedRequest;

final readonly class JobEvent
{
    /**
     * @param string $name the job's name, percent-decoded
     * @param mixed $data the body decoded from JSON, `null` for an empty body (a job scheduled without data), or the
     *                    body as a string when it is not JSON
     */
    public function __construct(
        public string $name,
        public mixed $data,
        public string $body,
    ) {}

    /**
     * The job's data as an object of this class, built like the `as` argument of the client's read methods.
     *
     * @template T of object
     *
     * @param class-string<T> $type
     *
     * @return T
     *
     * @throws MalformedRequest when the payload does not fit the class
     */
    public function dataAs(string $type): object
    {
        return PayloadType::hydrate($type, $this->data);
    }
}
