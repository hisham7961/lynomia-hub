<?php

namespace App\Models;

use App\Support\Documents\Privilege;
use App\Traits\Auditable;
use App\Traits\HasUuid;
use App\Traits\HasVersions;
use App\Traits\Searchable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** الملفات والمستندات */
class Document extends Model
{
    use HasFactory, HasUuid, SoftDeletes, HasVersions, Searchable;
    use Auditable { auditable as private everyColumn; }

    protected $table = 'documents';
    public const MODULE = 'files';
    public const DISPLAY = 'name';

    /**
     * الجمهورُ (Work OS · الطور B · WP-B.5 · SF-4) — allowlist في التطبيق لا كـenum
     * على القاعدة (درسُ C10). الافتراضُ `internal`: وثيقةٌ بلا جمهورٍ صريحٍ **غيرُ
     * مرئيّةٍ للعميل** بتاتاً — لا تسرّبَ بالسهو.
     *   • `internal` — داخليّةٌ فقط (الافتراض).
     *   • `client`   — يراها العميلُ المنسوبةُ إليه (`client_id`) دون الداخل الحصريّ.
     *   • `both`     — يراها الطرفان.
     */
    public const AUDIENCE_INTERNAL = 'internal';
    public const AUDIENCE_CLIENT = 'client';
    public const AUDIENCE_BOTH = 'both';

    public const AUDIENCES = [self::AUDIENCE_INTERNAL, self::AUDIENCE_CLIENT, self::AUDIENCE_BOTH];

    /** الجماهيرُ التي يراها العميل — أساسُ `scopeVisibleToClient` */
    public const CLIENT_AUDIENCES = [self::AUDIENCE_CLIENT, self::AUDIENCE_BOTH];

    /** أعمدةُ السرية المهنية: يكتبها `Privilege` وحدَه، ولا تظهر في سجلٍّ ولا نسخةٍ ولا جوابِ واجهة */
    public const PRIVILEGE = ['privileged_at', 'privileged_by', 'privilege_reason', 'privileged_for_case_id', 'privileged_sum'];

    protected $guarded = ['id', 'version', 'created_by', ...self::PRIVILEGE];

    protected $hidden = self::PRIVILEGE;

    /** الجمهورُ الافتراضيّ على النموذج نفسِه — داخليّ، لا يُترك للقاعدة وحدَها (SF-4) */
    protected $attributes = [
        'audience' => self::AUDIENCE_INTERNAL,
    ];

