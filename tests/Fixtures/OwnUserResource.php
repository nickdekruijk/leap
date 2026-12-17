<?php

namespace NickDeKruijk\Leap\Tests\Fixtures;

use NickDeKruijk\Leap\Classes\Attribute;
use NickDeKruijk\Leap\Resource;

/**
 * A project's own users module, written before Leap had one: it extends Resource rather
 * than Leap's User and says nothing about full access.
 */
class OwnUserResource extends Resource
{
    public $model = User::class;

    public function attributes(): array
    {
        return [
            Attribute::make('name')->index()->required(),
        ];
    }
}
