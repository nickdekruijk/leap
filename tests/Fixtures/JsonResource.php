<?php

namespace NickDeKruijk\Leap\Tests\Fixtures;

use NickDeKruijk\Leap\Classes\Attribute;
use NickDeKruijk\Leap\Resource;

/**
 * A resource that shows a submitted form, the way a site lists its applications.
 */
class JsonResource extends Resource
{
    public $slug = 'submissions';

    public $icon = 'far-eye';

    public $model = JsonModel::class;

    public function attributes(): array
    {
        return [
            Attribute::make('notes')->index(1),
            Attribute::make('data')->json(),
        ];
    }
}
