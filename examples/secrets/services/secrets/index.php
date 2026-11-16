<?php

use Dapr\Client\Handlers\SecretsHandler;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

// The service's own routes: everything the Dapr handler does not own lands here.
$builder->fallback(new class(new SecretsHandler(new \Dapr\Client\Transport\GuzzleTransport($sidecar))) implements RequestHandlerInterface {
	public function __construct(private readonly SecretsHandler $handler) {}

	public function handle(ServerRequestInterface $request): ResponseInterface
	{
		if ($request->getMethod() !== 'GET' || $request->getUri()->getPath() !== '/list-secrets') {
			return $this->json(404, ['errorCode' => 'ERR_NOT_FOUND', 'message' => 'No such route']);
		}

		error_log('Fetching Secrets.');
		try {
			$file_secrets = [
				'simple-secret' => $this->handler->get('file-secrets', 'simple-secret')['simple-secret'],
				'nested-secret' => $this->handler->get('file-secrets', 'some-secret.nested')['some-secret.nested'],
			];
		} catch (\Dapr\Exceptions\DaprException) {
			$k8s_secrets = [
				'simple-secret' => $this->handler->get('kubernetes', 'simple-secret')['data'],
				'nested-secret' => $this->handler->get('kubernetes', 'some-secret')['nested'],
			];
		}
		$secrets = $file_secrets ?? $k8s_secrets ?? [];

		return $this->json(200, [
			'simple_secret' => $secrets['simple-secret'] ?? null,
			'nested_secret' => $secrets['nested-secret'] ?? null,
		]);
	}

	private function json(int $status, mixed $body): ResponseInterface
	{
		return new Response($status, ['Content-Type' => 'application/json'], json_encode($body, JSON_THROW_ON_ERROR));
	}
});
