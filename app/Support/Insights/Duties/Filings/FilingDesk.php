<?php

namespace App\Support\Insights\Duties\Filings;

use App\Models\Attachment;
use App\Models\ComplianceFiling;
use App\Models\ComplianceItem;
use App\Models\User;
use App\Support\Collaboration\AttachmentService;
use App\Support\Documents\DocumentPolicy;
use App\Support\Insights\Duties\Proof;
use App\Support\Law\EntityScope;
use App\Support\Platform\Approvals\ApprovalWords;
use App\Support\Platform\TwoPeople;
use App\Support\Security\StepUp;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Legal/Filings/{FilingDecision,FilingSubmissions}.php
 *
 * التقديمُ من إعداده إلى إيصاله. يعتمده من لم يكتب فيه، وعلى ما قرأه بعينه: أيُّ تعديلٍ بعد القرار يعيده إلى الإعداد. ثم يقدّمه إنسانٌ خارج
 * النظام ويسجّل يومَه وإيصالَه. ولا يصير «قُدّم» بلا قرارٍ وإيصال.
 */
final class FilingDesk
{
    public const AUDIT = 'تقديم لجهة';

    /** @param array<string, mixed> $in from · to · basis · version · said_by · said_where · summary */
    public static function open(User $u, string $itemId, array $in, ?UploadedFile $paper = null): ComplianceFiling
    {
        return self::onItem($u, $itemId, function (ComplianceItem $i) use ($u, $in, $paper) {
            self::mayWrite($u, $i);
            $e = EntityScope::forCompany($u, (string) $i->company_id);
            self::refuse($e === null, 'from', 'لا كيانَ قانونيّاً متحقَّقاً منه لهذه الشركة يظهر لحسابك. يُربط من الملف القانوني أولاً.');
            [$from, $to] = [self::day($in, 'from', 'أوّلَ الفترة'), self::day($in, 'to', 'آخرَ الفترة')];
            self::refuse($to < $from, 'to', 'آخرُ الفترة قبل أوّلها.');
            self::free($i);
            // فترةٌ قُدّم عنها لا يُفتح عنها غيرُها: يُصحَّح ما قُدّم
            $over = ComplianceFiling::where('item_id', $i->id)->where('state', '!=', 'dropped')->whereDate('period_from', '<=', $to)->whereDate('period_to', '>=', $from)->orderBy('id')->get()->get(0);
            self::refuse($over !== null, 'from', 'قُدّم عن فترةٍ تشمل هذه الأيام: ' . $over?->period() . '. إن كان فيه خطأٌ فافتح تصحيحاً له.');
            $f = self::fresh($u, $i, (string) $e?->id, $from, $to);
            self::fill($u, $i, $f, $in, $paper);
            self::log($i, 'فُتح تقديمُ الفترة ' . $f->period());

            return $f;
        });
    }

    /** تصحيحُ ما قُدّم: تقديمٌ آخرُ للفترة نفسِها، ويبقى الأوّلُ كما هو @param array<string, mixed> $in */
    public static function amend(User $u, ComplianceFiling $of, array $in, ?UploadedFile $paper = null): ComplianceFiling
    {
        return self::onFiling($u, $of, function (ComplianceFiling $was, ComplianceItem $i) use ($u, $in, $paper) {
            self::mayWrite($u, $i);
            self::refuse($was->state !== 'filed', 'do', 'يُصحَّح ما قُدّم وحدَه.');
            self::free($i);
            $f = self::fresh($u, $i, $was->legal_entity_id, $was->period_from->toDateString(), $was->period_to->toDateString());
            $f->amends_id = $was->id;
            self::fill($u, $i, $f, $in, $paper);
            self::log($i, 'فُتح تصحيحٌ لتقديم الفترة ' . $f->period());

            return $f;
        });
    }

    /** أيُّ كتابةٍ تسقط ما قُرّر @param array<string, mixed> $in */
    public static function write(User $u, ComplianceFiling $f, array $in, ?UploadedFile $paper = null): ComplianceFiling
    {
        return self::onFiling($u, $f, function (ComplianceFiling $f, ComplianceItem $i) use ($u, $in, $paper) {
            self::mayWrite($u, $i);
            self::refuse(! $f->isOpen(), 'do', 'ما سُجّل تقديمُه أو تُرك لا يُعدَّل.');
            $was = $f->state;
            self::fill($u, $i, $f, $in, $paper);
            self::log($i, 'عُدّل تقديمُ الفترة ' . $f->period() . ($was === 'approved' ? '، فسقط اعتمادُه' : ''));

            return $f;
        });
    }

