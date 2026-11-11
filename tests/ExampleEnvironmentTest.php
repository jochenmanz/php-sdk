<?php

declare(strict_types=1);

require_once __DIR__ . '/DaprTests.php';

use Dapr\AppCallback\DaprAppBuilder;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\ServerRequest;

class ExampleEnvironmentTest extends DaprTests
{
    public function testDevcontainerInstallsRequiredMbstring(): void
    {
        $dockerfile = file_get_contents(__DIR__ . '/../.devcontainer/Dockerfile');
        self::assertMatchesRegularExpression('/RUN install-php-extensions[^\n]*\bmbstring\b/', $dockerfile);
    }

    public function testIntegrationRunnerUsesContainerPort(): void
    {
        $makefile = file_get_contents(__DIR__ . '/../Makefile');
        self::assertStringContainsString('-e DAPR_TEST_BASE_URL=http://localhost:80', $makefile);
        $fixture = file_get_contents(__DIR__ . '/integration/IntegrationTestCase.php');
        self::assertStringContainsString("getenv('DAPR_TEST_BASE_URL')", $fixture);
    }

    public function testIntegrationStateUsesConfiguredComponent(): void
    {
        $fixture = file_get_contents(__DIR__ . '/integration/app.php');
        self::assertStringNotContainsString("'store'", $fixture);
        self::assertStringContainsString("#[StateStore('statestore'", $fixture);
    }

