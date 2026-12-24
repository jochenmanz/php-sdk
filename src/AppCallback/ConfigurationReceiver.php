<?php

declare(strict_types=1);

namespace Dapr\AppCallback;

use Closure;
use Dapr\AppCallback\Internal\AppToken;
use Dapr\AppCallback\Internal\ConfigurationPayload;
use Dapr\AppCallback\Internal\JsonResponses;
use Dapr\Exceptions\Internal\MalformedRequest;
use Dapr\Exceptions\Internal\Unauthorized;
use Dapr\Exceptions\TaskCancelled;
use Dapr\Helpers\Internal\ErrorLogger;
use InvalidArgumentException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Handles configuration change callbacks POSTed by the sidecar for one store after
 * {@see \Dapr\Client\Handlers\ConfigurationHandler::subscribe()}, invoking `$onUpdate(ConfigurationUpdate)`.
 *
 * Matches any `POST /configuration/{store}/...` path because Dapr 1.19 appends raw keys without escaping `/`, `?`,
 * or `#`; keys are read from the JSON body instead. Mount as {@see DaprAppHandler}'s fallback or as a framework route.
 * Unmatched paths delegate to `$fallback` (or return `404`).
 *
 * Responses: `200` on success, `500` on handler exception (Dapr 1.19 logs and does not redeliver), `400` on malformed
 * payloads, `401` without the token in `APP_API_TOKEN`, and `405` on non-POST methods.
 */
final class ConfigurationReceiver implements RequestHandlerInterface
{
    private const string PREFIX = '/configuration/';

    /** @var Closure(ConfigurationUpdate): mixed */
    private readonly Closure $onUpdate;

    private readonly LoggerInterface $logger;

    /**
     * @param callable(ConfigurationUpdate): mixed $onUpdate
     */
    public function __construct(
        private readonly string $storeName,
        callable $onUpdate,
        private readonly ?RequestHandlerInterface $fallback = null,
        ?LoggerInterface $logger = null,
    ) {
        if ($storeName === '') {
            throw new InvalidArgumentException('A configuration receiver needs a store name');
        }

        $this->onUpdate = $onUpdate(...);
        $this->logger = $logger ?? new ErrorLogger();
    }

    #[\Override]
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $path = $request->getUri()->getPath();
        if (!$this->owns($path)) {
            if ($this->fallback !== null) {
                return $this->fallback->handle($request);
            }

            return JsonResponses::error(404, 'ERR_NOT_FOUND', "No route for {$path}");
        }

        try {
            AppToken::check($request, $this->logger);
        } catch (Unauthorized) {
            return JsonResponses::error(401, 'ERR_UNAUTHORIZED', 'Unauthorized');
        }

        if (strtoupper($request->getMethod()) !== 'POST') {
            return JsonResponses::error(
                405,
                'ERR_METHOD_NOT_ALLOWED',
                "{$request->getMethod()} is not allowed for {$path}",
                ['Allow' => 'POST'],
            );
        }

        try {
            $update = ConfigurationPayload::update($this->storeName, (string) $request->getBody());
        } catch (MalformedRequest $malformed) {
            return JsonResponses::error(400, 'ERR_MALFORMED_REQUEST', $malformed->getMessage());
        }

        try {
            ($this->onUpdate)($update);
        } catch (TaskCancelled $cancelled) {
            throw $cancelled;
        } catch (Throwable $failure) {
            $this->logger->error('Configuration update of store {store} failed: {message}', [
                'store' => $this->storeName,
                'message' => $failure->getMessage(),
                'exception' => $failure,
            ]);

            // Keep app exception messages in logs only, since they may contain configuration values.
            return JsonResponses::error(500, 'ERR_CALLBACK_FAILED', 'Callback failed');
        }

        return JsonResponses::empty();
    }

    /**
     * Whether the path is `/configuration/{store}/…` for this store. The store segment may arrive percent-encoded.
     */
    private function owns(string $path): bool
    {
        if (!str_starts_with($path, self::PREFIX)) {
            return false;
        }

        $rest = substr($path, strlen(self::PREFIX));
        $slash = strpos($rest, '/');

        return $slash !== false && rawurldecode(substr($rest, 0, $slash)) === $this->storeName;
    }
}
