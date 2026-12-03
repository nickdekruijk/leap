<?php

namespace NickDeKruijk\Leap\Tests\Fixtures;

use NickDeKruijk\Leap\Classes\Attribute;
use NickDeKruijk\Leap\Classes\Section;
use NickDeKruijk\Leap\Resource;

class ChoiceResource extends Resource
{
    public $model = ChoiceModel::class;

    public function attributes(): array
    {
        return [
            Attribute::make('title')->index(1),
            Attribute::make('view')->select()->values(['page' => 'Page', 'home' => 'Home']),
            Attribute::make('author_id')->foreign(FilterAuthor::class, index: 'name'),
            Attribute::make('parent')->tree($this),
            Attribute::make('sections')->sections(
                Section::make('text')->attributes(Attribute::make('body')),
                Section::make('plain')->withoutView()->attributes(Attribute::make('body')),
            ),
            Attribute::make('sort')->sortable(),
        ];
    }
}
