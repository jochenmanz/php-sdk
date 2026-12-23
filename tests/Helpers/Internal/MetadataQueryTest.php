<?php

declare(strict_types=1);

namespace Dapr\Tests\Helpers\Internal;

use Dapr\Helpers\Internal\MetadataQuery;
use PHPUnit\Framework\TestCase;

class MetadataQueryTest extends TestCase
{
    public function testEmptyMetadataAddsNoParameters(): void
    {
        $this->assertSame([], MetadataQuery::from([]));
    }

    public function testEachEntryBecomesAMetadataParameterInOrder(): void
    {
        $this->assertSame(
            ['metadata.ttlInSeconds' => '30', 'metadata.0' => 'true'],
            MetadataQuery::from(['ttlInSeconds' => '30', 0 => true]),
        );
    }
}