    /** ما ينقصه ليُرسل للقرار @return list<string> */
    public static function lacks(ComplianceFiling $f, ComplianceItem $i): array
    {
        return array_values(array_filter([
            $i->due === null && $f->amends_id === null ? 'موعدُه: يُكتب في السجلّ' : null,
            blank($f->summary) ? 'ما الذي يُقدَّم' : null,
            self::paper($f) === null ? 'الورقةُ التي ستُقدَّم' : null,
        ]));
    }

    private static function paper(ComplianceFiling $f): ?Attachment
    {
        return $f->paper_id === null ? null : Attachment::query()->where('module', ComplianceItem::MODULE)->where('record_id', $f->item_id)->where('checksum', $f->paper_print)->whereKey($f->paper_id)->get()->get(0);
    }

    public static function send(User $u, ComplianceFiling $f): ComplianceFiling
    {
        return self::onFiling($u, $f, function (ComplianceFiling $f, ComplianceItem $i) use ($u) {
            self::mayWrite($u, $i);
            self::refuse($f->state !== 'draft', 'do', 'أُرسل من قبل.');
            self::refuse(($l = self::lacks($f, $i)) !== [], 'do', 'ينقصه: ' . implode('، ', $l) . '.');
            self::refuse(($no = FilingBook::unfounded($u, $f)) !== null, 'do', (string) $no);
            $f->update(['state' => 'waiting', 'prepared_by' => $u->id, 'prepared_at' => now(), 'hands' => self::hands($f, $u), 'returned_why' => null]);
            self::log($i, 'أُرسل للقرار تقديمُ الفترة ' . $f->period());

            return $f;
        });
    }

    /** لماذا لا يعتمده هذا الحساب؟ null = يعتمده. والمالكُ وحدَه يعتمد ما أعدّه، ويُكتب ذلك في التدقيق */
    public static function whyNotApprove(User $u, ComplianceFiling $f, ComplianceItem $i): ?string
    {
        $hands = array_values(array_unique(array_filter([(string) $f->created_by, (string) $f->prepared_by, ...(array) $f->hands])));
        $paper = self::paper($f);

        return match (true) {
            ! TwoPeople::isPerson($u) || ! FilingBook::decides($u, $i) => 'يقرّره حاملُ «اعتماد الطلبات» في سجل الامتثال.',
            $f->state !== 'waiting' => 'لا يُعتمد إلا ما أُرسل للقرار.',
            ! hub_is_owner($u) && in_array((string) $u->id, $hands, true) => 'كتبتَ فيه، فيعتمده غيرُك.',
            ($one = TwoPeople::oneOf($u, $hands)) !== null => ApprovalWords::of($one),
            array_filter(['title', 'authority', 'due'], fn (string $k) => hub_field_mode($u, ComplianceItem::MODULE, $k) === 'hide') !== [] => 'في السجلّ ما لا يظهر لحسابك، فلا تعتمد ما لا تقرؤه.',
            $paper === null => 'حُذفت الورقةُ التي ستُقدَّم أو تبدّلت. يُعاد إلى من أعدّه.',
            ! DocumentPolicy::listable($u, $paper) => 'الورقةُ التي ستُقدَّم لا تُفتح لحسابك، فلا تعتمدها.',
            default => FilingBook::unfounded($u, $f),
        };
    }

    public static function approve(User $u, ComplianceFiling $f, string $seen): ComplianceFiling
    {
        return self::onFiling($u, $f, function (ComplianceFiling $f, ComplianceItem $i) use ($u, $seen) {
            abort_unless(FilingBook::decides($u, $i), 403, 'يقرّره حاملُ «اعتماد الطلبات» في سجل الامتثال');
            self::refuse(($why = self::whyNotApprove($u, $f, $i)) !== null, 'do', (string) $why);
            self::refuse(($l = self::lacks($f, $i)) !== [], 'do', 'ينقصه: ' . implode('، ', $l) . '.');
            self::refuse(! hash_equals(FilingBook::seen($f, $i), $seen), 'do', 'تغيّر ما يُعتمد منذ فتحتَ الصفحة. اقرأه من جديدٍ ثم اعتمد.');
            StepUp::demand('action:compliance:filing_approve');
            $f->update(['state' => 'approved', 'decided_by' => $u->id, 'decided_at' => now(), 'digest' => FilingBook::digest($f)]);
            self::log($i, 'اعتُمد تقديمُ الفترة ' . $f->period());
            TwoPeople::recordOwner($u, ComplianceItem::MODULE, $i, 'اعتُمد تقديمُ الفترة ' . $f->period(), array_values(array_filter([(string) $f->created_by, ...(array) $f->hands])));

            return $f;
        });
    }

