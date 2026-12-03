<?php

namespace NickDeKruijk\Leap\Tests\Fixtures;

use Illuminate\Database\Eloquent\Model;

/**
 * A page-like model with every kind of choice the editor offers: a select of views, a
 * foreign author, a treeview parent and sections.
 */
class ChoiceModel extends Model
{
    protected $table = 'choice_models';

    protected $guarded = [];

    public $timestamps = false;

    protected $casts = [
        'sections' => 'array',
    ];
}
