<?php

namespace NickDeKruijk\Leap\Tests\Fixtures;

use NickDeKruijk\Leap\Classes\Attribute;
use NickDeKruijk\Leap\Resource;

/**
 * One of each field that opens the filemanager: media, a file, and rich text.
 */
class FileFieldsResource extends Resource
{
    public $model = MediaModel::class;

    public function attributes(): array
    {
        return [
            Attribute::make('id')->indexOnly(),
            Attribute::make('title')->index(1),
            Attribute::make('photo')->media(),
            Attribute::make('attachment')->file(),
            Attribute::make('body')->richtext(),
        ];
    }
}
