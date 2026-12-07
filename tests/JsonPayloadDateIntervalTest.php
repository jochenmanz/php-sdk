<?php

declare(strict_types=1);

use Dapr\Helpers\Hydrator;
use Dapr\Workflow\Runtime\JsonPayload;
use PHPUnit\Framework\TestCase;

/**
 * Regression for issue #97: a payload carrying a DateInterval must survive JsonPayload::encode() and
 * decode() plus Hydrator, the path an activity input or event payload takes into a typed parameter.
 */
class JsonPayloadDateIntervalTest extends TestCase
{
    public function testPayloadWithDateIntervalRoundTripsThroughJsonPayloadAndHydrator(): void
    {
        $booking = new JsonPayloadDateIntervalBooking('harbour', new \DateInterval('P3DT4H'));

        $encoded = JsonPayload::encode($booking);
        $decoded = JsonPayload::decode($encoded?->getValue());
        $restored = Hydrator::hydrate(JsonPayloadDateIntervalBooking::class, $decoded);

        $this->assertInstanceOf(JsonPayloadDateIntervalBooking::class, $restored);
        $this->assertSame('harbour', $restored->name);
        $this->assertEquals(new \DateInterval('P3DT4H'), $restored->stay);
    }

    public function testIntervalsInArraysAndSignedFractionsEncodeAsDurations(): void
    {
        $negative = new \DateInterval('PT1S');
        $negative->invert = 1;

        $encoded = JsonPayload::encode(['every' => new \DateInterval('PT90M'), 'back' => [$negative]]);

        $this->assertSame('{"every":"P0Y0M0DT0H90M0S","back":["-P0Y0M0DT0H0M1S"]}', $encoded?->getValue());
    }

    public function testValuesWithoutAnIntervalEncodeExactlyAsJsonEncodeWritesThem(): void
    {
        $value = ['when' => new \DateTimeImmutable('2026-01-01T00:00:00+00:00'), 'n' => 1.5, 'text' => 'é/'];

        $this->assertSame(json_encode($value), JsonPayload::encode($value)?->getValue());
    }

    public function testSelfReferentialArrayThrowsJsonException(): void
    {
        $cyclic = [];
        $cyclic['self'] = &$cyclic;

        $this->expectException(\JsonException::class);

        JsonPayload::encode($cyclic);
    }

    public function testBranchingSelfReferentialArrayThrowsJsonException(): void
    {
        $cyclic = [];
        $cyclic['left'] = &$cyclic;
        $cyclic['right'] = &$cyclic;

        $this->expectException(\JsonException::class);

        JsonPayload::encode($cyclic);
    }

    public function testSharedNonCyclicArrayReferenceEncodesNormally(): void
    {
        $shared = ['stay' => new \DateInterval('PT5S')];
        $dag = ['first' => &$shared, 'second' => &$shared];

        $this->assertSame(
            '{"first":{"stay":"P0Y0M0DT0H0M5S"},"second":{"stay":"P0Y0M0DT0H0M5S"}}',
            JsonPayload::encode($dag)?->getValue(),
        );
    }

    public function testJsonSerializablePayloadIsSerializedOnceWithUnchangedOutput(): void
    {
        $payload = new CountingJsonSerializable(['label' => 'probe']);

        $encoded = JsonPayload::encode($payload);

        $this->assertSame(1, $payload->calls);
        $this->assertSame('{"call":1,"label":"probe"}', $encoded?->getValue());
    }

    public function testNestedJsonSerializableInsidePlainObjectIsSerializedOnce(): void
    {
        $inner = new CountingJsonSerializable(['stay' => new \DateInterval('PT10S')]);
        $wrapper = (object) ['inner' => $inner];

        $encoded = JsonPayload::encode($wrapper);

        $this->assertSame(1, $inner->calls);
        $this->assertSame('{"inner":{"call":1,"stay":"P0Y0M0DT0H0M10S"}}', $encoded?->getValue());
    }

    public function testJsonSerializableReturningItselfEncodesPublicPropertiesOnce(): void
    {
        $payload = new SelfReturningJsonSerializable('harbour', new \DateInterval('PT5S'));

        $encoded = JsonPayload::encode($payload);

        $this->assertSame(1, $payload->calls);
        $this->assertSame('{"calls":1,"name":"harbour","stay":"P0Y0M0DT0H0M5S"}', $encoded?->getValue());
    }

    public function testJsonSerializableReturning512NestedArraysEncodesAsNativeJsonEncode(): void
    {
        $deep = 1;
        for ($i = 0; $i < 512; $i++) {
            $deep = [$deep];
        }
        $payload = new class($deep) implements \JsonSerializable {
            public int $calls = 0;

            public function __construct(
                private readonly mixed $value,
            ) {}

            #[\Override]
            public function jsonSerialize(): mixed
            {
                $this->calls++;

                return $this->value;
            }
        };

        $encoded = JsonPayload::encode($payload);

        $this->assertSame(1, $payload->calls);
        $this->assertSame(json_encode($deep, JSON_THROW_ON_ERROR), $encoded?->getValue());
    }

    public function testRelativeDateIntervalThrowsInsteadOfEncodingZeroDuration(): void
    {
        $this->expectException(\JsonException::class);
        $this->expectExceptionMessage('next weekday');

        JsonPayload::encode(\DateInterval::createFromDateString('next weekday'));
    }

    public function testDateStringNegativeIntervalThrowsInsteadOfProducingInvalidDuration(): void
    {
        $this->expectException(\JsonException::class);
        $this->expectExceptionMessage('-2 days');

        JsonPayload::encode(\DateInterval::createFromDateString('-2 days'));
    }

    public function testNegativeComponentDateIntervalNormalizesAndRoundTripsThroughHydrator(): void
    {
        $interval = new \DateInterval('PT0S');
        $interval->d = -2;

        $encoded = JsonPayload::encode($interval);
        $decoded = JsonPayload::decode($encoded?->getValue());
        $restored = Hydrator::hydrate(\DateInterval::class, $decoded);

        $this->assertSame('"-P0Y0M2DT0H0M0S"', $encoded?->getValue());
        $this->assertInstanceOf(\DateInterval::class, $restored);
        $this->assertSame(2, $restored->d);
        $this->assertSame(1, $restored->invert);
    }

    public function testMixedSignDateIntervalThrows(): void
    {
        $interval = new \DateInterval('P1D');
        $interval->h = -2;

        $this->expectException(\JsonException::class);
        $this->expectExceptionMessage('mixed-sign');

        JsonPayload::encode($interval);
    }
}

final class SelfReturningJsonSerializable implements \JsonSerializable
{
    public int $calls = 0;

    public function __construct(
        public readonly string $name,
        public readonly \DateInterval $stay,
    ) {}

    #[\Override]
    public function jsonSerialize(): mixed
    {
        $this->calls++;

        return $this;
    }
}

final class CountingJsonSerializable implements \JsonSerializable
{
    public int $calls = 0;

    /**
     * @param array<string, mixed> $fields
     */
    public function __construct(
        private readonly array $fields,
    ) {}

    /**
     * @return array<string, mixed>
     */
    #[\Override]
    public function jsonSerialize(): array
    {
        $this->calls++;

        return ['call' => $this->calls, ...$this->fields];
    }
}

final class JsonPayloadDateIntervalBooking
{
    public function __construct(
        public readonly string $name,
        public readonly \DateInterval $stay,
    ) {}
}
