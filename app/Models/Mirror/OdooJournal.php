<?php

namespace App\Models\Mirror;

use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;

/** دفترُ يوميّة. القراءةُ للشاشات والأرقام عبر `App\Support\Sources\MirrorScope` حصراً. */
class OdooJournal extends Model
{
    use HasUuid;

    protected $table = 'odoo_journals';

    protected $guarded = ['id'];
}
