<?php

namespace App\Support\Law;

use App\Models\FinDocument;
use App\Models\LegalCase;
use App\Models\LegalCaseCost;
use App\Models\User;
use App\Support\Finance\Currency;
use App\Support\Platform\Digits;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Legal/Modules/Cost/LegalCostLedger.php
 *
 * ما كلّفته القضية. السطرُ إمّا مستندٌ ماليٌّ قائمٌ يُقرأ مبلغُه منه كلَّ مرّة، أو ما دُفع بلا مستند بمبلغه وعملته. والكلفةُ الواحدةُ
 * سطرٌ واحد: إذا وصل مستندُها حلّ محلَّ ما كُتب. وما دُفع لا يُجمع مع ما لم يُدفع، ولا عملةٌ مع أخرى، وما لم يُكتب ليس صفراً.
 */
final class CaseCosts
{
    public const AUDIT = 'كلفة قضية';

    public const KINDS = ['أتعاب مستشار', 'رسم تقديم', 'رسم قضائي', 'رسم تجديد', 'غرامة مدفوعة', 'ترجمة', 'توثيق', 'أخرى'];

    /** أيرى المبالغ؟ حقولُ المال في القضية خلف `fieldsec` */
    public static function sees(?User $u): bool
    {
        return hub_can($u, 'cases', 'v') && hub_field_mode($u, 'cases', 'claimed') !== 'hide';
    }

    /** أيكتبها؟ من تمرّ تعديلاتُه بالموافقات لا يكتبها: لا طابورَ لها */
    public static function mayWrite(?User $u): bool
    {
        return hub_can($u, 'cases', 'e') && hub_field_mode($u, 'cases', 'claimed') === '' && ! hub_needs_approval($u, 'cases', 'e');
    }

    /**
     * سطورُ الكلفة ومجموعُ كلِّ عملةٍ وحدَها.
     *
     * @return array{lines: list<array<string, mixed>>, totals: array<string, array{paid: string, owed: string}>, unseen: int, void: int}
     */
    public static function of(?User $u, LegalCase $c): array
    {
        $rows = LegalCaseCost::live()->where('legal_case_id', $c->id)->orderBy('created_at')->orderBy('id')->get();
        $docs = SpendPaper::readable($u, $rows->pluck('fin_document_id')->filter()->all());
        $who = EntityPage::people($rows->pluck('created_by'));
        $lines = [];
        $sum = [];
        foreach ($rows as $r) {
            $l = ['id' => (string) $r->id, 'kind' => (string) $r->kind, 'note' => $r->note, 'by' => $who[$r->created_by] ?? null]
                + ($r->fin_document_id === null ? self::word($r) : self::paper($docs[$r->fin_document_id] ?? null, (string) $c->company_id)) + ['doc' => null];
            $lines[] = $l;
            if ($l['why'] !== null) continue;
            $sum[$l['currency']] ??= ['paid' => BigDecimal::zero(), 'owed' => BigDecimal::zero()];
            foreach (['paid', 'owed'] as $k) $sum[$l['currency']][$k] = $sum[$l['currency']][$k]->plus($l[$k]);
        }
        ksort($sum);
        usort($lines, fn (array $a, array $b) => [(string) $a['day'], $a['id']] <=> [(string) $b['day'], $b['id']]);
        $count = fn (string $state) => count(array_filter($lines, fn (array $l) => $l['state'] === $state));

        return ['lines' => $lines, 'totals' => array_map(fn (array $t) => array_map('strval', $t), $sum), 'unseen' => $count('unseen'), 'void' => $count('void')];
    }

    /** مستنداتُ الصرف التي يصلح ربطُها: من الشركة نفسِها، قائمةٌ، وليست على قضية @return array<string, string> */
    public static function documents(User $u, LegalCase $c): array
    {
        return SpendPaper::offered($u, (string) $c->company_id, LegalCaseCost::whereNotNull('live_key')->select('live_key'));
    }

