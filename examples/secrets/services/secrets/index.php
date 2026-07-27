<?php

use Dapr\Client\Handlers\SecretsHandler;
use Psr\Log\LoggerInterface;

$app->get(
	'/list-secrets',
	function (LoggerInterface $logger, SecretsHandler $handler) {
		$logger->critical('Fetching Secrets.');
		try {
			$file_secrets = [
				'simple-secret' => $handler->getSecret('file-secrets', 'simple-secret')['simple-secret'],
				'nested-secret' => $handler->getSecret('file-secrets', 'some-secret.nested')['some-secret.nested'],
			];
		} catch (\Dapr\exceptions\DaprException) {
			$k8s_secrets = [
				'simple-secret' => $handler->getSecret('kubernetes', 'simple-secret')['data'],
				'nested-secret' => $handler->getSecret('kubernetes', 'some-secret')['nested'],
			];
		}
		$secrets = $file_secrets ?? $k8s_secrets ?? [];
		
		return [
			'simple_secret' => $secrets['simple-secret'] ?? null,
			'nested_secret' => $secrets['nested-secret'] ?? null,
		];
	}
);
