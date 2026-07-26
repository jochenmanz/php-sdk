<?php

declare(strict_types=1);

namespace Dapr\Client;

use Dapr\Deserialization\IDeserializer;
use Dapr\Serialization\ISerializer;
use GuzzleHttp\Client;
use Psr\Log\LoggerInterface;

/**
 * Class DaprHttpClient
 * @package Dapr\Client
 */
class DaprHttpClient extends DaprClient
{
    use HttpStateTrait;
    use HttpSecretsTrait;
    use HttpInvokeTrait;
    use HttpPubSubTrait;
    use HttpBindingTrait;
    use HttpActorTrait;
    use HttpTokenTrait;
    use HttpWorkflowTrait;

    protected Client $httpClient;
    private bool $shutdownRegistered = false;

    public function __construct(
        private string $baseHttpUri,
        IDeserializer $deserializer,
        ISerializer $serializer,
        LoggerInterface $logger,
        private readonly null|ReentrancyTokenContext $tokenContext = null,
    ) {
        parent::__construct($deserializer, $serializer, $logger);
        $this->deserializer = $deserializer;
        $this->serializer = $serializer;
        if (str_ends_with($this->baseHttpUri, '/')) {
            $this->baseHttpUri = rtrim($this->baseHttpUri, '/');
        }
        $options = [
            'base_uri' => $this->baseHttpUri,
            'allow_redirects' => false,
            'headers' => [
                'User-Agent' => 'DaprPHPSDK/v1.2',
                'Accept' => 'application/json',
                'Content-Type' => 'application/json',
            ],
        ];

        if ($this->getDaprToken() !== null) {
            $options['headers']['dapr-api-token'] = $this->getDaprToken();
        }

        if ($this->tokenContext !== null && $this->tokenContext->hasToken()) {
            $options['headers']['Dapr-Reentrancy-Id'] = $this->tokenContext->getToken();
        }

        $this->httpClient = new Client($options);
    }

    #[\Override]
    public function isDaprHealthy(): bool
    {
        try {
            $result = $this->httpClient->get('/v1.0/healthz');
            if (204 === $result->getStatusCode()) {
                return true;
            }
            return false;
        } catch (\Throwable) {
            return false;
        }
    }

    #[\Override]
    public function getMetadata(): MetadataResponse|null
    {
        try {
            $result = $this->httpClient->get('/v1.0/metadata');
            return $this->deserializer->fromJson(MetadataResponse::class, $result->getBody()->getContents());
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * @deprecated Use createShutdownHandler() and register lifecycle behavior in the host.
     */
    #[\Override]
    #[\Deprecated]
    // @mago-expect lint:no-boolean-flag-parameter — deprecated method
    public function shutdown(bool $afterRequest = true): void
    {
        $shutdown = $this->createShutdownHandler();

        if ($afterRequest) {
            // @mago-expect lint:no-error-control-operator — intentional deprecation trigger
            @trigger_error(
                'DaprHttpClient::shutdown(afterRequest: true) is deprecated. '
                . 'Use createShutdownHandler() and register lifecycle behavior in the host.',
                E_USER_DEPRECATED,
            );

            if ($this->shutdownRegistered) {
                return;
            }

            register_shutdown_function($shutdown);
            $this->shutdownRegistered = true;
            return;
        }

        $shutdown();
    }

    /**
     * Build a host-callable shutdown handler.
     *
     * Prefer using this from host/bootstrap code for explicit lifecycle ownership.
     */
    #[\Override]
    public function createShutdownHandler(): callable
    {
        $httpClient = $this->httpClient;

        return static fn(): \Psr\Http\Message\ResponseInterface => $httpClient->post('/v1.0/shutdown');
    }

    protected function getHttpClient(): Client
    {
        return $this->httpClient;
    }
}