    /** @param array<string, mixed> $in النوع، ثم مستندٌ أو مبلغٌ وعملةٌ ويوم، و`replaces` سطرٌ وصل مستندُه */
    public static function add(User $by, LegalCase $case, array $in): LegalCaseCost
    {
        $s = fn (string $k) => trim(hub_str($in[$k] ?? null));

        return self::locked($by, $case, function (LegalCase $c) use ($by, $s) {
            self::refuse(! in_array($s('kind'), self::KINDS, true), 'kind', 'اختر نوعَ الكلفة من القائمة.');
            $old = $s('replaces') === '' ? null : self::line($c, $s('replaces'));
            self::refuse($old !== null && ($old->fin_document_id !== null || $s('document') === ''), 'document', 'اختر المستندَ الذي وصل لهذه الكلفة.');
            $row = ['legal_case_id' => $c->id, 'kind' => $s('kind'), 'note' => hub_fit($s('note') ?: null, 300), 'created_by' => $by->id];
            $row += $s('document') !== '' ? self::readPaper($by, $c, $s('document')) : self::readWord($s('amount'), $s('currency'), $s('spent_on'));
            $twin = self::twin($by, $c, $row, $old);
            self::refuse($twin !== null && $s('apart') !== '1', 'apart', (string) $twin);
            $l = LegalCaseCost::create($row + ['stands_apart' => $twin !== null]);
            if ($old !== null) self::close($old, $by, 'وصل مستندُها.');
            self::log($c, $l, $old === null ? 'كُتبت' : 'وصل مستندُها');

            return $l;
        });
    }

    /** كُتب خطأً أو ليس من هذه القضية: يخرج من الحساب ويبقى بسببه */
    public static function remove(User $by, LegalCase $case, string $lineId, string $reason): void
    {
        self::locked($by, $case, function (LegalCase $c) use ($by, $lineId, $reason) {
            $l = self::line($c, $lineId);
            self::refuse(mb_strlen(trim($reason)) < 5, 'reason', 'اكتب السبب.');
            self::close($l, $by, trim($reason));
            self::log($c, $l, 'أُزيلت', trim($reason));
        });
    }

    // ── القراءة ──

    /** @return array<string, mixed> ما كُتب بلا مستند: دُفع كلُّه */
    private static function word(LegalCaseCost $r): array
    {
        return ['state' => 'word', 'day' => $r->spent_on?->toDateString(), 'currency' => Currency::canon($r->currency), 'paid' => (string) $r->amount, 'owed' => '0.000', 'why' => null];
    }

    /** @return array<string, mixed> ما يقوله المستندُ الآن، لا يومَ رُبط */
    private static function paper(?FinDocument $d, string $company): array
    {
        $out = ['day' => null, 'currency' => null, 'paid' => null, 'owed' => null];
        if ($d === null) return ['state' => 'unseen', 'why' => 'مستندٌ لا يظهر لحسابك، فلا يدخل مبلغُه في المجموع.'] + $out;
        $out['doc'] = ['label' => (string) $d->doc_no, 'url' => $d->trashed() ? null : route('m.show', ['fin', $d->id])];
        $out['day'] = $d->date?->toDateString();
        $why = SpendPaper::unfit($d, $company);
        if ($why !== null) return ['state' => 'void', 'why' => $why . ' فلا يُحسب.'] + $out;
        [$paid, $owed] = SpendPaper::parts($d);

        return ['state' => $owed->isZero() ? 'paid' : ($paid->isZero() ? 'owed' : 'part'), 'why' => null, 'currency' => Currency::canon($d->currency), 'paid' => (string) $paid, 'owed' => (string) $owed] + $out;
    }

    // ── الكتابة ──

    /** القفلُ على القضية قبل قراءة سطورها @template T @param callable(LegalCase): T $do @return T */
    private static function locked(User $by, LegalCase $case, callable $do): mixed
    {
        abort_unless(self::mayWrite($by), 403, 'كلفةُ القضية يكتبها من يعدّلها ويرى مبالغَها');

        return DB::transaction(function () use ($case, $do) {
            $c = LegalCase::whereKey($case->id)->lockForUpdate()->get()->get(0);
            abort_if($c === null, 404);

            return $do($c);
        });
    }

    private static function line(LegalCase $c, string $id): LegalCaseCost
    {
        $l = LegalCaseCost::live()->where('legal_case_id', $c->id)->find($id);
        self::refuse($l === null, 'line', 'هذا السطرُ أُزيل من قبل، أو ليس على هذه القضية.');
        assert($l !== null);

        return $l;
    }

