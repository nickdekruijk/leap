<?php

namespace NickDeKruijk\Leap\Tests\Fixtures;

use Illuminate\Database\Eloquent\Model;
use NickDeKruijk\Leap\Classes\Attribute;
use NickDeKruijk\Leap\Resource;

/**
 * A users module that only says which model it is about in getModel(), as Leap's own does.
 */
class TeamResource extends Resource
{
    public function getModel(): Model
    {
        $this->model ??= User::class;

        return parent::getModel();
    }

    public function attributes(): array
    {
        return [
            Attribute::make('name')->index()->required(),
        ];
    }
}
