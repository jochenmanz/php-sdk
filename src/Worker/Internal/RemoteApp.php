<?php

declare(strict_types=1);

namespace Dapr\Worker\Internal;

use Dapr\Client\Transport\GuzzleTransport;
use Dapr\Concurrency\Await;
use Dapr\Exceptions\DaprException;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Forwards callbacks to the app's web server, as the sidecar does.
 *
 * @internal
 */
final readonly class RemoteApp implements RequestHandlerInterface
{
    private GuzzleTransport $app;

    public function __construct(string $url, float $timeout)
    {
        $this->app = AppTransport::to($url, $timeout, 'application/cloudevents+json');
    }

    /**
     * @throws DaprException when the app does not respond
     */
    #[\Override]
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        try {
            return Await::on($this->app->request($request->getMethod(), $request->getUri()->getPath(), [
                'body' => (string) $request->getBody(),
                'headers' => array_diff_key($request->getHeaders(), ['Host' => true]),
            ]), $this->app);
        } catch (DaprException $failure) {
            $status = $failure->getStatusCode();

            return (
                $status === null
                    ? throw new DaprException("The app did not respond: {$failure->getMessage()}", previous: $failure)
                    : new Response($status, [], $failure->getResponseBody() ?? '')
            );
        }
    }
}