    /** يعيده بسببه من يقرّر، أو من كتبه ليصحّحه */
    public static function giveBack(User $u, ComplianceFiling $f, string $why): ComplianceFiling
    {
        return self::onFiling($u, $f, function (ComplianceFiling $f, ComplianceItem $i) use ($u, $why) {
            abort_unless(FilingBook::decides($u, $i) || FilingBook::writes($u, $i), 403, 'يعيده من يقرّره أو من يعدّه');
            self::refuse(! in_array($f->state, ['waiting', 'approved'], true), 'do', 'ليس بانتظار قرارٍ ولا تقديم.');
            $f->update(self::undecided() + ['state' => 'draft', 'returned_why' => self::word($why, 'why', 'لماذا يُعاد')]);
            self::log($i, 'أُعيد تقديمُ الفترة ' . $f->period(), $f->returned_why);

            return $f;
        });
    }

    /**
     * قدّمه إنسانٌ عند الجهة: يومُه ورقمُه وإيصالُه دليلاً على السجلّ. ومعه الموعدُ القادمُ إن كُتب، فلا تقويمَ ثانياً.
     *
     * @param  array<string, mixed>  $in  filed_on · reference · next_due
     */
    public static function record(User $u, ComplianceFiling $f, UploadedFile $receipt, array $in): ComplianceFiling
    {
        return self::onFiling($u, $f, function (ComplianceFiling $f, ComplianceItem $i) use ($u, $receipt, $in) {
            self::mayWrite($u, $i);
            abort_unless(TwoPeople::isPerson($u), 403, 'يسجّل التقديمَ من قدّمه');
            self::refuse($f->state === 'filed', 'do', 'سُجّل تقديمُه من قبل.');
            self::refuse($f->state !== 'approved', 'do', 'يُعتمد أولاً ثم يُقدَّم.');
            self::refuse(! hash_equals((string) $f->digest, FilingBook::digest($f)), 'do', 'تغيّر ما اعتُمد أو ورقتُه. أعده إلى الإعداد ليُعتمد كما صار.');
            $on = self::day($in, 'filed_on', 'يومَ التقديم');
            self::refuse($on > today()->toDateString(), 'filed_on', 'يومُ التقديم لم يأتِ بعد.');
            self::refuse($on < (string) $f->decided_at?->toDateString(), 'filed_on', 'يومُ التقديم قبل يوم اعتماده (' . $f->decided_at?->toDateString() . ').');
            $next = trim(hub_str($in['next_due'] ?? null));
            if ($next !== '') self::refuse(($next = self::day($in, 'next_due', 'الموعدَ القادم')) <= today()->toDateString(), 'next_due', 'الموعدُ القادمُ يومٌ لم يأتِ بعد.');
            $due = $i->due?->toDateString();
            $e = self::receipt($u, $i, $f, $receipt, $on, $next === '' ? null : $next);
            $f->update(['state' => 'filed', 'open_key' => null, 'filed_on' => $on, 'filed_by' => $u->id, 'recorded_at' => now(), 'reference' => hub_fit(trim(hub_str($in['reference'] ?? null)), 120) ?: null, 'receipt_id' => $e, 'due_was' => $f->amends_id === null ? $due : null]);
            self::log($i, 'سُجّل تقديمُ الفترة ' . $f->period() . ' في ' . $on);

            return $f;
        });
    }

