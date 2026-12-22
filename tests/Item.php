<?php

namespace Fazzinipierluigi\LaraccoonDatasource\Tests;

use Illuminate\Database\Eloquent\Model;

class Item extends Model
{
    protected $table = 'items';
    public $timestamps = false;
    protected $casts = ['active' => 'boolean'];
}
