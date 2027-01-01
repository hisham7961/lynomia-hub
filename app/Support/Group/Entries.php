<?php

namespace App\Support\Group;

use App\Models\Group\CompanyGroup;
use App\Models\Group\GroupEntry;
use App\Models\User;
use App\Support\Money\CurrencyCode;
use App\Support\Platform\Digits;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\DB;

/**
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Consolidation/Working/Eliminations.php (القيودُ التي يكتبها إنسان)
 *
 * قيودُ المجموعة: ما لا تقوله الدفاترُ وحدَها، كاستبعاد الاستثمار والربحِ الذي لم يتحقّق. متوازنةٌ ومعها دليل، ولا تدخل دفترَ شركة.
 */
final class Entries
{
    public const AUDIT = 'قيد مجموعة';

    public const INVESTMENT = 'investment';

    public const KINDS = [self::INVESTMENT => 'استبعادُ استثمارٍ في شركة', 'unrealised' => 'ربحٌ لم يتحقّق بين الشركات', 'intercompany' => 'تعاملٌ بين الشركات لم يتطابق', 'other' => 'غيرُ ذلك'];

    /** الشركاتُ التي يذكرها القيد @return list<string> */
    public static function about(GroupEntry $e): array
    {
        return array_values(array_unique(array_filter([$e->subject_id, ...array_column($e->lines, 'company')])));
    }

    /**
     * أينتهي مع شركةٍ خرجت؟ قيدُ الاستثمار عن الشركة المستثمَر فيها، وغيرُه بين شركتين. وما بقي منه طرفان معاً لا يُسقَط بصمت.
     *
     * @param  list<string>  $companies  من بقي من شركاته في عضويّته (`Spells::still`)
     */
    public static function endsWithout(GroupEntry $e, array $companies): bool
    {
        return $e->kind === self::INVESTMENT ? ! in_array($e->subject_id, $companies, true) : count(array_intersect(self::about($e), $companies)) < 2;
    }

    /**
     * على من يقع ما يفعله القيدُ في صافي أصول شركةٍ وفي ربحها (الأصل: GroupEntries::about). **يقوله سطرُ الدخل أو الملكيّة، لا سطرُ
     * الرصيد**: ربحٌ لم يتحقّق ينقص من البائعة وإن كانت البضاعةُ عند المشترية. وشراءُ الشركة نفسِها من شأن المجموعة لا من نصيب
     * غيرها فيها، وما دفعته شركةٌ في أخرى يخرج من صافي أصولها. وما قابل الدخلَ فيه ملكيّةٌ ولا رصيدَ تغيّر، كتوزيع أرباح، لا يمسّ
     * صافيَ أصول أحد (والأصلُ يزيده للموزِّعة).
     *
     * @param  array<string, mixed>  $e  بسطوره كما كُتبت
     * @return array{worth: BigDecimal, result: BigDecimal}
     */
    public static function falls(array $e, string $company, GroupLines $lines): array
    {
        $worth = $result = BigDecimal::zero();
        if ($e['kind'] === self::INVESTMENT && $e['subject'] === $company) return ['worth' => $worth, 'result' => $result];
        $byBalances = $e['kind'] === self::INVESTMENT || self::onlyIts($e, $company, $lines);
        $moves = self::movesWorth($e, $lines);
        foreach ($e['lines'] as $l) {
            if ($l['company'] !== $company) continue;
            $v = BigDecimal::of($l['debit'])->minus($l['credit']);
            $place = $lines->place($l['line']);
            if (! GroupLines::isBalance($place)) $worth = $moves ? $worth->minus($v) : $worth;
            elseif ($byBalances) $worth = $worth->plus($v);
            if (GroupLines::isResult($place)) $result = $result->minus($v);
        }

        return ['worth' => $worth, 'result' => $result];
    }

    /** أيغيّر ملكيّةً ولا يقول لمن هي؟ @param array<string, mixed> $e */
    public static function isOfNobody(array $e, GroupLines $lines): bool
    {
        if ($e['kind'] === self::INVESTMENT || ! self::movesWorth($e, $lines)) return false;
        $net = BigDecimal::zero();
        foreach ($e['lines'] as $l) if ($l['company'] === null && ! GroupLines::isBalance($lines->place($l['line']))) $net = $net->plus($l['debit'])->minus($l['credit']);
        $named = array_values(array_unique(array_filter(array_column($e['lines'], 'company'))));

        return ! $net->isZero() && ! (count($named) === 1 && self::onlyIts($e, $named[0], $lines));
    }

