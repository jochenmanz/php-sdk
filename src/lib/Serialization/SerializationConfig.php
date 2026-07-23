<?php

declare(strict_types=1);


namespace Dapr\Serialization;

use Dapr\Serialization\Serializers\DateInterval;
use Dapr\Serialization\Serializers\DateTime;
use Dapr\Serialization\Serializers\ISerialize;
use Dapr\State\StateItem;

/**
 * Class SerializationConfig
 * @package Dapr\Serialization
 */
class SerializationConfig
{
    /**
     * SerializationConfig constructor.
     *
     * @param ISerialize[] $serializers
     */
    public function __construct(
        protected array $serializers = [],
    ) {
        if (!isset($this->serializers[\DateInterval::class])) {
            $this->add(\DateInterval::class, new DateInterval());
        }
        if (!isset($this->serializers[\DateTime::class])) {
            $this->add(\DateTime::class, new DateTime());
        }
        if (!isset($this->serializers[StateItem::class])) {
            $this->add(StateItem::class, new Serializers\StateItem());
        }
    }

    public function add(string $type, ISerialize $serializer): void
    {
        $this->serializers[$type] = $serializer;
    }
}
