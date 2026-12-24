<?php

declare(strict_types=1);

namespace Dapr\Tests\Client\Handlers;

use Dapr\Client\DaprClient;
use Dapr\Tests\Mocks\MockTransport;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class BindingHandlerTest extends TestCase
{
    #[TestWith(['', '{"result":"ok"}', ['result' => 'ok']], 'JSON without a label')]
    #[TestWith(['Application/JSON', '42', 42], 'JSON')]
    #[TestWith(['text/plain', '42', '42'], 'text that looks like JSON')]
    #[TestWith(['application/json', 'plain text', 'plain text'], 'text labelled as JSON')]
    #[TestWith(['', '', null], 'nothing')]
    public function testTheAnswerOfABindingIsReadByItsContentType(string $type, string $body, mixed $data): void
    {
        $headers = $type === '' ? ['X-Custom' => 'value'] : ['Content-Type' => $type];
        $answer = DaprClient::over(new MockTransport([new Response(200, $headers, $body)]))->binding->send('files', 'get');

        self::assertSame($data, $answer->data);
        self::assertSame(array_map(static fn(string $value): array => [$value], $headers), $answer->metadata);
    }
}
