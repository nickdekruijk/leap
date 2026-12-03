<?php

namespace NickDeKruijk\Leap\Tests\Fixtures;

use NickDeKruijk\Leap\Classes\Attribute;
use NickDeKruijk\Leap\Resource;

/**
 * An import that gives every imported row the same tags, chosen on the import screen.
 */
class PivotImportResource extends Resource
{
    public $model = FilterModel::class;

    /**
     * @var array<string, array<int, string>>
     */
    public array $allowImport = [
        'columns' => ['title'],
        'attributes' => ['tags'],
    ];

    public function attributes(): array
    {
        return [
            Attribute::make('title')->index(1),
            Attribute::make('tags')->pivot(FilterTag::class, index: 'name'),
        ];
    }
}
