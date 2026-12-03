<?php

namespace NickDeKruijk\Leap\Tests\Fixtures;

use NickDeKruijk\Leap\Classes\Attribute;
use NickDeKruijk\Leap\Resource;

/**
 * A plain index over StaticGetModel: no treeview, no relations and no ordering of its
 * own, so nothing turns the model into a query before the rows are fetched.
 */
class StaticGetResource extends Resource
{
    public $model = StaticGetModel::class;

    public function attributes(): array
    {
        return [
            Attribute::make('key')->index(1),
            Attribute::make('value')->index(2)->filterable(),
            Attribute::make('secret'),
        ];
    }
}
