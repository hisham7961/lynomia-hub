<?php

namespace App\Models\Connect;

use App\Models\Company;
use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * شيءٌ واحدٌ في حساب: متجر، أو حساب بنك، أو حساب إعلان. لا يُقرأ منه شيءٌ قبل أن يُسنده شخصٌ إلى شركة.
 *
 * @property string $id
 * @property string $company_id
 * @property string $connect_account_id
 * @property string $held_by
 * @property string $kind
 * @property string $source_key
 * @property ?string $live_key
 * @property string $name
 * @property ?string $currency
 * @property string $zone
 * @property ?bool $is_tax_inside
 * @property ?string $module
 * @property ?string $record_id
 * @property string $state
 */
class ConnectSource extends Model
{
    use HasUuid;

    public const FOUND = 'found';

    public const GIVEN = 'given';

    public const ENDED = 'ended';

    /** ما يمكن أن يكونه المصدر */
    public const KINDS = ['store', 'marketplace', 'ad_account', 'web_property', 'payment_account', 'bank_account', 'carrier', 'warehouse', 'project', 'app', 'system', 'table'];

    protected $table = 'connect_sources';

    protected $guarded = ['id'];

    protected $casts = ['is_tax_inside' => 'boolean', 'seen_at' => 'datetime', 'given_at' => 'datetime', 'ended_at' => 'datetime'];

    /** @return BelongsTo<ConnectAccount, $this> */
    public function account(): BelongsTo
    {
        return $this->belongsTo(ConnectAccount::class, 'connect_account_id');
    }

    /** @return BelongsTo<Company, $this> */
    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class, 'company_id');
    }
}
