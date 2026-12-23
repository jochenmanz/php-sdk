<?php

declare(strict_types=1);

namespace Dapr\Exceptions\Http;

/**
 * The payload of a callback does not fit the class that `dataAs()` was asked for. An invoked method that lets it pass
 * answers its caller `400`.
 */
class MalformedPayload extends MalformedRequest {}
