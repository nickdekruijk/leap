<?php

namespace NickDeKruijk\Leap\Tests\Fixtures;

use NickDeKruijk\Leap\Classes\Attribute;
use NickDeKruijk\Leap\Resource;

/**
 * TreeSlugModel the way a page tree declares it: the parent is a treeview, which the
 * form does not write, so the slug has to be checked against the stored parent.
 */
class TreeParentSlugResource extends Resource
{
    public $model = TreeSlugModel::class;

    public function attributes(): array
    {
        return [
            Attribute::make('title')->index(1)->translatable(),
            Attribute::make('slug')->unique()->slugFrom('title'),
            Attribute::make('parent')->tree($this),
        ];
    }
}
