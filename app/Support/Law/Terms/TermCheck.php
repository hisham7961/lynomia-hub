<?php

namespace App\Support\Law\Terms;

use App\Models\Attachment;
use App\Models\Contract;
use App\Models\ContractObligation;
use App\Models\ContractTerm;
use App\Models\FinDocument;
use App\Models\User;
use App\Support\Money\CurrencyCode;
use App\Support\Money\Money;
use App\Support\Platform\Counted;
use App\Support\Platform\Modules\FieldMask;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/**
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Enterprise/Terms/{WhatStandsOut,InMoney,TermDates,Credits}.php
 *
 * **ما يقوله العقدُ وما وقع.** يُحسب كلَّ مرّةٍ ممّا يقرؤه هذا الحساب ولا يُحفظ، ولا تُنشأ فاتورةٌ ولا تُعدَّل. وما لا يُعرف يُقال
 * سببُه ولا يُعدّ ملاحظة: بندٌ لا يقول أتدخل الضريبة، وفاتورةٌ بعملةٍ أخرى، ودفعةٌ بلا موعد.
 *
 * @phpstan-type Finding array{key: string, term: ?string, say: string, expected: ?string, actual: ?string, difference: ?string, currency: ?string, days: ?int}
 */
final class TermCheck
{
    public const FINDINGS = ['not_invoiced' => 'حلّ موعدُها ولم تُفوتر', 'above' => 'فُوتر أكثرُ من البند', 'below' => 'فُوتر أقلُّ من البند', 'twice' => 'فُوترت الدفعةُ أكثرَ من مرّة',
        'unpaid' => 'فاتورةٌ تأخّر سدادُها', 'credit' => 'مهلةُ الفاتورة غيرُ مهلة العقد', 'price' => 'فُوتر أكثرُ من سعر العقد', 'parts' => 'الدفعاتُ لا تساوي السعر', 'record' => 'قيمةُ العقد في سجلّه غيرُ ما في نصّه', 'late' => 'التزامٌ متأخّر'];

    /** @var list<Finding> */
    private array $findings = [];

    /** @var list<array{term: ?string, say: string}> */
    private array $gaps = [];

    /** @var array<string, array<string, mixed>> */
    private array $facts = [];

    private string $today;

    /** على العقد فاتورةٌ لم تُنسب إلى دفعةٍ يراها هذا الحساب */
    private bool $loose = false;

    /** لماذا لا يُقال إنّ شيئاً حلّ؟ */
    private ?string $still = null;

    /** أكبرُ نسبةِ ضريبةٍ يُحتمل أن تفسّر فرقاً بين السجلّ والنصّ */
    private const TAX_AT_MOST = '1.3';

    /**
     * @param  list<array{term: ContractTerm, file: Attachment}>  $terms
     * @param  list<array{link: \App\Models\ContractInvoice, doc: ?FinDocument, void: ?string}>  $linked
     * @param  ?list<ContractObligation>  $duties
     */
    private function __construct(private readonly User $u, private readonly Contract $c, private readonly array $terms, private readonly array $linked, private readonly ?array $duties)
    {
        $this->today = now()->toDateString();
        if (hub_field_mode($u, 'contracts', 'status') === 'hide') $this->still = 'حالُ العقد محجوبٌ عن حسابك';
        elseif (in_array($c->status, ['ملغى', 'مسودة', 'قيد التوقيع'], true)) $this->still = "العقدُ «{$c->status}»";
    }

    /**
     * @param  list<array{term: ContractTerm, file: Attachment}>  $terms  ما يراه هذا الحساب (`TermScope::terms`)
     * @return array{findings: list<Finding>, gaps: list<array{term: ?string, say: string}>, facts: array<string, array<string, mixed>>, links: list<array<string, mixed>>, waiting: int}
     */
    public static function of(User $u, Contract $c, array $terms): array
    {
        return self::all($u, [$c], [(string) $c->id => $terms])[(string) $c->id];
    }

    /**
     * عقودٌ معاً: تُقرأ فواتيرُها والتزاماتُها مرّةً واحدة.
     *
     * @param  list<Contract>  $all
     * @param  array<string, list<array{term: ContractTerm, file: Attachment}>>  $terms
     * @return array<string, array{findings: list<Finding>, gaps: list<array{term: ?string, say: string}>, facts: array<string, array<string, mixed>>, links: list<array<string, mixed>>, waiting: int}>
     */
    public static function all(User $u, array $all, array $terms): array
    {
        $links = TermInvoices::reads($u) ? TermInvoices::linked($u, $all) : [];
        $duties = self::duties($u, $all, $terms);
        $out = [];
        foreach ($all as $c) $out[(string) $c->id] = (new self($u, $c, $terms[(string) $c->id] ?? [], $links[(string) $c->id] ?? [], $duties === null ? null : $duties[(string) $c->id] ?? []))->run();

        return $out;
    }

