<?php

namespace App\Models;

use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;

/** ما جرى لمستلمٍ في دورٍ واحد: صفٌّ واحدٌ لا يُكرَّر */
class ReportDelivery extends Model
{
    use HasUuid;

    protected $guarded = ['id'];
}
