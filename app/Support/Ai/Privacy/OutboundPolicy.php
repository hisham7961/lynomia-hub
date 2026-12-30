<?php

namespace App\Support\Ai\Privacy;

use App\Models\AiModel;
use App\Models\AiProvider;
use App\Support\Platform\SchemaCache;

/**
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Ai/Privacy/OutboundPolicy.php
 *
 * القرارُ الثاني بعد «هل يراه القارئ؟»: هل يخرج إلى هذا المزود؟ السقفُ أدنى ما كُتب على المزوّد وعلى النموذج.
 * وما لم يُكتب عليه سقفٌ يستقبل كلَّ شيء كما كان، وتقول الشاشة «لم يُحدَّد».
 */
final class OutboundPolicy
{
    /** فعلُ التدقيق: ما لم يُرسَل، ولماذا. بلا نصٍّ ممّا كان سيُرسَل */
    public const REFUSED = 'منعُ إرسالٍ إلى مزوّد ذكاء';

    /** فعلُ التدقيق: جولةٌ خرجت أرقامُها الشخصيةُ رموزاً، لأن لا مزوّدَ لها يحمل «مقيد» */
    public const HID = 'إخفاءُ أرقامٍ شخصيةٍ عن مزوّد ذكاء';

    /** لمن يكتب سقفاً قبل أن تصل هجرتُه: لا يُقال «حُفظ» لما لا عمودَ له */
    public const LATE = 'السقفُ ينتظر تحديثَ قاعدة البيانات (php artisan migrate)، فلم يُحفَظ شيء';

    /** أوصلت هجرةُ السقف؟ الشيفرةُ تُنشر قبلها، وبينهما لا سقفَ لأحدٍ كما كان */
    public static function ready(): bool
    {
        return SchemaCache::hasColumns('ai_providers', ['max_classification', 'is_local']) && SchemaCache::hasColumn('ai_models', 'max_classification');
    }

    /** سببُ المنع أو null. يُقرأ من القاعدة الآن: السقفُ قد يُخفَض في وسط جولةٍ طويلة */
    public static function refuses(AiModel $model, string $level): ?string
    {
        $provider = AiProvider::query()->find($model->provider_id);
        if ($provider === null) return 'النموذج بلا مزوّد قائم';

        $ceiling = self::ceiling($provider, AiModel::query()->find($model->getKey()) ?? $model);
        if ($ceiling === null || ! Classification::exceeds($level, $ceiling)) return null;

        return 'ما سيُرسل درجتُه «' . Classification::label($level) . '»، وسقف «' . $provider->label . '» «' . Classification::label($ceiling) . '»';
    }

    /** أدنى السقفين، أو null إن لم يُكتب أيٌّ منهما. وقيمةٌ لا نعرفها تغلب: لا تحمل شيئاً */
    public static function ceiling(AiProvider $provider, ?AiModel $model = null): ?string
    {
        $low = null;
        foreach ([$provider->max_classification, $model?->max_classification] as $c) {
            if ($c === null || $c === '') continue;
            if (! Classification::known($c)) return (string) $c;
            if ($low === null || Classification::exceeds($low, $c)) $low = (string) $c;
        }

        return $low;
    }

    /** السقفُ كما يُقال على الشاشة */
    public static function said(?string $ceiling): string
    {
        if ($ceiling === null || $ceiling === '') return 'سقف الحساسية: لم يُحدَّد';

        return Classification::known($ceiling) ? 'يستقبل حتى «' . Classification::label($ceiling) . '»' : 'سقفه غير معروف، فلا يستقبل شيئاً';
    }

    /** الميزاتُ التي لا يخدمها هذا السقفُ أصلاً، بأسمائها @return list<string> */
    public static function leavesOut(?string $ceiling): array
    {
        if ($ceiling === null || $ceiling === '') return [];

        return array_values(array_filter(Sensitivity::FEATURES, fn (string $f) => Classification::exceeds(Sensitivity::feature($f), $ceiling), ARRAY_FILTER_USE_KEY));
    }

    /** أيحمل هذه الدرجةَ نموذجٌ من هذه السلسلة؟ @param iterable<AiModel> $chain */
    public static function carried(iterable $chain, string $level): bool
    {
        foreach ($chain as $m) if (self::refuses($m, $level) === null) return true;

        return false;
    }
}
