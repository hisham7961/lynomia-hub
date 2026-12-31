<?php

namespace App\Models\Fabric;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * قرارٌ واحد: الروابطُ التي أنهاها والتي بدأها، فيُرجَع عنه. بلا `made_by` = قاعدةٌ جمعت اثنين كانا قائمين.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Models/FabricEntityChange.php
 *
 * @property int $id
 * @property string $company_id
 * @property string $kind
 * @property int $fabric_entity_id
 * @property ?int $other_entity_id
 * @property string $act
 * @property list<int> $ended
 * @property list<int> $begun
 * @property string $why
 * @property ?string $made_by
 * @property string $made_at
 * @property ?int $undone_by_id
 */
class FabricEntityChange extends Model
{
    public const LINK = 'link';

    public const REJECT = 'reject';

    public const JOIN = 'join';

    public const SPLIT = 'split';

    public const UNDO = 'undo';

    public $timestamps = false;

    protected $table = 'fabric_entity_changes';

    protected $guarded = ['*'];

    protected $casts = ['fabric_entity_id' => 'integer', 'other_entity_id' => 'integer', 'ended' => 'array', 'begun' => 'array', 'undone_by_id' => 'integer'];

    /** @return BelongsTo<User, $this> */
    public function madeBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'made_by');
    }
}