    /**
     * ما على العقود من التزاماتٍ كُتب مقطعُها. null: لا يقرؤها هذا الحساب.
     *
     * @param  list<Contract>  $all
     * @param  array<string, list<array{term: ContractTerm, file: Attachment}>>  $terms
     * @return ?array<string, list<ContractObligation>>
     */
    private static function duties(User $u, array $all, array $terms): ?array
    {
        if (! self::readsDuties($u)) return null;
        $ids = array_values(array_filter(array_map(fn (Contract $c) => (string) $c->id, $all), fn (string $id) => array_filter($terms[$id] ?? [], fn (array $t) => $t['term']->kind === 'deadline') !== []));
        $out = [];
        if ($ids !== []) foreach (hub_scope(ContractObligation::query(), 'obligations', $u)->whereIn('contract_id', $ids)->whereNotNull('source')->orderBy('id')->get(['id', 'contract_id', 'source', 'status', 'due']) as $o) $out[(string) $o->contract_id][] = $o;

        return $out;
    }

    /** أيقرأ ما يُقابَل به الموعدُ من التزامات العقد؟ */
    public static function readsDuties(User $u): bool
    {
        return hub_can($u, 'obligations', 'v') && ! FieldMask::hidden('obligations', ['contractId', 'source', 'status', 'due'], $u);
    }

    /** @return array{findings: list<Finding>, gaps: list<array{term: ?string, say: string}>, facts: array<string, array<string, mixed>>, links: list<array<string, mixed>>, waiting: int} */
    private function run(): array
    {
        $on = [];
        foreach ($this->terms as ['term' => $t, 'file' => $a]) {
            if ($t->state !== 'verified') continue;
            // ما ذهب دليلُه لا يُقابَل به
            if ($a->trashed() || (string) $a->checksum !== (string) $t->file_sum) $this->gap($t, "«{$t->label}»: الملفُّ الذي أُخذ منه حُذف أو تبدّل، فلا يُقابَل به");
            else $on[$t->kind][] = $t;
        }
        $reads = TermInvoices::reads($this->u);
        $linked = $this->linked;
        $seen = array_fill_keys(array_map(fn (array $x) => (string) $x['term']->id, $this->terms), true);
        $this->loose = array_filter($linked, fn (array $l) => $l['void'] === null && ! isset($seen[(string) $l['link']->term_id])) !== [];
        $money = isset($on['price']) || isset($on['instalment']) || isset($on['credit']);
        if ($money && ! $reads) $this->gap(null, 'لا تقرأ الفواتيرَ أو حُجب عنك حقلٌ منها، فلا تُقابَل البنودُ بها');
        $this->record($on['price'] ?? []);
        $this->parts($on['price'] ?? [], $on['instalment'] ?? []);
        $this->deadlines($on['deadline'] ?? []);
        if ($reads) {
            if ($on !== [] && array_filter($linked, fn (array $l) => $l['doc'] === null) !== []) $this->gap(null, 'بالعقد فاتورةٌ مربوطةٌ لا تظهر لحسابك، فلا يُعرف أسُدّدت وأتطابق البنود');
            foreach ($on['instalment'] ?? [] as $t) $this->instalment($t, array_values(array_filter($linked, fn (array $l) => $l['link']->term_id === $t->id)));
            foreach ($on['price'] ?? [] as $t) $this->price($t, $linked);
            $this->payment($on['credit'] ?? [], $linked);
        }
        $order = array_flip(array_keys(self::FINDINGS));
        usort($this->findings, fn (array $a, array $b) => [$order[$a['key']], $a['say']] <=> [$order[$b['key']], $b['say']]);

        return ['findings' => $this->findings, 'gaps' => $this->gaps, 'facts' => $this->facts, 'waiting' => count(array_filter($this->terms, fn (array $x) => $x['term']->state === 'waiting')),
            'links' => array_map(fn (array $l) => ['id' => (string) $l['link']->id, 'doc' => $l['doc'] === null ? null : self::doc($l['doc']), 'void' => $l['void'],
                // بندٌ لا يراه هذا الحسابُ لا يُقال: الفاتورةُ عنده من العقد
                'term' => isset($seen[(string) $l['link']->term_id]) ? (string) $l['link']->term_id : null], $linked)];
    }