    /** أيغيّر صافيَ أصول؟ ما نقل بين دخلٍ وملكيّةٍ وحدَهما لا يغيّره @param array<string, mixed> $e */
    private static function movesWorth(array $e, GroupLines $lines): bool
    {
        $net = BigDecimal::zero();
        $equity = false;
        foreach ($e['lines'] as $l) {
            $place = $lines->place($l['line']);
            $equity = $equity || $place === 'equity';
            if (GroupLines::isBalance($place)) $net = $net->plus($l['debit'])->minus($l['credit']);
        }

        return ! $equity || ! $net->isZero();
    }

    /** أرصدتُه كلُّها لها، وما سواها بلا شركة @param array<string, mixed> $e */
    private static function onlyIts(array $e, string $company, GroupLines $lines): bool
    {
        foreach ($e['lines'] as $l) if ($l['company'] !== (GroupLines::isBalance($lines->place($l['line'])) ? $company : null)) return false;

        return true;
    }

    /**
     * @param  array<string, mixed>  $in
     * @param  list<string>  $companies  كلُّ من كان في المجموعة
     * @param  array{0: string, 1: string}  $period  الفترةُ المفتوحة
     */
    public static function write(User $u, CompanyGroup $g, array $in, array $companies, array $period): GroupEntry
    {
        $setup = Setups::current($g);
        GroupDesk::must($setup !== null, 'kind', 'اكتب إعدادَ القوائم أوّلاً: منه عملتُها وبنودُها.');
        $kind = (string) ($in['kind'] ?? '');
        GroupDesk::must(isset(self::KINDS[$kind]), 'kind', 'اختر نوعَ القيد.');
        $title = GroupDesk::text($in['title'] ?? null, 'title', 'اكتب ما هذا القيد.', 200);
        $standing = ! empty($in['standing']);
        $subject = $kind === self::INVESTMENT ? (string) ($in['subject'] ?? '') : null;
        GroupDesk::must($subject === null || in_array($subject, $companies, true), 'subject', 'اختر الشركةَ المستثمَرَ فيها.');
        $note = trim((string) ($in['note'] ?? ''));
        $document = trim((string) ($in['document'] ?? ''));
        GroupDesk::must(mb_strlen($note) <= 1000, 'note', 'النصُّ أطولُ من 1000 حرف.');
        GroupDesk::must($note !== '' || $document !== '', 'note', 'اكتب الدليلَ أو اختر مستندَه.');
        GroupDesk::must($document === '' || isset(Papers::options($u, $companies)[$document]), 'document', 'اختر المستندَ من القائمة.');
        $lines = self::lines((array) ($in['lines'] ?? []), new GroupLines($setup->lines, $setup->accounts), $companies, CurrencyCode::decimals($setup->currency), $standing);

        return DB::transaction(function () use ($u, $g, $kind, $title, $period, $standing, $setup, $lines, $subject, $note, $document) {
            self::locked($g);
            // عملتُه وبنودُه من الإعداد الذي قُرئ قبل القفل
            GroupDesk::must(Setups::current($g)?->version === $setup->version, 'kind', 'غيّر زميلٌ إعدادَ القوائم قبل أن يُحفظ القيد. افتح الصفحةَ من جديد.');
            $same = GroupEntry::query()->where('group_id', $g->id)->whereNull('withdrawn_at')->where('kind', $kind)->where('title', $title)->whereDate('from_day', $period[0])->where(fn ($q) => $standing ? $q->whereNull('to_day') : $q->whereDate('to_day', $period[1]))->orderBy('id')->get();
            GroupDesk::must(! $same->contains(fn (object $x) => $x instanceof GroupEntry && $x->subject_id === $subject && $x->lines == $lines), 'lines', 'هذا القيدُ مكتوبٌ من قبل لهذه الفترة.');
            $e = GroupEntry::query()->create(['group_id' => $g->id, 'kind' => $kind, 'title' => $title, 'from_day' => $period[0], 'to_day' => $standing ? null : $period[1], 'currency' => $setup->currency, 'lines' => $lines, 'subject_id' => $subject,
                'note' => $note ?: null, 'document_id' => $document ?: null, 'made_by' => $u->id]);
            hub_audit(self::AUDIT, 'companies', null, 'كُتب', ['reason' => null, 'after' => ['group' => (string) $g->id, 'entry' => (string) $e->id, 'kind' => $kind]]);

            return $e;
        });
    }

