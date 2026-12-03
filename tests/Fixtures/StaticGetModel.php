<?php

namespace NickDeKruijk\Leap\Tests\Fixtures;

use Illuminate\Database\Eloquent\Model;

/**
 * A model with a static get($key) of its own, the way the Setting model of
 * nickdekruijk/settings reads a setting by key. PHP lets $model->get([...]) reach it,
 * so Eloquent's own get() on a query is never asked.
 */
class StaticGetModel extends Model
{
    protected $table = 'static_get';

    protected $guarded = [];

    public $timestamps = false;

    public static function get($key, $default = null)
    {
        return 'setting_'.$key;
    }
}
