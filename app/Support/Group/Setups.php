<?php

namespace App\Support\Group;

use App\Models\Group\CompanyGroup;
use App\Models\Group\GroupSetup;
use App\Models\User;
use App\Support\Money\CurrencyCode;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Consolidation/{GroupDesk,Prerequisites}.php
 *
 * ما لا يختاره Hub: عملةُ القوائم، وأسعارُ الترجمة، والبنود، وأين تحمل الدفاترُ استثماراتِها. يُسأل عنه إنسانٌ ويُحفظ من قاله ومتى.
 */
final class Setups
{
    public const AUDIT = 'إعداد قوائم مجموعة';

    public const AVERAGE = 'average';

    public const CLOSING = 'closing';

    public const JOINED = 'joined';

    public const CARRIED = 'carried';

    public const FLOW = [self::AVERAGE => 'متوسّطُ أسعار أيّام الشهر الذي كانت فيه', self::CLOSING => 'سعرُ آخر يومٍ في ذلك الشهر'];

    public const EQUITY = [self::JOINED => 'سعرُ يوم دخول الشركة في المجموعة', self::CLOSING => 'سعرُ آخر يومٍ في الفترة'];

    public const INVESTED = [self::CARRIED => 'نعم، فيها حسابُ استثمار', 'none' => 'لا'];

    public static function current(CompanyGroup $g): ?GroupSetup
    {
        return GroupSetup::query()->find((string) GroupSetup::query()->where('group_id', $g->id)->orderByDesc('version')->value('id'));
    }

    /**
     * من كتب شيئاً ما زال قائماً في إعدادها: سياسةً أو بنداً أو موضعَ حساب، ومن حفظ آخرَ نسخة. لهم يدٌ في كلِّ قوائمَ تُبنى عليه.
     *
     * @param  ?string  $since  أوّلُ يومٍ في الفترة: ما كُتب قبله لا يُعدّ
     * @return list<string>
     */
    public static function hands(CompanyGroup $g, ?string $since = null): array
    {
        $by = $was = [];
        $last = null;
        /** @var GroupSetup $s */
        foreach (GroupSetup::query()->where('group_id', $g->id)->orderBy('version')->get() as $s) {
            $counts = $since === null || substr((string) $s->getAttribute('created_at'), 0, 10) >= $since;
            $now = ['currency' => $s->currency, 'flow' => $s->flow_rate, 'equity' => $s->equity_rate, 'basis' => $s->basis];
            foreach ($s->investments as $c => $v) $now["investment:{$c}"] = $v;
            foreach ($s->lines as $l) $now["line:{$l['key']}"] = $l['label'] . '|' . $l['place'];
            foreach ($s->accounts as $key => $line) $now["account:{$key}"] = $line;
            // حسابٌ أُعيد إلى نوعه في أودو قرارٌ أيضاً
            foreach (array_keys(array_diff_key($was, $now)) as $gone) $now[$gone] = null;
            foreach ($now as $k => $v) if (! array_key_exists($k, $was) || $was[$k] !== $v) $by[$k] = $counts ? (string) $s->made_by : null;
            $was = $now;
            $last = $counts ? (string) $s->made_by : null;
        }

        return array_values(array_unique(array_filter([...array_values($by), $last])));
    }

    /**
     * نسخةٌ كاملةٌ بعد الأخيرة. و`seen` نسخةُ ما فتحه الكاتب: من كتب قبله لا تضيع كتابتُه.
     *
     * @param  array<string, mixed>  $in
     * @param  array<string, ?string>  $kinds  حساباتُ الأعضاء المعروضةُ ⇒ نوعُها
     * @param  list<string>  $companies  الأعضاءُ غيرُ الأمّ
     */
    public static function save(User $u, CompanyGroup $g, array $in, array $kinds, array $companies): GroupSetup
    {
        $currency = CurrencyCode::iso(is_string($in['currency'] ?? null) ? $in['currency'] : null);
        GroupDesk::must($currency !== null, 'currency', 'اكتب رمزَ عملة القوائم، مثل KWD.');
        [$flow, $equity] = [(string) ($in['flow_rate'] ?? ''), (string) ($in['equity_rate'] ?? '')];
        GroupDesk::must(isset(self::FLOW[$flow]), 'flow_rate', 'اختر سعرَ ترجمة الإيرادات والمصروفات.');
        GroupDesk::must(isset(self::EQUITY[$equity]), 'equity_rate', 'اختر سعرَ ترجمة حقوق الملكيّة.');
        $basis = GroupDesk::text($in['basis'] ?? null, 'basis', 'اكتب من أين هذه الاختيارات: سياسةٌ مكتوبة أو قولُ المدقّق.', 500);

        return DB::transaction(function () use ($u, $g, $in, $kinds, $companies, $currency, $flow, $equity, $basis) {
            CompanyGroup::query()->whereKey($g->id)->lockForUpdate()->value('id');
            GroupDesk::must(CompanyGroup::query()->findOrFail($g->id)->archived_at === null, 'seen', 'المجموعةُ مؤرشفة.');
            $was = self::current($g);
            GroupDesk::must((string) ($was->version ?? 0) === (string) ($in['seen'] ?? '0'), 'seen', 'غيّر زميلٌ الإعدادَ بعد أن فتحتَ الصفحة. اقرأه ثم اكتب.');
            $investments = $was->investments ?? [];
            foreach ((array) ($in['investments'] ?? []) as $c => $v) if (in_array((string) $c, $companies, true) && isset(self::INVESTED[(string) $v])) $investments[(string) $c] = (string) $v;
            $lines = $was->lines ?? [];
            if (trim((string) ($in['line_label'] ?? '')) !== '') {
                $place = (string) ($in['line_place'] ?? '');
                GroupDesk::must(isset(GroupLines::PLACES[$place]), 'line_place', 'اختر قسمَ البند الجديد.');
                $lines[] = ['key' => 'own_' . Str::lower(Str::random(10)), 'label' => GroupDesk::text($in['line_label'], 'line_label', '', 120), 'place' => $place];
            }
            $all = new GroupLines($lines);
            $accounts = $was->accounts ?? [];
            foreach ((array) ($in['accounts'] ?? []) as $key => $line) {
                $key = (string) $key;
                if (! array_key_exists($key, $kinds)) continue;
                if (blank($line)) {
                    unset($accounts[$key]);
                    continue;
                }
                $place = $all->place((string) $line);
                GroupDesk::must($place !== null && ! isset(GroupLines::MADE[(string) $line]) && GroupLines::fits($kinds[$key], $place), 'accounts', 'حسابٌ وُضع في قسمٍ لا يقبله نوعُه: الميزانيةُ والدخلُ وحقوقُ الملكيّة لا يختلط بعضُها ببعض.');
                $accounts[$key] = (string) $line;
            }
            ksort($accounts);
            ksort($investments);
            $s = GroupSetup::query()->create(['group_id' => $g->id, 'version' => ($was->version ?? 0) + 1, 'currency' => $currency, 'flow_rate' => $flow, 'equity_rate' => $equity, 'basis' => $basis,
                'investments' => $investments, 'lines' => $lines, 'accounts' => $accounts, 'made_by' => $u->id]);
            hub_audit(self::AUDIT, 'companies', null, 'النسخة ' . $s->version, ['reason' => null, 'after' => ['group' => (string) $g->id, 'version' => $s->version, 'currency' => $currency, 'flow_rate' => $flow, 'equity_rate' => $equity]]);

            return $s;
        }, 3);
    }
}
