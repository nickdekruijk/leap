<?php

namespace NickDeKruijk\Leap\Tests\Fixtures;

use Illuminate\Database\Eloquent\Model;

/**
 * A model with a column cast to an array, for JsonResource.
 */
class JsonModel extends Model
{
    protected $table = 'json_models';

    protected $guarded = [];

    public $timestamps = false;

    protected function casts(): array
    {
        return [
            'data' => 'array',
        ];
    }
}
