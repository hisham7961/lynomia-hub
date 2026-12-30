<?php

namespace App\Models;

use App\Support\Sources\Odoo\ConnectionData;
use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * اتصالُ أودو — خادمٌ وقاعدةٌ ومستخدمُ قراءةٍ ومفتاح.
 *
 * ليس وحدةً في سجل `config/hub.php` بل جدولٌ إداريّ بمتحكّمٍ للمالك
 * (سابقة Webhook): لا يخضع للتنطيق العام ولا يظهر في القوائم، والتدقيق
 * يُكتب صراحةً بـ`hub_audit()` في المتحكم كما تفعل شاشة الإعدادات.
 *
 * وصفٌّ واحدٌ قد يمثّل **الاتصالَ الافتراضيّ** (`adopted_from = settings`): له كي تُنسب إليه المرآةُ وتفاصيلُه.
 * بياناتُ دخوله تبقى في الإعدادات وتُقرأ منها وقتَ النداء، ومفتاحُه لا يُنسخ إلى هنا.
 *
 * والأعمدةُ من `protocol` فما بعدُ أُضيفت لاحقاً، وقراءتُها قبل الهجرة تعيد فراغاً هو سلوكُ ما قبلها.
 *
 * @property string $id
 * @property string $name
 * @property string $url
 * @property string $db
 * @property string $username
 * @property ?string $key_cipher
 * @property bool $active
 * @property ?string $notes
 * @property ?\Illuminate\Support\Carbon $last_ok_at آخرُ قراءةٍ نجحت
 * @property ?string $last_version
 * @property ?string $protocol
 * @property ?int $page_size
 * @property ?int $timeout_seconds
 * @property ?\Illuminate\Support\Carbon $key_ends_on
 * @property ?string $health ok|failing
 * @property ?\Illuminate\Support\Carbon $failed_at
 * @property ?string $failed_kind
 * @property ?string $failed_why
 * @property ?string $rights read_only|may_write|unanswered
 * @property ?array<string, list<string>> $rights_found
 * @property ?\Illuminate\Support\Carbon $rights_at
 * @property ?\Illuminate\Support\Carbon $purge_at
 * @property ?\Illuminate\Support\Carbon $purged_at
 * @property ?list<string> $purged_companies
 * @property ?string $adopted_from
 */
class OdooConnection extends Model
{
    use HasUuid, SoftDeletes;

    /** وسمُ الصفّ الذي يمثّل اتصالَ الإعدادات (`odoo.*`) */
    public const FROM_SETTINGS = 'settings';

    protected $table = 'odoo_connections';

    protected $guarded = ['id'];

    /** المفتاحُ لا يخرج في أيِّ تسلسلٍ للنموذج، ولو مشفَّراً */
    protected $hidden = ['key_cipher'];

    protected $casts = [
        'key_cipher'       => \App\Casts\EncryptedOrPlain::class,
        'active'           => 'boolean',
        'last_ok_at'       => 'datetime',
        'page_size'        => 'integer',
        'timeout_seconds'  => 'integer',
        'key_ends_on'      => 'date',
        'failed_at'        => 'datetime',
        'rights_found'     => 'array',
        'rights_at'        => 'datetime',
        'purge_at'         => 'datetime',
        'purged_at'        => 'datetime',
        'purged_companies' => 'array',
    ];

    protected static function booted(): void
    {
        // آخرُ الأبواب: حذفُ صفٍّ له بياناتٌ مستوردة يترك أرقاماً بلا صاحب. والمسحُ الصريح يكتب `purge_at` أوّلاً
        static::deleting(function (self $c): void {
            if ($c->purge_at === null && ConnectionData::any($c->id)) {
                throw new \LogicException('لاتصال «' . $c->name . '» بياناتٌ مستوردة: تُمسح بخطوتها الصريحة قبل حذفه');
            }
        });
    }

    /** هل شُغّلت هجرةُ التفاصيل؟ قبلها يعمل كلُّ شيءٍ كما كان بلا تفاصيل */
    public static function extended(): bool
    {
        return hub_has_col('odoo_connections', 'adopted_from');
    }

    /**
     * الخوادمُ التي أضافها المالك — بلا الصفّ الذي يمثّل اتصالَ الإعدادات.
     *
     * @return Builder<static>
     */
    public static function servers(): Builder
    {
        $q = static::query();
        if (self::extended()) $q->whereNull('adopted_from');

        return $q;
    }

    /** الصفُّ الذي يمثّل اتصالَ الإعدادات، إن أُنشئ */
    public static function adopted(): ?self
    {
        return self::extended() ? self::query()->where('adopted_from', self::FROM_SETTINGS)->first() : null;
    }

    /** الاتصالُ بمعرّفه في الروابط: خادمٌ، أو `default` لصفّ اتصال الإعدادات إن أُنشئ */
    public static function byRoute(string $id): ?self
    {
        return $id === 'default' ? self::adopted() : self::servers()->find($id);
    }

    public function fromSettings(): bool
    {
        return $this->adopted_from === self::FROM_SETTINGS;
    }

    /** المعرّفُ الذي يعرفه به العميلُ ونبضتُه وبطاقاتُه: اتصالُ الإعدادات بقي `default` */
    public function routeId(): string
    {
        return $this->fromSettings() ? 'default' : (string) $this->id;
    }
}