    // ── الدفعاتُ والسعر ──

    /** @param list<array{link: \App\Models\ContractInvoice, doc: ?FinDocument, void: ?string}> $links */
    private function instalment(ContractTerm $t, array $links): void
    {
        $want = BigDecimal::of((string) $t->amount);
        $due = $t->due_on?->toDateString();
        $sums = $this->sum($t, $links);
        if ($sums === null) return;
        [$sum, $each] = $sums;
        $short = $sum->isLessThan($want);
        // فاتورةٌ على العقد بلا دفعةٍ قد تكون هذه: ما فُوتر منها غيرُ معروف لا صفر
        if ($short && $this->loose) {
            $this->gap($t, "«{$t->label}»: على العقد فاتورةٌ لم تُنسب إلى دفعة، فلا يُعرف كم فُوتر منها");

            return;
        }
        $this->facts[(string) $t->id] = ['invoiced' => self::money($sum, (string) $t->currency), 'count' => count($each)];
        if ($short && $due !== null && $due < $this->today && $this->still !== null) {
            $this->gap($t, "«{$t->label}» مضى موعدُها {$due}. {$this->still}، فلا يُعرف أما زالت مستحقّة");

            return;
        }
        if ($each === []) {
            if ($due === null) $this->gap($t, "«{$t->label}» بلا موعدٍ مكتوب، فلا يُعرف أحلّت");
            elseif ($due < $this->today) $this->find('not_invoiced', $t, "«{$t->label}» حلّت في {$due} ولا فاتورةَ مربوطةً بها", $want, BigDecimal::zero(), $this->since($due));

            return;
        }
        $names = implode('، ', array_column($each, 'no'));
        $same = count(array_filter($each, fn (array $x) => $x['worth']->isEqualTo($want)));
        // وما ردّه إشعارٌ دائنٌ لم يُفوتر مرّتين
        if ($same > 1 && $sum->isGreaterThan($want)) $this->find('twice', $t, "«{$t->label}» فُوترت بمبلغها كاملاً " . Counted::of($same, 'time') . ": {$names}", $want, $sum);
        elseif ($sum->isGreaterThan($want)) $this->find('above', $t, "«{$t->label}» فُوتر منها أكثرُ من مبلغها: {$names}", $want, $sum);
        elseif ($short) {
            if ($due === null) $this->gap($t, "«{$t->label}» فُوتر بعضُها، وهي بلا موعدٍ مكتوب، فلا يُعرف أتأخّر الباقي");
            elseif ($due < $this->today) $this->find('below', $t, "«{$t->label}» فُوتر منها أقلُّ من مبلغها: {$names}", $want, $sum);
        }
    }

    /** @param list<array{link: \App\Models\ContractInvoice, doc: ?FinDocument, void: ?string}> $links */
    private function price(ContractTerm $t, array $links): void
    {
        $sums = $this->sum($t, $links);
        if ($sums === null) return;
        [$sum, $each] = $sums;
        $want = BigDecimal::of((string) $t->amount);
        $this->facts[(string) $t->id] = ['invoiced' => self::money($sum, (string) $t->currency), 'count' => count($each)];
        if ($sum->isGreaterThan($want)) $this->find('price', $t, 'مجموعُ ما رُبط بالعقد من فواتير أكثرُ من سعره', $want, $sum);
    }

    /**
     * مجموعُ ما يُقابَل بالبند. وفاتورةٌ واحدةٌ لا تُعرف تُبقي المجموعَ غيرَ معروف: لا يُقال عن بعضِه إنّه الكلّ.
     *
     * @param  list<array{link: \App\Models\ContractInvoice, doc: ?FinDocument, void: ?string}>  $links
     * @return array{0: BigDecimal, 1: list<array{no: string, worth: BigDecimal}>}|null
     */
    private function sum(ContractTerm $t, array $links): ?array
    {
        $sum = BigDecimal::zero();
        $each = [];
        foreach ($links as $l) {
            if ($l['void'] !== null) continue;
            [$worth, $why] = $l['doc'] === null ? [null, 'فاتورةٌ مربوطةٌ لا تظهر لحسابك'] : TermInvoices::worth($l['doc'], $t->tax, (string) $t->currency);
            if ($worth === null) {
                $this->gap($t, "«{$t->label}»: {$why}، فلا يُقابَل بما فُوتر");

                return null;
            }
            $sum = $sum->plus($worth);
            $each[] = ['no' => (string) ($l['doc']->doc_no ?? '') ?: 'بلا رقم', 'worth' => $worth];   // رقمان متطابقان فاتورتان
        }

        return [$sum, $each];
    }

