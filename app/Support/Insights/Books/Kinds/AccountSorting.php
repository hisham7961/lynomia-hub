<?php

namespace App\Support\Insights\Books\Kinds;

use App\Models\Company;
use App\Models\User;
use App\Support\Insights\Books\Audit\FindingDecision;
use App\Support\Insights\Books\BooksScreen;
use App\Support\Metrics\Books\Books;
use App\Support\Metrics\Books\Kinds\GivenKinds;
use App\Support\Metrics\Books\Kinds\KindList;
use App\Support\Metrics\DateRange;
use App\Support\Platform\CompanyFeatures;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\DB;

/**
 * **من يقول نوعَ كلِّ حساب** — حساباتُ الإيراد والمصروف بما قيل فيها، ولما لم يُقل فيه اقتراحٌ ودليلُه. لا يُكتب نوعٌ إلا
 * بيد إنسانٍ يحرّر القيود، ولا يُكتب شيءٌ في أودو.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Business/{ExpenseClassification,RevenueClassification}.php
 */
final class AccountSorting
{
    public const AUDIT_GIVEN = 'تصنيف حساب في الدفاتر';
    public const NOTE_MAX = 300;

    /** @return array<string, string> */
    public static function companies(User $u): array
    {
        $on = array_flip(CompanyFeatures::onlyEnabled(GivenKinds::FEATURE));

        return $on === [] ? [] : array_filter(BooksScreen::companies($u), fn (string $id) => isset($on[$id]) && GivenKinds::on($id), ARRAY_FILTER_USE_KEY);
    }

    /** يصنّف من يحرّر القيودَ بلا موافقةٍ مسبقة، كقرار ملاحظة الدفاتر */
    public static function maySort(User $u): bool
    {
        return FindingDecision::reads($u);
    }

    /**
     * حساباتُ جانبٍ تحرّكت في آخر اثني عشر شهراً مكتملة، وما صُنّف منها قبلُ. غيرُ المصنَّف أوّلاً، الأكبرُ مبلغاً أوّلاً.
     *
     * @return array{stop: ?string, period: ?array{from: string, to: string}, rows: list<array<string, mixed>>, waiting: int, notes: list<string>}
     */
    public static function accounts(User $u, Books $b, string $side): array
    {
        $to = now()->subDay();
        $w = $b->during('books', DateRange::of($to->copy()->subYear()->addDay()->toDateString(), $to->toDateString(), 'days'));
        if ($w->stop !== null) return ['stop' => $b->frame('profit', $w)['reason'], 'period' => null, 'rows' => [], 'waiting' => 0, 'notes' => []];

        $given = GivenKinds::of($b);
        $moved = [];
        foreach ($b->ledger->accounts($w->range->from(), $w->range->to(), true) as $a) $moved[$a->key] = $side === 'income' ? $a->movement()->negated() : $a->movement();
        $rows = [];
        $elsewhere = null;
        foreach ($b->ledger->everyAccount() as $key => $a) {
            if (KindList::side($a->kind) !== $side) continue;
            $said = $given->row($side, $key);
            if (! isset($moved[$key]) && $said === null) continue;
            $kind = $given->kind($side, $key, $a->kind);
            $hint = $kind !== null ? null : self::suggest($side, $key, (string) $a->name, $given, $elsewhere ??= self::elsewhere($u, $b, $side));
            $rows[] = ['key' => $key, 'code' => $a->code, 'name' => (string) $a->name, 'amount' => $b->text($moved[$key] ?? BigDecimal::zero()), 'kind' => $kind[0] ?? null, 'kind_label' => $kind === null ? null : KindList::name($side, $kind[0]),
                'by' => $kind[1] ?? null, 'person' => $said?->given_by, 'at' => $said?->given_at, 'note' => $said?->note, 'suggestion' => $hint];
        }
        $names = User::withTrashed()->whereIn('id', array_filter(array_column($rows, 'person')))->pluck('name', 'id');
        foreach ($rows as &$r) $r['person'] = $r['person'] === null ? null : ($names[$r['person']] ?? 'حسابٌ حُذف');
        unset($r);
        usort($rows, fn (array $x, array $y) => ($x['kind'] !== null) <=> ($y['kind'] !== null) ?: BigDecimal::of($y['amount'])->abs()->compareTo(BigDecimal::of($x['amount'])->abs()) ?: [$x['code'], $x['key']] <=> [$y['code'], $y['key']]);

        return ['stop' => null, 'period' => ['from' => $w->range->from(), 'to' => $w->range->to()], 'rows' => $rows, 'waiting' => count(array_filter($rows, fn (array $r) => $r['kind'] === null)), 'notes' => $w->notes];
    }