    public function testFrameworklessHandlerPreservesSuppressedErrors(): void
    {
        $script = '$_SERVER["REQUEST_METHOD"] = "GET"; $_SERVER["REQUEST_URI"] = "/";'
            . 'require ' . var_export(__DIR__ . '/../examples/frameworkless/index.php', true) . ';'
            . '@trigger_error("suppressed", E_USER_WARNING); echo "suppression-preserved";';
        exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($script) . ' 2>&1', $output, $status);
        self::assertSame(0, $status, implode("\n", $output));
        self::assertStringContainsString('suppression-preserved', implode("\n", $output));
    }

    public function testSubscriberServesSubscriptionDiscovery(): void
    {
        $script = '$_SERVER["REQUEST_METHOD"] = "GET"; $_SERVER["REQUEST_URI"] = "/dapr/subscribe";'
            . 'require ' . var_export(__DIR__ . '/../examples/pubsub/subscriber.php', true) . ';';
        exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($script) . ' 2>&1', $output, $status);
        self::assertSame(0, $status, implode("\n", $output));
        self::assertSame([
            ['pubsubname' => 'orderpubsub', 'topic' => 'orders', 'route' => '/orders'],
        ], json_decode(implode("\n", $output), true, flags: JSON_THROW_ON_ERROR));
    }

    public function testSecretClientInvokesSecretsService(): void
    {
        $stack = $this->getHttpClientStack([new Response(body: '{"simple_secret":"value"}')]);
        $sidecar = $stack->client;
        $builder = new DaprAppBuilder();
        require __DIR__ . '/../examples/secrets/services/client/index.php';
        $app = $builder->build();

        $response = $app->handle(new ServerRequest('GET', '/run'));
        self::assertSame(200, $response->getStatusCode());
        self::assertJsonStringEqualsJsonString('{"simple_secret":"value"}', (string) $response->getBody());
        $request = $this->getLastRequest($stack);
        $this->assertRequestMethod('GET', $request);
        $this->assertRequestUri('/v1.0/invoke/secrets/method/list-secrets', $request);

        self::assertSame(404, $app->handle(new ServerRequest('GET', '/other'))->getStatusCode());
    }

    public function testSecretsServiceListsSecretsFromTheSidecar(): void
    {
        $stack = $this->getHttpClientStack([
            new Response(body: '{"simple-secret":"one"}'),
            new Response(body: '{"some-secret.nested":"two"}'),
        ]);
        $sidecar = $stack->client;
        $builder = new DaprAppBuilder();
        require __DIR__ . '/../examples/secrets/services/secrets/index.php';
        $app = $builder->build();

        // the service logs through error_log(); keep that out of the test output
        $previousLog = ini_set('error_log', '/dev/null');
        try {
            $response = $app->handle(new ServerRequest('GET', '/list-secrets'));
        } finally {
            ini_set('error_log', $previousLog === false ? '' : $previousLog);
        }

        self::assertSame(200, $response->getStatusCode());
        self::assertJsonStringEqualsJsonString(
            '{"simple_secret":"one","nested_secret":"two"}',
            (string) $response->getBody(),
        );
        $this->assertRequestUri('/v1.0/secrets/file-secrets/simple-secret', $this->getLastRequest($stack));
        self::assertSame(404, $app->handle(new ServerRequest('GET', '/other'))->getStatusCode());
    }

    public function testActorClientServiceProxiesCounterCalls(): void
    {
        $stack = $this->getHttpClientStack([new Response(body: '1')]);
        $sidecar = $stack->client;
        $builder = new DaprAppBuilder();
        require __DIR__ . '/../examples/actor/services/client/index.php';
        $app = $builder->build();

        $links = $app->handle(new ServerRequest('GET', '/'));
        self::assertSame(200, $links->getStatusCode());
        self::assertArrayHasKey('links', json_decode((string) $links->getBody(), true, flags: JSON_THROW_ON_ERROR));

        $response = $app->handle(new ServerRequest('GET', '/method/hello%20world/increment_and_get'));
        self::assertSame(200, $response->getStatusCode());
        self::assertSame('1', (string) $response->getBody());
        $request = $this->getLastRequest($stack);
        $this->assertRequestMethod('POST', $request);
        $this->assertRequestUri('/v1.0/actors/Counter/hello%20world/method/increment_and_get', $request);

        self::assertSame(404, $app->handle(new ServerRequest('GET', '/method/x/no_such_method'))->getStatusCode());
    }

    public function testExampleEntrypointsRunOnTheLibraryHandler(): void
    {
        foreach (['actor/index.php', 'secrets/index.php', 'pubsub/subscriber.php'] as $entrypoint) {
            $source = file_get_contents(__DIR__ . '/../examples/' . $entrypoint);
            self::assertStringContainsString('DaprAppBuilder', $source, $entrypoint);
            self::assertStringContainsString('Dapr\AppCallback\SapiEmitter', $source, $entrypoint);
            self::assertStringNotContainsString('Examples', $source, $entrypoint);
        }
    }

    public function testPubSubBuildAndRunPaths(): void
    {
        $compose = file_get_contents(__DIR__ . '/../examples/pubsub/docker-compose.yml');
        self::assertSame(2, substr_count($compose, 'context: ../..'));
        self::assertStringContainsString('["php", "examples/pubsub/publisher.php"]', $compose);
        self::assertStringContainsString('["php", "-S", "0.0.0.0:5002", "examples/pubsub/subscriber.php"]', $compose);
        self::assertStringContainsString('network_mode: service:publisher', $compose);
        self::assertStringContainsString('network_mode: service:subscriber', $compose);
        $component = file_get_contents(__DIR__ . '/../examples/pubsub/components/pubsub.yaml');
        self::assertStringContainsString('type: pubsub.redis', $component);
        self::assertStringContainsString('value: redis:6379', $component);
        $dockerfile = file_get_contents(__DIR__ . '/../examples/pubsub/Dockerfile');
        self::assertMatchesRegularExpression('/RUN install-php-extensions[^\n]*\bcurl\b[^\n]*\bmbstring\b/', $dockerfile);
        self::assertStringContainsString('COPY examples ./examples', $dockerfile);
        self::assertStringContainsString('COPY src ./src', $dockerfile);
    }

    public function testFrameworklessHandlerStillReportsUnsuppressedErrors(): void
    {
        $script = '$_SERVER["REQUEST_METHOD"] = "GET"; $_SERVER["REQUEST_URI"] = "/";'
            . 'ob_start(); require ' . var_export(__DIR__ . '/../examples/frameworkless/index.php', true) . ';'
            . 'ob_clean(); trigger_error("visible-warning", E_USER_WARNING); echo "unreachable";';
        exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($script) . ' 2>&1', $output, $status);
        self::assertSame(0, $status, implode("\n", $output));
        self::assertStringContainsString('visible-warning', implode("\n", $output));
        self::assertStringNotContainsString('unreachable', implode("\n", $output));
    }
}