    public static function withdraw(User $u, CompanyGroup $g, string $id, mixed $reason): void
    {
        $why = GroupDesk::text($reason, 'reason', 'اكتب لماذا يُسحب.');
        DB::transaction(function () use ($u, $g, $id, $why) {
            self::locked($g);
            $e = GroupEntry::query()->findOr($id, fn () => abort(404, Groups::GONE));
            abort_unless((string) $e->group_id === (string) $g->id, 404, Groups::GONE);
            GroupDesk::must($e->withdrawn_at === null, 'reason', 'سُحب من قبل.');
            $e->update(['withdrawn_by' => $u->id, 'withdrawn_at' => now(), 'withdraw_reason' => $why]);
            hub_audit(self::AUDIT, 'companies', null, 'سُحب', ['reason' => null, 'after' => ['group' => (string) $g->id, 'entry' => $id]]);
        });
    }

    /** القفلُ أوّلاً ثم القراءة، فلا يُكتب على مجموعةٍ أُرشفت الآن */
    private static function locked(CompanyGroup $g): void
    {
        CompanyGroup::query()->whereKey($g->id)->lockForUpdate()->value('id');
        GroupDesk::must(CompanyGroup::query()->findOrFail($g->id)->archived_at === null, 'reason', 'المجموعةُ مؤرشفة.');
    }

    /**
     * @param  array<int|string, mixed>  $rows
     * @param  list<string>  $companies
     * @return list<array{line: string, company: ?string, debit: string, credit: string}>
     */
    private static function lines(array $rows, GroupLines $lines, array $companies, int $decimals, bool $standing): array
    {
        $out = [];
        $sum = BigDecimal::zero();
        foreach ($rows as $r) {
            if (! is_array($r)) continue;
            [$debit, $credit] = [self::amount($r['debit'] ?? null, $decimals), self::amount($r['credit'] ?? null, $decimals)];
            if (blank($r['line'] ?? null) && $debit->isZero() && $credit->isZero()) continue;
            $line = (string) ($r['line'] ?? '');
            GroupDesk::must(isset($lines->open()[$line]), 'lines', 'اختر بنداً لكلِّ سطرٍ فيه مبلغ.');
            GroupDesk::must($debit->isZero() !== $credit->isZero(), 'lines', 'لكلِّ سطرٍ مبلغٌ واحد: مدينٌ أو دائن.');
            GroupDesk::must(! $standing || ! GroupLines::isResult($lines->place($line)), 'lines', 'القيدُ القائمُ في كلِّ فترةٍ لا يمسّ إيراداً ولا مصروفاً. اكتبه لفترته، ويُحمل أثرُه من نفسه إلى ما بعدها.');
            $c = (string) ($r['company'] ?? '');
            GroupDesk::must($c === '' || in_array($c, $companies, true), 'lines', 'اختر الشركةَ من القائمة.');
            $out[] = ['line' => $line, 'company' => $c === '' ? null : $c, 'debit' => (string) $debit, 'credit' => (string) $credit];
            $sum = $sum->plus($debit)->minus($credit);
        }
        GroupDesk::must(count($out) >= 2, 'lines', 'القيدُ سطران على الأقلّ.');
        GroupDesk::must($sum->isZero(), 'lines', 'القيدُ غيرُ متوازن: المدينُ ' . ($sum->isPositive() ? 'يزيد على' : 'ينقص عن') . ' الدائن بـ' . $sum->abs() . '.');

        return $out;
    }

    public static function amount(mixed $v, int $decimals, string $field = 'lines'): BigDecimal
    {
        $v = str_replace([',', '٬', ' '], '', str_replace('٫', '.', Digits::latin(is_scalar($v) ? (string) $v : '')));
        if ($v === '') return BigDecimal::zero();
        GroupDesk::must(preg_match('/^\d{1,15}(\.\d+)?$/', $v) === 1 && BigDecimal::of($v)->strippedOfTrailingZeros()->getScale() <= $decimals, $field, "اكتب المبلغَ رقماً موجباً بمنازل العملة ({$decimals}).");

        return BigDecimal::of($v)->toScale($decimals);
    }
}
