<?php

namespace NickDeKruijk\Leap\Tests\Fixtures;

use Illuminate\Support\Collection;
use NickDeKruijk\Leap\Classes\Attribute;

/**
 * A module that shows a column in its index by overriding indexAttributes(), without
 * ->index() on the attribute: the index view and its headers read indexAttributes().
 */
class ExtraIndexColumnResource extends StaticGetResource
{
    public function indexAttributes(): Collection
    {
        return parent::indexAttributes()->push(Attribute::make('secret')->index(3)->filterable());
    }
}