    /** @param list<ContractTerm> $prices */
    private function record(array $prices): void
    {
        if (count($prices) !== 1 || $this->c->value === null) return;
        $t = $prices[0];
        $iso = CurrencyCode::iso($this->c->currency);
        $value = BigDecimal::of((string) $this->c->value);
        if ($iso === null || $iso !== $t->currency) $this->gap($t, $iso === null ? 'عملةُ العقد في سجلّه غيرُ مكتوبةٍ أو تلتبس، فلا تُقابَل قيمتُه بنصّه' : "قيمةُ العقد في سجلّه بعملةٍ أخرى ({$iso})، فلا تُقابَل بنصّه");
        elseif ($value->isEqualTo((string) $t->amount)) return;
        elseif (self::mayBeTax($value, $t)) $this->gap($t, 'قيمةُ العقد في سجلّه غيرُ سعره في النصّ، ولا يقول السجلُّ أتدخل فيها الضريبة، فقد تكون هي الفرق');
        else $this->find('record', $t, 'القيمةُ المكتوبةُ في سجلّ العقد غيرُ سعره في النصّ', BigDecimal::of((string) $t->amount), $value);
    }

    /** أيفسّر الضريبةُ الفرقَ بين السجلّ والنصّ؟ السجلُّ أكبرُ من سعرٍ قبلها، أو أصغرُ من سعرٍ يشملها */
    private static function mayBeTax(BigDecimal $value, ContractTerm $t): bool
    {
        $price = BigDecimal::of((string) $t->amount);
        [$net, $gross] = $value->isGreaterThan($price) ? [$price, $value] : [$value, $price];

        return $net->isPositive() && $t->tax !== ($value->isGreaterThan($price) ? 'in' : 'out') && ! $gross->isGreaterThan($net->multipliedBy(self::TAX_AT_MOST));
    }

    /** @param list<ContractTerm> $prices @param list<ContractTerm> $parts */
    private function parts(array $prices, array $parts): void
    {
        foreach ($prices as $p) {
            $mine = array_values(array_filter($parts, fn (ContractTerm $t) => $t->currency === $p->currency));
            if ($mine === []) continue;
            if (array_filter($mine, fn (ContractTerm $t) => $t->tax !== $p->tax) !== []) {
                $this->gap($p, 'السعرُ والدفعاتُ لا تتّفق على الضريبة: بعضُها يقولها وبعضُها لا، فلا يُقابَل مجموعُ الدفعات بالسعر');
                continue;
            }
            $sum = BigDecimal::zero();
            foreach ($mine as $t) $sum = $sum->plus((string) $t->amount);
            if (! $sum->isEqualTo((string) $p->amount)) $this->find('parts', $p, 'مجموعُ الدفعات المكتوبة (' . Counted::of(count($mine), 'entry_line') . ') غيرُ سعر العقد', BigDecimal::of((string) $p->amount), $sum);
        }
    }

    // ── السداد والمواعيد ──

    /** @param list<ContractTerm> $credits @param list<array{link: \App\Models\ContractInvoice, doc: ?FinDocument, void: ?string}> $links */
    private function payment(array $credits, array $links): void
    {
        $t = count($credits) === 1 ? $credits[0] : null;
        foreach ($links as $l) {
            $d = $l['doc'];
            if ($d === null || $l['void'] !== null) continue;
            $said = $d->due?->toDateString();
            $day = $t === null ? $said : $d->date?->copy()->addDays((int) $t->days)->toDateString();
            if ($t !== null && $d->date === null) $this->gap($t, "{$d->doc_no} بلا تاريخ، فلا تُحسب مهلتُها");
            elseif ($t !== null && $said !== null && $said !== $day) $this->find('credit', $t, "{$d->doc_no}: استحقاقُها {$said}، وبمهلة العقد {$day}", null, null, (int) abs((int) round((strtotime($said) - strtotime((string) $day)) / 86400)));
            if ($day === null) {
                if ($t === null) $this->gap(null, "{$d->doc_no} بلا استحقاق، ولا مهلةَ مكتوبةً في بنود العقد");
                continue;
            }
            if ($day >= $this->today) continue;
            $owed = TermInvoices::owed($d);
            $iso = CurrencyCode::iso($d->currency);
            if ($owed === null || $iso === null) $this->gap($t, $owed === null ? "{$d->doc_no} حلّ سدادُها، و«المدفوع» غيرُ مكتوبٍ فيها" : "عملةُ {$d->doc_no} غيرُ معروفة، فلا يُقال ما بقي منها");
            elseif (! $owed->isZero()) $this->findings[] = ['key' => 'unpaid', 'term' => $t === null ? null : (string) $t->id, 'say' => "{$d->doc_no} حلّ سدادُها في {$day} وبقي منها", 'expected' => self::scaled(BigDecimal::of((string) $d->total), $iso),
                'actual' => self::scaled(BigDecimal::of((string) $d->total)->minus($owed), $iso), 'difference' => self::scaled($owed, $iso), 'currency' => $iso, 'days' => $this->since($day)];
        }
    }

