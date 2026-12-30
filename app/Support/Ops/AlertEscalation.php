<?php

namespace App\Support\Ops;

use App\Models\User;
use App\Support\Platform\Counted;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * **تنبيهٌ لم يُقرّ به أحد**: يُقال مرّةً أخرى لمن فوق من أُبلغ به، مرّةً في النوبة، حين يؤكّد راصدُه أنّ سببَه باقٍ.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Notifications/NoticeEscalation.php. وزاد هنا أنّ التصعيدَ يقع لحظةَ
 * تأكيد السبب لا في مرورٍ مستقلّ قد يسبق إغلاقَه.
 */
final class AlertEscalation
{
    /** لا يُبلَّغ أكثرُ من هؤلاء */
    private const MOST = 5;

    /** بعد كم ساعةٍ بلا إقرار؟ صفرٌ = لا تصعيدَ إلى الأعلى */
    public static function hours(): int
    {
        return max(0, (int) setting('notify.escalate_up_hours', 0));
    }

    /** ما يُختم على نوبةٍ تبدأ الآن @return array<string, mixed> */
    public static function opened(): array
    {
        return self::ready() ? ['unanswered_since' => self::hours() > 0 ? now() : null, 'escalated_at' => null, 'escalated_to' => null] : [];
    }

    /** عاد السببُ في النوبة نفسِها: المهلةُ من عودته، وما صُعّد فيها لا يصعد ثانيةً @return array<string, mixed> */
    public static function returned(): array
    {
        return self::ready() ? ['unanswered_since' => self::hours() > 0 ? now() : null] : [];
    }

    /**
     * أمضت المهلةُ على نوبةٍ مفتوحةٍ لم يُقرّ بها أحدٌ ولم تصعد؟
     * والراصدُ اليوميُّ لا يعود في الثانية نفسِها، فيُسامَح بجزءٍ من أربعةٍ وعشرين من المهلة، وساعةٌ على الأكثر.
     */
    public static function due(object $alert): bool
    {
        $h = self::hours();
        if ($h === 0 || $alert->status !== 'triggered' || ($alert->escalated_at ?? null) !== null || ($alert->unanswered_since ?? null) === null) return false;

        return Carbon::parse($alert->unanswered_since)->addHours($h)->lte(now()->addMinutes(min(60, intdiv($h * 60, 24))));
    }

    /**
     * **من فوقهم؟** أعلى مديري من أُبلغ به ممّن يحقّ له أن يراه، وإلا المعتمدون. فإن كان المعتمدون كلُّهم أُبلغوا
     * مع غيرهم قيل لهم إنّ أحداً لم يُقرّ به؛ ومن أُبلغ وحدَه ولا أحدَ فوقه لا يُعاد عليه.
     *
     * @param list<string> $told
     * @param callable(User): bool $may
     * @return list<User>
     */
    public static function above(array $told, callable $may): array
    {
        $up = User::with('role')->findMany(array_values(array_unique(self::managers($told))))->sortBy('id')->filter($may);
        $over = self::managers($up->pluck('id')->map('strval')->all());
        $up = $up->reject(fn (User $u) => isset($over[(string) $u->id]) && $up->contains('id', $over[(string) $u->id]));
        if ($up->isEmpty()) {
            $all = User::whereIn('id', hub_approvers())->with('role')->orderBy('created_at')->orderBy('id')->get()->filter($may);
            $up = $all->reject(fn (User $u) => in_array((string) $u->id, $told, true));
            if ($up->isEmpty() && count($told) > 1) $up = $all;
        }

        return array_values($up->take(self::MOST)->all());
    }

    /** سطرُ التصعيد: منذ متى ولم يُقرّ به أحد، ثم التنبيهُ نفسُه */
    public static function line(string $since, string $what): string
    {
        $hours = max(1, (int) round(Carbon::parse($since)->diffInMinutes(now(), true) / 60));

        return '📣 لم يُقرّ به أحدٌ منذ ' . ($hours < 48 ? Counted::after($hours, 'hour') : Counted::after(intdiv($hours, 24), 'day')) . ' وما زال قائماً: ' . $what;
    }

    /** مديرُ كلِّ شخصٍ في ملفّه الوظيفيّ @param list<string> $people @return array<string, string> */
    private static function managers(array $people): array
    {
        $out = [];
        foreach (DB::table('employees')->whereNull('deleted_at')->whereIn('user_id', $people)->whereNotNull('manager_id')->orderBy('id')->get(['user_id', 'manager_id']) as $e) {
            if ((string) $e->manager_id !== (string) $e->user_id) $out[(string) $e->user_id] ??= (string) $e->manager_id;
        }

        return $out;
    }

    private static function ready(): bool
    {
        return hub_has_col('alert_instances', 'unanswered_since');
    }
}