    /** إيصالٌ بديلٌ لما سقط إيصالُه. والقائمُ لا يُبدَّل */
    public static function replaceReceipt(User $u, ComplianceFiling $f, UploadedFile $receipt): ComplianceFiling
    {
        return self::onFiling($u, $f, function (ComplianceFiling $f, ComplianceItem $i) use ($u, $receipt) {
            self::mayWrite($u, $i);
            self::refuse($f->state !== 'filed', 'do', 'لم يُسجَّل تقديمُه بعد.');
            foreach (Proof::of(ComplianceItem::MODULE, [$f->item_id])[$f->item_id] as $p) self::refuse($p['id'] === $f->receipt_id && $p['stands'], 'do', 'إيصالُه محفوظٌ وقائم.');
            $f->update(['receipt_id' => self::receipt($u, $i, $f, $receipt, (string) $f->filed_on?->toDateString(), null)]);
            self::log($i, 'رُفع إيصالٌ بديلٌ لتقديم الفترة ' . $f->period());

            return $f;
        });
    }

    /** ما قالته الجهة، بمصدره @param array<string, mixed> $in result · result_on · result_note */
    public static function answered(User $u, ComplianceFiling $f, array $in): ComplianceFiling
    {
        return self::onFiling($u, $f, function (ComplianceFiling $f, ComplianceItem $i) use ($u, $in) {
            self::mayWrite($u, $i);
            self::refuse($f->state !== 'filed', 'do', 'لم يُسجَّل تقديمُه بعد.');
            self::refuse($f->result !== null, 'result', 'كُتب جوابُ الجهة من قبل.');
            self::refuse(! isset(ComplianceFiling::RESULTS[$r = hub_str($in['result'] ?? null)]), 'result', 'اختر ما قالته الجهة.');
            $on = self::day($in, 'result_on', 'يومَ جوابها');
            self::refuse($on > today()->toDateString() || $on < (string) $f->filed_on?->toDateString(), 'result_on', 'يومُ الجواب بين يوم التقديم واليوم.');
            $f->update(['result' => $r, 'result_on' => $on, 'result_by' => $u->id, 'result_note' => self::word(hub_str($in['result_note'] ?? null), 'result_note', 'كيف عرفتَ جوابَها')]);
            self::log($i, ComplianceFiling::RESULTS[$r] . ': تقديمُ الفترة ' . $f->period());

            return $f;
        });
    }

    public static function drop(User $u, ComplianceFiling $f, string $why): ComplianceFiling
    {
        return self::onFiling($u, $f, function (ComplianceFiling $f, ComplianceItem $i) use ($u, $why) {
            self::mayWrite($u, $i);
            self::refuse(! $f->isOpen(), 'do', 'ما سُجّل تقديمُه لا يُترك.');
            $f->update(['state' => 'dropped', 'open_key' => null, 'ended_by' => $u->id, 'ended_at' => now(), 'end_reason' => self::word($why, 'why', 'لماذا يُترك')]);
            self::log($i, 'تُرك تقديمُ الفترة ' . $f->period(), $f->end_reason);

            return $f;
        });
    }

    // ── ما تحته ──

    private static function fresh(User $u, ComplianceItem $i, string $entity, string $from, string $to): ComplianceFiling
    {
        $no = 1 + (int) ComplianceFiling::where('item_id', $i->id)->whereDate('period_from', $from)->whereDate('period_to', $to)->max('no');

        return new ComplianceFiling(['item_id' => $i->id, 'company_id' => $i->company_id, 'legal_entity_id' => $entity, 'period_from' => $from, 'period_to' => $to, 'no' => $no, 'open_key' => $i->id, 'created_by' => $u->id]);
    }

    private static function free(ComplianceItem $i): void
    {
        self::refuse(ComplianceFiling::where('open_key', $i->id)->exists(), 'do', 'على هذا السجلّ تقديمٌ لم يُسجَّل بعد. أكمله أو اتركه أولاً.');
    }

