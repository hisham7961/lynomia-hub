<?php

namespace App\Models;

use App\Casts\EncryptedOrPlain;
use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;

/**
 * الأصل: premier-dash bcbd06372 backend/app/Models/LegalDividendPayment.php
 *
 * ما دُفع لمالكٍ من أرباحٍ وُزّعت بمحضر: مستندُ صرفٍ قائمٌ يُقرأ مبلغُه منه، أو مبلغٌ بعملة المحضر ومرجعُه. يكتبه `Dividends` وحدَه.
 * و`paid_*` من دُفع له كما كان على حصّته يومَها، و`said_*` ما قاله شخصٌ حين لم يُعرف صاحبُها (`Payee`)
 *
 * @property string $id
 * @property string $legal_act_id
 * @property string $holding_id
 * @property ?string $paid_entity_id
 * @property ?string $paid_identifier
 * @property ?string $said_holding_id
 * @property ?string $said_by
 * @property ?\Illuminate\Support\Carbon $said_at
 * @property ?string $said_reason
 * @property ?string $fin_document_id
 * @property ?string $live_key
 * @property ?string $amount
 * @property ?\Illuminate\Support\Carbon $paid_on
 * @property ?string $reference
 * @property ?string $created_by
 */
class LegalDividendPayment extends Model
{
    use HasUuid;

    protected $table = 'legal_dividend_payments';

    protected $guarded = ['id'];

    protected $casts = ['amount' => 'decimal:3', 'paid_on' => 'date', 'removed_at' => 'datetime', 'said_at' => 'datetime', 'paid_identifier' => EncryptedOrPlain::class];

    /** رقمُ هويّته يومَ دُفعت، أو فراغٌ لما لا يُقرأ بمفتاح التطبيق القائم */
    public function numbered(): ?string
    {
        return EncryptedOrPlain::locked($this->paid_identifier) ? null : $this->paid_identifier;
    }

    public function scopeLive($q)
    {
        return $q->whereNull('removed_at');
    }
}