    /** @return array<string, mixed> */
    private static function readPaper(User $by, LegalCase $c, string $id): array
    {
        FinDocument::whereKey($id)->lockForUpdate()->value('id');   // لا تأخذه قضيتان معاً
        $d = SpendPaper::readable($by, [$id])[$id] ?? null;
        self::refuse($d === null, 'document', 'اختر المستندَ من القائمة.');
        assert($d !== null);
        self::refuse(($why = SpendPaper::unfit($d, (string) $c->company_id)) !== null, 'document', $why . ' فلا يُكتب كلفةً لهذه القضية.');
        self::refuse(LegalCaseCost::where('live_key', $id)->exists(), 'document', 'هذا المستندُ مكتوبٌ كلفةً لقضيةٍ من قبل.');

        return ['fin_document_id' => $id, 'live_key' => $id];
    }

    /** @return array<string, mixed> */
    private static function readWord(string $amount, string $currency, string $day): array
    {
        $amount = str_replace('٫', '.', Digits::latin($amount));
        $wrong = array_filter([
            'currency' => Currency::known($currency) ? null : 'اختر العملة.',
            'amount' => match (true) {
                preg_match('/^\d{1,14}(\.\d{1,3})?$/D', $amount) !== 1 || BigDecimal::of($amount)->isZero() => 'اكتب المبلغَ رقماً أكبر من صفر بلا فواصل آلاف، مثل 2500.000.',
                BigDecimal::of($amount)->strippedOfTrailingZeros()->getScale() > Currency::decimals($currency) => 'المبلغُ أدقُّ ممّا تقبله هذه العملة.',
                default => null,
            },
            'spent_on' => match (true) {
                ! Facts\FactShape::isDay($day) => 'اكتب يومَ الدفع.',
                $day > today()->toDateString() => 'هذا اليومُ لم يأتِ بعد. ما لم يُدفع يُكتب مستنداً في «المحاسبة والفواتير» ويُربط هنا.',
                default => null,
            },
        ]);
        if ($wrong !== []) throw ValidationException::withMessages($wrong);

        return ['amount' => $amount, 'currency' => Currency::canon($currency), 'spent_on' => $day];
    }

    /**
     * أعلى القضية سطرٌ بالمبلغ نفسِه؟ قد تكون الكلفةُ واحدةً كُتبت مرّتين. ولا يُسأل إلا عمّا يراه كاتبُه.
     *
     * @param  array<string, mixed>  $row
     */
    private static function twin(User $by, LegalCase $c, array $row, ?LegalCaseCost $but): ?string
    {
        $new = isset($row['fin_document_id']) ? self::paper(SpendPaper::readable($by, [$row['fin_document_id']])[$row['fin_document_id']] ?? null, (string) $c->company_id)
            : ['currency' => $row['currency'], 'paid' => $row['amount'], 'owed' => '0'];
        $total = BigDecimal::of((string) $new['paid'])->plus((string) $new['owed']);
        foreach (self::of($by, $c)['lines'] as $l) {
            if ($l['why'] !== null || $l['id'] === (string) $but?->id || $l['currency'] !== $new['currency']) continue;
            // مستندان مختلفان بمبلغٍ واحد كلفتان: لكلٍّ ورقتُه
            if ($l['doc'] !== null && isset($row['fin_document_id'])) continue;
            if (BigDecimal::of($l['paid'])->plus($l['owed'])->isEqualTo($total)) return 'على القضية سطرٌ بالمبلغ نفسِه: ' . ($l['doc']['label'] ?? $l['kind']) . ($l['day'] ? ' في ' . $l['day'] : '') . '. إن كانت الكلفةُ نفسَها فلا تُكتب مرّتين، وإن كانت غيرَها فعلّم على ذلك واحفظ.';
        }

        return null;
    }

    private static function close(LegalCaseCost $l, User $by, string $reason): void
    {
        $l->update(['live_key' => null, 'removed_at' => now(), 'removed_by' => $by->id, 'removed_reason' => hub_fit($reason, 300)]);
    }

    /** الأثرُ يقول ما الذي كُتب ومتى، بلا مبلغ */
    private static function log(LegalCase $c, LegalCaseCost $l, string $what, ?string $reason = null): void
    {
        hub_audit(self::AUDIT, 'cases', (string) $c->id, hub_fit($l->kind . ': ' . $what, 300), ['company_id' => $c->company_id, 'reason' => $reason,
            'after' => ['line' => (string) $l->id, 'from' => $l->fin_document_id === null ? 'بلا مستند' : 'مستندٌ ماليّ']]);
    }

    private static function refuse(bool $when, string $field, string $why): void
    {
        if ($when) throw ValidationException::withMessages([$field => $why]);
    }
}
