<?php

declare(strict_types=1);

require_once __DIR__ . '/../../vendor/autoload.php';

use Dapr\Client\DaprGrpcClient;
use Dapr\Client\Grpc\GrpcConnection;
use Dapr\Client\SidecarConfig;
use Dapr\Exceptions\GrpcException;
use Dapr\Proto\Runtime\V1\DeleteStateRequest;
use Dapr\Proto\Runtime\V1\GetMetadataRequest;
use Dapr\Proto\Runtime\V1\GetSecretRequest;
use PHPUnit\Framework\TestCase;

final class GrpcClientIntegrationTest extends TestCase
{
    public function testStateAndPublishUseTheRealRuntimeProtocol(): void
    {
        $client = DaprGrpcClient::fromEnvironment(timeout: 5.0);
        $key = 'php-grpc-' . bin2hex(random_bytes(8));
        try {
            $client->storeState('statestore', $key, '{"protocol":"grpc","value":42}');
            $state = $client->loadStateAsync('statestore', $key)->wait();
            self::assertSame('{"protocol":"grpc","value":42}', $state->getData());
            self::assertNotSame('', $state->getEtag());
            $client->publish('pubsub', 'php-grpc-smoke', "\x00\xff", 'application/octet-stream');
            self::assertNotSame('', $client->getMetadata(new GetMetadataRequest())->getId());
        } finally {
            $client->deleteState(new DeleteStateRequest(['store_name' => 'statestore', 'key' => $key]));
        }
        self::assertSame('', $client->loadState('statestore', $key)->getData());
    }

    public function testSidecarErrorsAreSdkExceptionsWithGrpcStatus(): void
    {
        $client = DaprGrpcClient::fromEnvironment(timeout: 5.0);
        try {
            $client->getSecret(new GetSecretRequest(['store_name' => 'missing-php-grpc-store', 'key' => 'key']));
            self::fail('The absent secret store must fail.');
        } catch (GrpcException $error) {
            self::assertNotSame(0, $error->grpcStatus);
            self::assertStringContainsString('secret store', $error->details);
            self::assertNull($error->getStatusCode());
        }
    }

    public function testUnreachableSidecarRespectsTheDeadline(): void
    {
        $client = new DaprGrpcClient(new GrpcConnection(new SidecarConfig(grpcPort: '1'), timeout: 0.1));
        $start = microtime(true);
        try {
            $client->getMetadata(new GetMetadataRequest());
            self::fail('An unreachable sidecar must fail.');
        } catch (GrpcException $error) {
            self::assertContains($error->grpcStatus, [4, 14]);
            self::assertLessThan(2.0, microtime(true) - $start);
        }
    }

    public function testNativeTokenAuthentication(): void
    {
        $endpoint = getenv('DAPR_TEST_AUTH_GRPC_ENDPOINT');
        $token = getenv('DAPR_TEST_AUTH_TOKEN');
        if ($endpoint === false || $token === false) {
            self::markTestSkipped(
                'Set DAPR_TEST_AUTH_GRPC_ENDPOINT and DAPR_TEST_AUTH_TOKEN to a token-protected sidecar.',
            );
        }
        $parts = parse_url(str_contains($endpoint, '://') ? $endpoint : 'http://' . $endpoint);
        self::assertIsArray($parts);
        $config = new SidecarConfig(
            grpcHost: $parts['host'],
            grpcPort: (string) $parts['port'],
            grpcTls: ($parts['scheme'] ?? '') === 'https',
            apiToken: $token,
        );
        $client = new DaprGrpcClient(new GrpcConnection($config, timeout: 2.0));
        // Application metadata cannot replace the configured authentication token, irrespective of case.
        self::assertNotSame('', $client->getMetadata(new GetMetadataRequest(), ['Dapr-Api-Token' => [
            'wrong',
        ]])->getId());
        $badClient = new DaprGrpcClient(
            new GrpcConnection(
                new SidecarConfig(
                    grpcHost: $config->grpcHost,
                    grpcPort: $config->grpcPort,
                    grpcTls: $config->grpcTls,
                    apiToken: 'incorrect-test-token',
                ),
                timeout: 2.0,
            ),
        );
        try {
            $badClient->getMetadata(new GetMetadataRequest());
            self::fail('An invalid token must fail authentication.');
        } catch (GrpcException $error) {
            self::assertContains($error->grpcStatus, [7, 16]);
        }
    }
}
