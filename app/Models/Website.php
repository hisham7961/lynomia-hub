<?php

namespace App\Models;

use App\Support\Assets\SiteHosts;
use App\Traits\Auditable;
use App\Traits\HasUuid;
use App\Traits\HasVersions;
use App\Traits\Searchable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\UniqueConstraintViolationException;

/** المواقع */
class Website extends Model
{
    use HasFactory, HasUuid, SoftDeletes, HasVersions, Searchable;
    use Auditable { auditRedact as private withoutSecrets; }

    protected $table = 'websites';
    public const MODULE = 'websites';
    public const DISPLAY = 'name';

    protected $guarded = ['id', 'version', 'created_by'];

    protected $casts = [
        'cloudflare' => 'boolean',
        'last_up' => 'date',
        'custom' => 'array',
        'meta' => 'array',
        'archived' => 'boolean',
    ];

    /** يحسبهما النظامُ من الرابط: لا يدخلان التدقيقَ ولا النسخ */
    private const DERIVED = ['site_host' => 1, 'host_key' => 1];

    /** **لا موقعان لنطاقٍ واحد** (`SiteHosts`)، ومن كلِّ باب: النموذج والاستيراد والـAPI واستعادةُ نسخة */
    protected static function booted(): void
    {
        static::saving(function (self $w) {
            SiteHosts::keep($w);
        });
    }

    /** نموذجان معاً لنطاقٍ واحد: يردّ الفهرسُ الفريدُ الثاني، فتُقال له رسالةُ الحقل لا خطأُ القاعدة */
    public function save(array $options = []): bool
    {
        try {
            return parent::save($options);
        } catch (UniqueConstraintViolationException $e) {
            $site = (string) $this->getAttribute('host_key');
            if ($site === '' || ! str_contains((string) $e->getPrevious()?->getMessage(), 'host_key')) throw $e;
            if (auth()->check()) throw SiteHosts::taken($site);

            return parent::save($options);   // يراه الفحصُ الآن فيُكتب بلا مفتاحٍ ويُعرض مكرَّراً
        }
    }

    public function auditRedact(array $data): array
    {
        return $this->withoutSecrets(array_diff_key($data, self::DERIVED));
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(\App\Models\Project::class, 'project_id');
    }

    public function dev(): BelongsTo
    {
        return $this->belongsTo(\App\Models\User::class, 'dev_id');
    }
}