    protected $casts = [
        'issue_date' => 'date',
        'expiry' => 'date',
        'alert' => 'decimal:3',
        'tags' => 'array',
        'custom' => 'array',
        'meta' => 'array',
        'archived' => 'boolean',
        'privileged_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        // رافعُ الوثيقة يُختم عند الإنشاء (الجولة 1 · F21ب) — كان العمودُ فارغاً في
        // كلِّ السجلّات فبندُ «رافعُها يرى وثيقتَه السريّة» في hub_scope('files')
        // ميّتٌ بلا هذا الختم (نظيرُ WorkUpdate). القديمُ يبقى فارغاً — فيحجبه
        // «سري» عن غير حاملي docsec، وهي الجهةُ الآمنة.
        static::creating(function (self $doc): void {
            if (! $doc->created_by && auth()->id()) $doc->created_by = auth()->id();
        });

        // حارسُ الجمهور — «enum التطبيق» البديلُ عن DB enum (C10): الفراغُ يعود إلى
        // `internal` (وثيقةٌ بلا جمهورٍ صريحٍ داخليّةٌ لا تسرّبَ للعميل)، وأيُّ قيمةٍ
        // خارج allowlist تُرفض قبل الكتابة. إضافةُ قيمةٍ مستقبلاً سطرٌ هنا لا ALTER.
        static::saving(function (self $doc): void {
            if ($doc->audience === null || $doc->audience === '') {
                $doc->audience = self::AUDIENCE_INTERNAL;
            }
            if (! in_array($doc->audience, self::AUDIENCES, true)) {
                throw new \InvalidArgumentException("جمهورُ وثيقةٍ غيرُ صالح: {$doc->audience}");
            }
        });

        /*
         * **المشاركةُ لا تتخطّى عزلَ الكاتب** (الجولة 2 · G8): مع فتحِ سطحِ المشاركة
         * صار `client_id` حقلاً في سجلّ الوحدة — يحرسه في الويب `guardClient`
         * (٤٢٢ برسالةٍ عربيّة) لكنّ بابَ API لا يمرّ به. فالحزامُ هنا، في النموذج،
         * يسري على **كل** بابِ كتابة: كاتبٌ معزولٌ على عملاءَ بأعيانهم لا يفتح
         * وثيقةً لعميلٍ خارجَ قائمته. ولا يمسّ غيرَ **فعلِ المشاركة نفسِه**
         * (جمهورٌ عميليٌّ + عميلٌ مُغيَّر): وثيقةٌ داخليّةٌ لا تُشارَك مع أحدٍ فلا
         * قيدَ عليها، وغيرُ المعزول (`hub_client_ids() === null`) كما كان.
         */
        static::saving(function (self $doc): void {
            if (! in_array($doc->audience, self::CLIENT_AUDIENCES, true)) return;
            if (! $doc->client_id || ! $doc->isDirty(['audience', 'client_id'])) return;

            $ids = hub_client_ids();
            if ($ids !== null && ! in_array((string) $doc->client_id, $ids, true)) {
                throw new \InvalidArgumentException(
                    'لا تُشارَك وثيقةٌ مع عميلٍ خارج عملاء الكاتب المسموحين');
            }
        });

        // والسريةُ مهنياً لا تُشارَك مع عميل، من أيِّ بابِ كتابةٍ كان
        static::saving(function (self $doc): void {
            if ($doc->privileged_at !== null && in_array($doc->audience, self::CLIENT_AUDIENCES, true)) {
                throw ValidationException::withMessages(['audience' => 'هذه الوثيقةُ سريةٌ مهنياً، فلا تُشارَك مع عميل. تُرفع سريتُها أولاً.']);
            }
        });
        static::created(fn (self $doc) => \App\Support\Platform\Outward\PortalDoor::document($doc, true));
        static::updated(fn (self $doc) => \App\Support\Platform\Outward\PortalDoor::document($doc, false));

        // وملفٌّ جديدٌ لها يُعرَف بمحتواه كالذي قبله
        static::saved(function (self $doc): void {
            if ($doc->privileged_at !== null && $doc->wasChanged('att_id')) {
                DB::table('documents')->where('id', $doc->id)->update(['privileged_sum' => Privilege::sum($doc->att_id)]);
            }
        });
    }

    public function auditable(): array
    {
        return array_diff_key($this->everyColumn(), array_flip(self::PRIVILEGE));
    }

    /**
     * الوثائقُ التي يراها عميلٌ (Work OS · الطور B · WP-B.5) — رافدُ العزل لقارئ
     * البوابة: جمهورُها ∈ {client, both} **و**عميلُها ضمن عملاءِ القارئ (`$clientIds`).
     * الشرطان معاً لا أحدُهما: وثيقةٌ منسوبةٌ لعميلٍ لكنها `internal` تبقى محجوبةً
     * عنه، ووثيقةٌ `client` بلا عميلٍ لا يراها أحد. المجموعةُ الفارغةُ = لا شيء.
     */
    public function scopeVisibleToClient($q, array $clientIds)
    {
        $ids = array_values(array_filter(array_map('strval', $clientIds), fn ($v) => $v !== ''));
        if (! $ids) {
            return $q->whereRaw('1 = 0');            // لا عميلَ = لا وثيقة (فشلٌ مغلق)
        }

        return $q->whereIn('audience', self::CLIENT_AUDIENCES)->whereIn('client_id', $ids);
    }

    public function task(): BelongsTo
    {
        return $this->belongsTo(\App\Models\Task::class, 'task_id');
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(\App\Models\Company::class, 'company_id');
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(\App\Models\Project::class, 'project_id');
    }

    public function owner(): BelongsTo
    {
        return $this->belongsTo(\App\Models\User::class, 'owner_id');
    }

    /** العميلُ الذي تُشارَك معه الوثيقة (WP-B.5) — nullable، الداخليّةُ بلا عميل */
    public function client(): BelongsTo
    {
        return $this->belongsTo(\App\Models\Client::class, 'client_id');
    }
}
