<?php

namespace NickDeKruijk\Leap\Tests\Fixtures;

/**
 * The tree index resource, counting how often its attributes() is built. A site that
 * fills a select from the database in attributes() runs that query as often.
 */
class CountingAttributesResource extends TreeIndexResource
{
    public static int $calls = 0;

    public function attributes(): array
    {
        static::$calls++;

        return parent::attributes();
    }
}
