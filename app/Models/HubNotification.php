<?php

namespace App\Models;

use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

class HubNotification extends Model
{
    use HasUuid;

    protected $table = 'notifications_hub';
    protected $guarded = [];
    public $timestamps = false;
    protected $casts = ['read' => 'boolean', 'created_at' => 'datetime', 'escalated' => 'boolean'];

    /** أحرجٌ هو؟ (`NotificationUrgency`) يُحسم عند إنشائه من نوعه ومن `severity` التي يمرّرها مُرسلُه، ولا عمودَ لها */
    public bool $urgent = false;

    /** الأنواع القابلة للكتم (المهمة كالموافقات والإسناد والرسائل تبقى دائماً) */
    public const MUTEABLE = [
        'react' => 'التفاعلات على منشوراتي',
        'reply' => 'الردود على تعليقاتي',
        'mention' => 'الإشارات إليّ (@)',
        'flow' => 'تنبيهات مسارات العمل',
        // (WP-3.5) أعطالُ التقنية أيضاً: مراقبٌ في إجازةٍ يكتم قناتَه من تفضيلاته
        // بدل أن يهجر الجرسَ كلَّه — والأخطاءُ تبقى مجمَّعةً في مركزها كما هي
        'error' => 'تنبيهات الأعطال التقنية (للمالكين والمراقبين)',
        // المتابِع (docs/ai-hub/47 §العمود ب): «ذكرتَ أنك ستعمل على كذا — ماذا حدث؟» — يُكتم من هنا
        'followup' => 'أسئلة المتابعة من مساعد Hub عن التزامات تقاريري',
    ];

    /**
     * `repeat_key` يجعله مرّةً واحدةً لصاحبه: الثاني لا يُكتب ولا يُدفع، ولو أرسلتهما عمليّتان معاً فالقاعدةُ تمنعه.
     * و`false` = قيل له من قبل، والسجلُّ العائدُ من `create` غيرُ محفوظ (`exists`).
     */
    public function save(array $options = []): bool
    {
        if ($this->exists || $this->repeat_key === null) return parent::save($options);
        if (hub_has_col($this->table, 'repeat_key') && static::query()->where('user_id', $this->user_id)->where('repeat_key', $this->repeat_key)->exists()) return false;
        try {
            return DB::transaction(fn () => parent::save($options));   // نقطةُ حفظٍ: المنعُ لا يُفسد معاملةً تحيط به
        } catch (UniqueConstraintViolationException) {
            return false;
        }
    }

    /**
     * كتمٌ شامل عند المصدر: أي إشعار من نوع كتمه مستلمه لا يُنشأ أصلاً —
     * يغطي كل مواضع الإنشاء (تعليقات، تفاعلات، مسارات) بلا لمسها.
     */
    protected static function booted(): void
    {
        // المستشارُ من خارج المنشأة لا يصله خبرٌ من داخلها، من أيِّ موضعٍ كُتب. وما يخصّه يُرسله `Law\Advisers\AdviserPost`
        static::creating(fn (self $n) => $n->user_id && \App\Support\Collaboration\NotificationChannels::person($n->user_id)?->isAdviser() ? false : null);

        // قصُّ النصّ إلى عرض عموده مركزيّاً: نصٌّ أطولُ من `notifications_hub.text`
        // يسقط على MySQL (‏22001) ويُقصّ صامتاً على SQLite — فقاعدةُ تنبيهٍ أو
        // رفضُ توقيعٍ بسببٍ طويل كان يردّ ٥٠٠ على مسارٍ علنيّ ولا يُبلَّغ أحد.
        // هنا يُحرَس كلُّ موضعِ إنشاءٍ بلا لمسه (نظير كتم الأنواع تحته).
        static::creating(function (self $n) {
            if ($n->text !== null) {
                $n->text = hub_fit((string) $n->text, hub_col_max('notifications_hub', 'text') ?? 590);
            }
        });

        static::creating(function (self $n) {
            $n->urgent = \App\Support\Collaboration\NotificationUrgency::is($n->kind, $n->getAttributes()['severity'] ?? null);
            $n->offsetUnset('severity');
            foreach (['alert_id', 'escalated', 'repeat_key'] as $c) if (! hub_has_col('notifications_hub', $c)) $n->offsetUnset($c);   // نشرٌ قبل الترحيل
        });

        static::creating(function (self $n) {
            if ($n->request_id === null && hub_has_col('notifications_hub', 'request_id')) $n->request_id = \App\Support\Platform\Api::requestId();
        });

        static::creating(function (self $n) {
            $kind = (string) $n->kind;
            if (! isset(self::MUTEABLE[$kind]) || ! $n->user_id) return;

            // تفضيلاتُ كلِّ مستلمٍ تُقرأ مرّةً في الطلب. وكانت محفوظةً ما بقيت العمليّة: عاملُ
            // الطابور لا يرى كتماً أُضيف أو رُفع بعد أن قرأه أوّلَ مرّة
            $prefs = (array) (\App\Support\Collaboration\NotificationChannels::person($n->user_id)?->prefs);
            if (in_array($kind, (array) ($prefs['mute'] ?? []), true)) return false;   // كتم — لا يُنشأ
        });

        /*
         * ── تفريعُ الدفع (Mobile Readiness · الطور E · E.6 · Critic F6) ──
         *
         * كلُّ إشعارٍ **مُنشأٍ فعلاً** يُفرَّع إلى دفعِ الجوال عبر `PushService`. هنا
         * على حدث **created** لا `hub_notify`: فيغطّي كلَّ مواضع الإنشاء الستّةِ
         * المباشرة (AlertEngine/FlowRunner/LoginSentry/Esign/HubDigest/HubAutomation)
         * التي تتجاوز `hub_notify` — بلا لمسِ أيٍّ منها.
         *
         * **مؤجَّلٌ لا سطريّ:** `scheduleFanout` يجدوله عبر `DB::afterCommit`، فاستثناءُ
         * مزوّدٍ لا يقع **داخلَ** المعاملة المحيطة (اعتمادٌ/استيعابُ مقاييس/مسار) فيُرجِعَ
         * الإشعارَ الملتزَم (spec §Push: «failed push must not lose internal notification»).
         *
         * والأنواعُ المكتومة لا تبلغ هنا أصلاً: hook الكتمِ أعلاه يُلغي «creating»
         * بـ`return false`، فلا يقع «created» لها — فلا تُدفَع (Critic F6، بلا حارسٍ زائد).
         */
        static::created(function (self $n) {
            \App\Support\Mobile\PushService::scheduleFanout($n);
            // وما طلب صاحبُه أن يصله على تلجرامه أو بريده — لا يُسقط الإشعارَ إن تعذّر
            rescue(fn () => \App\Support\Collaboration\NotificationChannels::also($n));
        });
    }
}
