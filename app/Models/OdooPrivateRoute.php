<?php

namespace App\Models;

use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * إذنُ المالك لاتصال أودو واحدٍ أن يبلغ وجهةً واحدةً داخل شبكةٍ خاصة: مضيفٌ ومنفذٌ والعناوينُ التي أدّى إليها
 * الاسمُ حين أُذن. صفٌّ واحدٌ لكلِّ اتصال، و`allowed_at` الفارغُ طلبٌ لم يُؤذن به بعد.
 *
 * والحُكمُ كلُّه في {@see \App\Support\Sources\Odoo\PrivateRoute}؛ وهذا صفُّه فقط.
 *
 * @property string $id
 * @property string $connection_id معرّفُ الاتصال، أو default لاتصال الإعدادات
 * @property string $scheme
 * @property string $host
 * @property int $port
 * @property string $addresses بفواصل
 * @property ?string $certificate
 * @property ?string $fingerprint
 * @property ?string $reason
 * @property ?string $allowed_by
 * @property ?\Illuminate\Support\Carbon $allowed_at
 */
class OdooPrivateRoute extends Model
{
    use HasUuid;

    protected $table = 'odoo_private_routes';

    protected $guarded = ['id'];

    protected $casts = ['port' => 'integer', 'allowed_at' => 'datetime'];

    /** @return BelongsTo<User, $this> */
    public function allower(): BelongsTo
    {
        return $this->belongsTo(User::class, 'allowed_by');
    }

    /** @return list<string> */
    public function addressList(): array
    {
        return array_values(array_filter(explode(',', (string) $this->addresses)));
    }

    public function origin(): string
    {
        return $this->scheme . '://' . $this->host . ':' . $this->port;
    }
}