    /** الموعدُ يُعرف أوُفي به من التزامٍ على العقد كُتب من المقطع نفسِه @param list<ContractTerm> $terms */
    private function deadlines(array $terms): void
    {
        foreach ($terms as $t) {
            $day = (string) $t->due_on?->toDateString();
            if ($day >= $this->today) continue;
            // مقطعٌ واحدٌ قد يحمل موعدين: يُطابَق التزامُه بموعده، ثم بما لا موعدَ له
            $its = array_filter($this->duties ?? [], fn (ContractObligation $o) => Passage::tidy((string) $o->source) === (string) $t->quote);
            $on = array_filter($its, fn (ContractObligation $o) => $o->due?->toDateString() === $day) ?: array_filter($its, fn (ContractObligation $o) => $o->due === null);
            $open = array_values(array_filter($on, fn (ContractObligation $o) => ! in_array($o->status, ['مكتمل', 'ملغي'], true)));
            if ($on !== [] && $open === []) continue;
            if ($on === []) $this->gap($t, "«{$t->label}» مضى موعدُه {$day}، ولا يُعرف أوُفي به: لا التزامَ على العقد من هذا المقطع بهذا الموعد");
            elseif (count($open) < count($on)) $this->gap($t, "«{$t->label}» مضى موعدُه {$day}، وعلى العقد منه التزاماتٌ لا تتّفق: بعضُها تمّ وبعضُها لا");
            elseif ($this->still !== null) $this->gap($t, "«{$t->label}» مضى موعدُه {$day}. {$this->still}، فلا يُعرف أما زال مستحقّاً");
            else $this->find('late', $t, "«{$t->label}» كان موعدُه {$day}، والتزامُه «{$open[0]->status}»", null, null, $this->since($day));
        }
    }

    // ── الشكل ──

    private function find(string $key, ContractTerm $t, string $say, ?BigDecimal $want, ?BigDecimal $got, ?int $days = null): void
    {
        $cur = $want === null ? null : (string) $t->currency;
        $this->findings[] = ['key' => $key, 'term' => (string) $t->id, 'say' => $say, 'expected' => $want === null ? null : self::scaled($want, (string) $cur), 'actual' => $got === null ? null : self::scaled($got, (string) $cur),
            'difference' => $want === null || $got === null ? null : self::scaled($got->minus($want)->abs(), (string) $cur), 'currency' => $cur, 'days' => $days];
    }

    private function gap(?ContractTerm $t, string $say): void
    {
        $this->gaps[] = ['term' => $t === null ? null : (string) $t->id, 'say' => $say];
    }

    private function since(string $day): int
    {
        return (int) round((strtotime($this->today) - strtotime($day)) / 86400);
    }

    /** بمنازل عملته، وما زاد عليها لا يُقصّ */
    private static function scaled(BigDecimal $n, string $iso): string
    {
        $n = $n->strippedOfTrailingZeros();

        return (string) $n->toScale(max($n->getScale(), CurrencyCode::decimals($iso)), RoundingMode::UNNECESSARY);
    }

    public static function money(BigDecimal|string $n, string $iso): string
    {
        return Money::group(self::scaled(BigDecimal::of($n), $iso)) . ' ' . CurrencyCode::label($iso);
    }

    /** @return array{id: string, no: string, day: ?string, due: ?string, state: string, total: string, url: ?string} */
    public static function doc(FinDocument $d): array
    {
        $iso = CurrencyCode::iso($d->currency);

        return ['id' => (string) $d->id, 'no' => (string) $d->doc_no ?: 'بلا رقم', 'day' => $d->date?->toDateString(), 'due' => $d->due?->toDateString(), 'state' => (string) $d->state,
            'total' => $iso === null ? Money::group((string) $d->total) . ' ' . ($d->currency ?: 'بلا عملة') : self::money((string) $d->total, $iso), 'url' => $d->trashed() ? null : route('m.show', ['fin', $d->id])];
    }
}