    /**
     * يقول إنسانٌ نوعَ حساب، أو يمحو ما قيل (`$kind` فارغ).
     *
     * @return array{ok: bool, code: string, why: ?string}
     */
    public static function give(User $u, string $companyId, string $key, ?string $kind, ?string $note, ?string $seen): array
    {
        $no = fn (string $code, string $why) => ['ok' => false, 'code' => $code, 'why' => $why];
        if (! isset(self::companies($u)[$companyId])) return $no('missing', 'لا حسابَ بهذا الرابط ضمن ما تراه');
        if (! self::maySort($u)) return $no('forbidden', 'التصنيفُ لمن يملك تحريرَ القيود في Hub');
        $b = Books::for($u, $companyId);
        $a = $b->ledger->everyAccount()[$key] ?? null;
        $side = KindList::side($a?->kind);
        $at = GivenKinds::of($b)->at($key);
        if ($a === null || $side === null || $at === null) return $no('missing', 'لا حسابَ إيرادٍ أو مصروفٍ بهذا الرابط ضمن ما تراه');
        $kind = trim((string) $kind) ?: null;
        if ($kind !== null && ! KindList::known($side, $kind)) return $no('kind', 'اختر نوعاً من القائمة');
        $note = trim((string) $note) ?: null;
        if (mb_strlen((string) $note) > self::NOTE_MAX) return $no('note', 'الملاحظةُ أطولُ من ' . self::NOTE_MAX . ' حرف');

        $where = ['company_id' => $companyId, 'connection_id' => $at['connection'], 'account_odoo_id' => $at['account']];

        return DB::transaction(function () use ($u, $where, $side, $kind, $note, $seen, $a, $no) {
            Company::query()->whereKey($where['company_id'])->lockForUpdate()->value('id');   // لا صفَّ يُقفل قبل أوّل تصنيف
            $was = DB::table(GivenKinds::TABLE)->where($where)->lockForUpdate()->first();
            $now = $was !== null && $was->side === $side ? (string) $was->kind : '';
            if ((string) $seen !== $now) return $no('changed', 'صنّف زميلٌ هذا الحسابَ بعد أن فتحتَ الصفحة. اقرأ ما قاله ثم قرّر.');
            if ($now === (string) $kind && ($was->note ?? null) === $note) return ['ok' => true, 'code' => 'same', 'why' => null];
            if ($kind === null) DB::table(GivenKinds::TABLE)->where($where)->delete();
            else {
                $row = ['side' => $side, 'kind' => $kind, 'note' => $note, 'given_by' => $u->id, 'given_at' => now(), 'updated_at' => now()];
                $was === null ? DB::table(GivenKinds::TABLE)->insert($where + $row + ['id' => (string) \Illuminate\Support\Str::uuid(), 'created_at' => now()]) : DB::table(GivenKinds::TABLE)->where($where)->update($row);
            }
            $told = fn (string $k) => ['النوع' => $k === '' ? 'غير مصنَّف' : KindList::name($side, $k)];
            hub_audit(self::AUDIT_GIVEN, 'entries', null, mb_substr(trim($a->code . ' ' . $a->name), 0, 300), ['company_id' => $where['company_id'], 'before' => $told($now), 'after' => $told((string) $kind)]);

            return ['ok' => true, 'code' => 'saved', 'why' => null];
        }, 3);
    }

    /**
     * اقتراحٌ ودليلُه. ما قاله إنسانٌ في حسابٍ مثلِه أقوى من كلمةٍ في الاسم، وقولان مختلفان لا اقتراحَ منهما.
     *
     * @param  array<string, array<string, list<string>>>  $elsewhere
     * @return array{kind: string, label: string, why: string}|null
     */
    private static function suggest(string $side, string $key, string $name, GivenKinds $given, array $elsewhere): ?array
    {
        $say = fn (string $kind, string $why) => ['kind' => $kind, 'label' => KindList::name($side, $kind), 'why' => $why];
        $at = $given->at($key);
        $same = $at === null ? [] : ($elsewhere["{$at['connection']}:{$at['account']}"] ?? []);
        if (count($same) === 1) return $say((string) array_key_first($same), 'هكذا صُنّف الحسابُ نفسُه في ' . implode('، ', array_slice((array) reset($same), 0, 3)));
        if ($same !== []) return null;
        $word = KindList::hinted($side, $name);

        return $word === null ? null : $say($word[0], "في اسمه «{$word[1]}». الاسمُ قرينةٌ لا حكم");
    }

    /**
     * ما قيل في الحساب نفسِه عند شركاتٍ أخرى يقرأ هذا القارئُ دفاترَها، ولا يُذكر غيرُها.
     *
     * @return array<string, array<string, list<string>>> «الاتصال:الحساب» ⇒ النوع ⇒ أسماءُ الشركات
     */
    private static function elsewhere(User $u, Books $b, string $side): array
    {
        $names = array_diff_key(self::companies($u), [$b->companyId => 1]);
        if ($names === []) return [];
        $out = [];
        foreach (DB::table(GivenKinds::TABLE)->whereIn('company_id', array_keys($names))->whereIn('connection_id', $b->ledger->sources->pluck('connection_id')->unique()->all())->where('side', $side)
            ->orderBy('company_id')->orderBy('id')->get(['company_id', 'connection_id', 'account_odoo_id', 'kind']) as $r) {
            if (KindList::known($side, (string) $r->kind)) $out["{$r->connection_id}:{$r->account_odoo_id}"][(string) $r->kind][] = $names[$r->company_id];
        }

        return $out;
    }
}