    /** @param array<string, mixed> $in */
    private static function fill(User $u, ComplianceItem $i, ComplianceFiling $f, array $in, ?UploadedFile $paper): void
    {
        $by = hub_str($in['basis'] ?? null);
        self::refuse(! in_array($by, ['rule', 'person'], true), 'basis', 'اختر بقول من يُقدَّم: قاعدةٌ معتمدةٌ أو شخصٌ مسمّى.');
        $version = $by === 'rule' ? hub_str($in['version'] ?? null) : null;
        self::refuse($version !== null && ! isset(FilingBook::applying($u, (string) $i->company_id, $f->day())[$version]), 'version', 'اختر قاعدةً معتمدةً تنطبق على الكيان في هذه الفترة. وإن لم تكن فاكتب من قال به.');
        $f->fill(self::undecided() + ['state' => 'draft', 'basis' => $by, 'rule_version_id' => $version, 'said_by' => $version === null ? self::word(hub_str($in['said_by'] ?? null), 'said_by', 'من قال به وصفتَه', 200) : null,
            'said_where' => $version === null ? self::word(hub_str($in['said_where'] ?? null), 'said_where', 'أين قاله ومتى', 300) : null, 'summary' => hub_fit(trim(hub_str($in['summary'] ?? null)), 4000) ?: null, 'hands' => self::hands($f, $u)]);
        if ($paper !== null) {
            [$a] = AttachmentService::attach(ComplianceItem::MODULE, (string) $i->id, [$paper], ['note' => 'ما سيُقدَّم عن الفترة ' . $f->period()]);
            $f->fill(['paper_id' => $a->id, 'paper_print' => $a->checksum]);
        }
        $f->save();
    }

    /** @return array<string, null> */
    private static function undecided(): array
    {
        return array_fill_keys(['prepared_by', 'prepared_at', 'decided_by', 'decided_at', 'digest'], null);
    }

    /** @return list<string> */
    private static function hands(ComplianceFiling $f, User $u): array
    {
        return array_values(array_unique([...(array) $f->hands, (string) $u->id]));
    }

    private static function receipt(User $u, ComplianceItem $i, ComplianceFiling $f, UploadedFile $file, string $on, ?string $next): string
    {
        self::refuse(hash_file('sha256', $file->getRealPath()) === $f->paper_print, 'file', 'هذه الورقةُ التي قُدّمت لا إيصالُها. ارفع ما أعطته الجهة.');

        return (string) Proof::upload($u, ComplianceItem::MODULE, $i, $file, ['issued_at' => $on, 'note' => 'إيصالُ تقديم الفترة ' . $f->period(), 'next_due' => $next])->id;
    }

    private static function mayWrite(User $u, ComplianceItem $i): void
    {
        abort_unless(FilingBook::writes($u, $i), 403, 'يُعدّ التقديمَ ويسجّله من يعدّل سجلَّ الامتثال');
    }

    /** @param callable(ComplianceFiling, ComplianceItem): ComplianceFiling $do */
    private static function onFiling(User $u, ComplianceFiling $f, callable $do): ComplianceFiling
    {
        return self::onItem($u, $f->item_id, function (ComplianceItem $i) use ($f, $do) {
            $now = ComplianceFiling::where('item_id', $i->id)->where('company_id', $i->company_id)->whereKey($f->id)->get()->get(0);
            abort_if($now === null, 404);

            return $do($now, $i);
        });
    }

    /** القفلُ على السجلّ ثم القراءة: طلبان معاً يُقرآن واحداً بعد الآخر @param callable(ComplianceItem): ComplianceFiling $do */
    private static function onItem(User $u, string $id, callable $do): ComplianceFiling
    {
        return DB::transaction(function () use ($u, $id, $do) {
            ComplianceItem::whereKey($id)->lockForUpdate()->value('id');
            $i = FilingBook::item($u, $id);
            abort_if($i === null, 404);

            return $do($i);
        });
    }

    /** @param array<string, mixed> $in */
    private static function day(array $in, string $key, string $what): string
    {
        $v = trim(hub_str($in[$key] ?? null));
        $ok = preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) === 1 && CarbonImmutable::canBeCreatedFromFormat($v, 'Y-m-d') && CarbonImmutable::parse($v)->toDateString() === $v;
        self::refuse(! $ok, $key, "اكتب {$what}.");

        return $v;
    }

    private static function word(string $v, string $field, string $what, int $max = 500): string
    {
        $v = trim($v);
        self::refuse($v === '', $field, "اكتب {$what}.");

        return (string) hub_fit($v, $max);
    }

    private static function log(ComplianceItem $i, string $what, ?string $reason = null): void
    {
        hub_audit(self::AUDIT, ComplianceItem::MODULE, (string) $i->id, $what, ['company_id' => $i->company_id] + ($reason === null ? [] : ['reason' => $reason]));
    }

    private static function refuse(bool $when, string $field, string $why): void
    {
        if ($when) throw ValidationException::withMessages([$field => $why]);
    }
}
