<?php

namespace NickDeKruijk\Leap\Tests\Fixtures;

use NickDeKruijk\Leap\Classes\Attribute;
use NickDeKruijk\Leap\Resource;

/**
 * A resource with a unique field, whose rule carries the {table} and {id} placeholders
 * the editor fills in.
 */
class UniqueTitleResource extends Resource
{
    public $model = TreeIndexModel::class;

    public function attributes(): array
    {
        return [
            Attribute::make('title')->index(1)->unique(),
            Attribute::make('sort')->type('number'),
        ];
    }
}
