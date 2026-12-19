<?php

declare(strict_types=1);

namespace Dapr\AppCallback;

use Closure;
use Dapr\Exceptions\Http\MalformedRequest;
use Dapr\Exceptions\TaskCancelled;
use GuzzleHttp\Psr7\HttpFactory;
use InvalidArgumentException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Throwable;

/**
 * Receives the configuration changes the sidecar POSTs for one store, after
 * {@see \Dapr\Client\Handlers\ConfigurationHandler::register()}, and passes each to `$onUpdate(ConfigurationUpdate)`.
 *
 * It serves `POST /configuration/{store}/` followed by anything: Dapr 1.19 appends the raw key, so a key with `/` adds
 * path segments and a key with `?` or `#` is cut short. The keys are therefore read from the JSON body only. Mount it
 * yourself, as the fallback of the {@see DaprAppHandler} or in a route of your framework; requests for other paths go
 * to `$fallback`, or get `404`. The receiver does no authentication: the host's middleware owns it.
 *
 * Answers: `200` once `$onUpdate` returned, `500` when it threw (Dapr 1.19 logs it and does not redeliver), `400` for
 * a malformed payload and `405` for another method.
 */
final class ConfigurationReceiver implements RequestHandlerInterface
{
    private const string PREFIX = '/configuration/';

    /** @var Closure(ConfigurationUpdate): mixed */
    private readonly Closure $onUpdate;

    private readonly JsonResponses $responses;

    private readonly LoggerInterface $logger;

    /**
     * @param callable(ConfigurationUpdate): mixed $onUpdate
     * @param ?RequestHandlerInterface $fallback serves every other path, for example the receiver of another store
     * @param ?LoggerInterface $logger records a failed `$onUpdate`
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
        $this->logger = $logger ?? new NullLogger();
        $factory = new HttpFactory();
        $this->responses = new JsonResponses($factory, $factory);
    }

    #[\Override]
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $path = $request->getUri()->getPath();
        if (!$this->owns($path)) {
            if ($this->fallback !== null) {
                return $this->fallback->handle($request);
            }

            return $this->responses->error(404, 'ERR_NOT_FOUND', "No route for {$path}");
        }

        if (strtoupper($request->getMethod()) !== 'POST') {
            return $this->responses->error(
                405,
                'ERR_METHOD_NOT_ALLOWED',
                "{$request->getMethod()} is not allowed for {$path}",
                ['Allow' => 'POST'],
            );
        }

        try {
            $update = ConfigurationPayload::update($this->storeName, (string) $request->getBody());
        } catch (MalformedRequest $malformed) {
            return $this->responses->error(400, 'ERR_MALFORMED_REQUEST', $malformed->getMessage());
        }

        try {
            ($this->onUpdate)($update);
        } catch (TaskCancelled $cancelled) {
            // The caller's own decision, not a failure of the callback: it passes through unchanged
            throw $cancelled;
        } catch (Throwable $failure) {
            $this->logger->error('Configuration update of store {store} failed: {message}', [
                'store' => $this->storeName,
                'message' => $failure->getMessage(),
                'exception' => $failure,
            ]);

            // The message stays in the log: it is the app's own and may carry configuration values
            return $this->responses->error(500, 'ERR_CALLBACK_FAILED', 'Callback failed');
        }

        return $this->responses->empty();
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
