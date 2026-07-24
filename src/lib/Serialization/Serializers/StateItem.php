<?php

declare(strict_types=1);


namespace Dapr\Serialization\Serializers;

use Dapr\Serialization\ISerializer;

/**
 * Class StateItem
 * @package Dapr\Serialization\Serializers
 */
class StateItem implements ISerialize
{
    #[\Override]
    public function serialize(mixed $value, ISerializer $serializer): mixed
    {
        if ($value instanceof \Dapr\State\StateItem) {
            $item = [
                'key' => $value->key,
                'value' => $serializer->asArray($value->value),
            ];
            if (isset($value->etag)) {
                $item['etag'] = $value->etag;
                $item['options'] = [
                    'consistency' => $value->consistency->getConsistency(),
                    'concurrency' => $value->consistency->getConcurrency(),
                ];
            }
            if ($value->metadata !== []) {
                $item['metadata'] = $value->metadata;
            }

            return $item;
        }

        return $value;
    }
}
