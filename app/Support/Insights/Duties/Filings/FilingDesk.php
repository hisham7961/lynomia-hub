<?php

namespace App\Support\Insights\Duties\Filings;

use App\Models\Attachment;
use App\Models\ComplianceFiling;
use App\Models\ComplianceItem;
use App\Models\EvidenceLink;
use App\Models\User;
use App\Support\Collaboration\AttachmentService;
use App\Support\Documents\DocumentPolicy;
use App\Support\Insights\Duties\Proof;
use App\Support\Law\EntityScope;
use App\Support\Platform\Approvals\ApprovalWords;
use App\Support\Platform\SchemaCache;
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
            // وما قُدّم عن شركةٍ كان لها السجلُّ لا يسدّ هذه ولا يُقال لها
            $over = ComplianceFiling::where('item_id', $i->id)->where('company_id', $i->company_id)->where('state', '!=', 'dropped')->whereDate('period_from', '<=', $to)->whereDate('period_to', '>=', $from)->orderBy('id')->get()->get(0);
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
            $f->update(self::as($i, $f) + ['state' => 'waiting', 'prepared_by' => $u->id, 'prepared_at' => now(), 'hands' => self::hands($f, $u), 'returned_why' => null]);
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
            array_filter(['title', 'kind', 'authority', 'refNo', 'due'], fn (string $k) => hub_field_mode($u, ComplianceItem::MODULE, $k) === 'hide') !== [] => 'في السجلّ ما لا يظهر لحسابك، فلا تعتمد ما لا تقرؤه.',
            FilingBook::veiled($f, self::seesPrivate($u, $f)) => 'كتبه من يرى بياناتٍ خاصّةً لا تظهر لحسابك، فلا تعتمد ما لا تقرؤه.',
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
            $f->update(self::as($i, $f) + ['state' => 'approved', 'decided_by' => $u->id, 'decided_at' => now(), 'digest' => FilingBook::digest($f, $i)]);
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

    /** لماذا لا يُسجَّل تقديمُ ما اعتُمد؟ ما يُقدَّم هو ما اعتُمد بعينه، وما زال قائماً. وما تغيّر يحتاج قراراً جديداً */
    public static function whyNotRecord(User $u, ComplianceFiling $f, ComplianceItem $i): ?string
    {
        $no = FilingBook::unfounded($u, $f);

        return match (true) {
            $no !== null => $no,
            ! hash_equals((string) $f->digest, FilingBook::digest($f, $i)) => 'تغيّر ما اعتُمد أو ورقتُه. أعده إلى الإعداد ليُعتمد كما صار.',
            default => null,
        };
    }

    /**
     * قدّمه إنسانٌ عند الجهة: يومُه ورقمُه وإيصالُه دليلاً على السجلّ. ومعه الموعدُ القادمُ إن كُتب، فلا تقويمَ ثانياً.
     *
     * @param  array<string, mixed>  $in  filed_on · reference · next_due · shared_why
     */
    public static function record(User $u, ComplianceFiling $f, UploadedFile $receipt, array $in): ComplianceFiling
    {
        return self::onFiling($u, $f, function (ComplianceFiling $f, ComplianceItem $i) use ($u, $receipt, $in) {
            self::mayWrite($u, $i);
            abort_unless(TwoPeople::isPerson($u), 403, 'يسجّل التقديمَ من قدّمه');
            self::refuse($f->state === 'filed', 'do', 'سُجّل تقديمُه من قبل.');
            self::refuse($f->state !== 'approved', 'do', 'يُعتمد أولاً ثم يُقدَّم.');
            self::refuse(($no = self::whyNotRecord($u, $f, $i)) !== null, 'do', (string) $no);
            $on = self::day($in, 'filed_on', 'يومَ التقديم');
            self::refuse($on > today()->toDateString(), 'filed_on', 'يومُ التقديم لم يأتِ بعد.');
            self::refuse($on < (string) $f->decided_at?->toDateString(), 'filed_on', 'يومُ التقديم قبل يوم اعتماده (' . $f->decided_at?->toDateString() . ').');
            $next = trim(hub_str($in['next_due'] ?? null));
            if ($next !== '') self::refuse(($next = self::day($in, 'next_due', 'الموعدَ القادم')) <= today()->toDateString(), 'next_due', 'الموعدُ القادمُ يومٌ لم يأتِ بعد.');
            $due = $i->due?->toDateString();
            $e = self::receipt($u, $i, $f, $receipt, $on, $next === '' ? null : $next, $in);
            $f->update($e + ['state' => 'filed', 'open_key' => null, 'filed_on' => $on, 'filed_by' => $u->id, 'recorded_at' => now(), 'reference' => hub_fit(trim(hub_str($in['reference'] ?? null)), 120) ?: null, 'due_was' => $f->amends_id === null ? $due : null]);
            self::log($i, 'سُجّل تقديمُ الفترة ' . $f->period() . ' في ' . $on);

            return $f;
        });
    }

    /** إيصالٌ بديلٌ لما سقط إيصالُه. والقائمُ لا يُبدَّل @param array<string, mixed> $in shared_why */
    public static function replaceReceipt(User $u, ComplianceFiling $f, UploadedFile $receipt, array $in = []): ComplianceFiling
    {
        return self::onFiling($u, $f, function (ComplianceFiling $f, ComplianceItem $i) use ($u, $receipt, $in) {
            self::mayWrite($u, $i);
            self::refuse($f->state !== 'filed', 'do', 'لم يُسجَّل تقديمُه بعد.');
            foreach (Proof::of(ComplianceItem::MODULE, [$f->item_id])[$f->item_id] as $p) self::refuse($p['id'] === $f->receipt_id && $p['stands'], 'do', 'إيصالُه محفوظٌ وقائم.');
            $f->update(self::receipt($u, $i, $f, $receipt, (string) $f->filed_on?->toDateString(), null, $in));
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

    /** وما نُقل سجلُّه إلى شركةٍ أخرى أو حُذف يتركه من يكتب تقديماتِ شركته، ولو لم يعد السجلُّ يظهر له */
    public static function drop(User $u, ComplianceFiling $f, string $why): ComplianceFiling
    {
        $moved = FilingBook::leavesMoved($u, $f);
        $do = function (ComplianceFiling $f, ComplianceItem $i) use ($u, $why, $moved) {
            if (! $moved) self::mayWrite($u, $i);
            self::refuse(! $f->isOpen(), 'do', 'ما سُجّل تقديمُه لا يُترك.');
            $f->update(['state' => 'dropped', 'open_key' => null, 'ended_by' => $u->id, 'ended_at' => now(), 'end_reason' => self::word($why, 'why', 'لماذا يُترك')]);
            self::log($i, 'تُرك تقديمُ الفترة ' . $f->period(), $f->end_reason, $f->company_id);

            return $f;
        };
        if (! $moved) return self::onFiling($u, $f, $do);

        return DB::transaction(function () use ($u, $f, $do) {
            ComplianceItem::withTrashed()->whereKey($f->item_id)->lockForUpdate()->value('id');
            $now = ComplianceFiling::findOrFail($f->id);
            abort_unless(FilingBook::leavesMoved($u, $now), 404);

            // سجلٌّ لم يبقَ منه شيء: يُترك تقديمُه بما حُفظ معه
            return $do($now, ComplianceItem::withTrashed()->find($now->item_id) ?? (new ComplianceItem)->forceFill(['id' => $now->item_id]));
        });
    }

    /** أيُحذف السجلُّ وعليه تقديمٌ اعتُمد أو سُجّل؟ ما قُدّم يبقى سجلُّه، وما اعتُمد يُنهى أولاً */
    public static function mayDeleteRecord(ComplianceItem $i): void
    {
        if (! SchemaCache::hasTable('compliance_filings')) return;
        $on = ComplianceFiling::where('item_id', $i->id)->whereIn('state', ['approved', 'filed'])->when(! $i->isForceDeleting(), fn ($q) => $q->where('company_id', $i->company_id))->orderBy('id')->pluck('state');
        self::refuse($on->contains('filed'), 'title', 'سُجّل على هذا الالتزام تقديمٌ لجهةٍ بإيصاله، فلا يُحذف. وإن انتهى الالتزامُ فغيّر حالتَه أو أرشفه.');
        self::refuse($on->isNotEmpty(), 'title', 'على هذا الالتزام تقديمٌ معتمدٌ لم يُسجَّل، فلا يُحذف. سجّل إيصالَه أو اتركه بسببه من «ما يُقدَّم للجهة» في صفحته، ثم احذفه.');
    }

    // ── ما تحته ──

    private static function fresh(User $u, ComplianceItem $i, string $entity, string $from, string $to): ComplianceFiling
    {
        $no = 1 + (int) ComplianceFiling::where('item_id', $i->id)->where('company_id', $i->company_id)->whereDate('period_from', $from)->whereDate('period_to', $to)->max('no');

        return new ComplianceFiling(['item_id' => $i->id, 'company_id' => $i->company_id, 'legal_entity_id' => $entity, 'period_from' => $from, 'period_to' => $to, 'no' => $no, 'open_key' => self::key($i), 'created_by' => $u->id]);
    }

    private static function key(ComplianceItem $i): string
    {
        return $i->id . ':' . $i->company_id;
    }

    /** السجلُّ كما هو الآن، يبقى مع التقديم @return array<string, mixed> */
    private static function as(ComplianceItem $i, ComplianceFiling $f): array
    {
        return ['title_was' => hub_fit((string) $i->title, 300), 'authority_was' => $i->authority === null ? null : hub_fit((string) $i->authority, 200), 'due_was' => $f->amends_id === null ? $i->due?->toDateString() : null];
    }

    private static function seesPrivate(User $u, ComplianceFiling $f): bool
    {
        return in_array($f->legal_entity_id, EntityScope::privateIds($u), true);
    }

    private static function free(ComplianceItem $i): void
    {
        self::refuse(ComplianceFiling::where('open_key', self::key($i))->exists(), 'do', 'على هذا السجلّ تقديمٌ لم يُسجَّل بعد. أكمله أو اتركه أولاً.');
    }

    /** @param array<string, mixed> $in */
    private static function fill(User $u, ComplianceItem $i, ComplianceFiling $f, array $in, ?UploadedFile $paper): void
    {
        $by = hub_str($in['basis'] ?? null);
        self::refuse(! in_array($by, ['rule', 'person'], true), 'basis', 'اختر بقول من يُقدَّم: قاعدةٌ معتمدةٌ أو شخصٌ مسمّى.');
        $version = $by === 'rule' ? hub_str($in['version'] ?? null) : null;
        self::refuse($version !== null && ! isset(FilingBook::applying($u, (string) $i->company_id, $f->day())[$version]), 'version', 'اختر قاعدةً معتمدةً تنطبق على الكيان في هذه الفترة. وإن لم تكن فاكتب من قال به.');
        // ما كُتب ولا يظهر لمن يعدّله لا يمحوه تركُه فارغاً
        $sees = self::seesPrivate($u, $f);
        $kept = false;
        $typed = function (string $k) use ($in, $f, $sees, &$kept): string {
            $v = trim(hub_str($in[$k] ?? null));
            if ($v !== '' || ! FilingBook::veiled($f, $sees) || blank($f->$k)) return $v;
            $kept = true;

            return (string) $f->$k;
        };
        $f->fill(self::undecided() + self::as($i, $f) + ['state' => 'draft', 'basis' => $by, 'rule_version_id' => $version, 'said_by' => $version === null ? self::word($typed('said_by'), 'said_by', 'من قال به وصفتَه', 200) : null,
            'said_where' => $version === null ? self::word($typed('said_where'), 'said_where', 'أين قاله ومتى', 300) : null, 'summary' => hub_fit($typed('summary'), 4000) ?: null, 'hands' => self::hands($f, $u)]);
        // كلامُ من يرى الخاصَّ قد يحمله: يُحجب عمّن لا يراه، إلا أن يقول كاتبُه إنّه خالٍ منه
        $f->said_private = $kept || ($sees && hub_str($in['nothing_private'] ?? null) !== '1');
        // وورقتُه مثلُ كلامه. ومن لا يرى الخاصَّ لا يفتح بقوله ورقةً ليست منه
        $shut = $sees && $f->said_private;
        if ($paper !== null) {
            [$a] = AttachmentService::attach(ComplianceItem::MODULE, (string) $i->id, [$paper], ['note' => 'ما سيُقدَّم للجهة']);
            $f->fill(['paper_id' => $a->id, 'paper_print' => $a->checksum]);
        }
        $f->save();
        if ($f->paper_id !== null && ($sees || $paper !== null)) FilingPapers::keep($f, $f->paper_id, $shut);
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

    /** @param array<string, mixed> $in shared_why @return array{receipt_id: string, shared_why: ?string} */
    private static function receipt(User $u, ComplianceItem $i, ComplianceFiling $f, UploadedFile $file, string $on, ?string $next, array $in): array
    {
        $print = (string) hash_file('sha256', $file->getRealPath());
        self::refuse($print === $f->paper_print, 'file', 'هذه الورقةُ التي قُدّمت لا إيصالُها. ارفع ما أعطته الجهة.');
        // إيصالٌ واحدٌ لالتزامين يقوله إنسان. والقفلُ على الشركة ثم قراءةُ آخرِ ما حُفظ: تسجيلان معاً يُقرآن واحداً بعد الآخر
        DB::table('companies')->where('id', $f->company_id)->lockForUpdate()->value('id');
        $shared = EvidenceLink::where('module', ComplianceItem::MODULE)->where('record_id', '!=', $i->id)->where('source_module', 'attachments')->where('source_value', $print)->whereNull('withdrawn_at')->orderBy('id')->sharedLock()->get(['id', 'record_id', 'source_id']);
        // ما قُدّم به عن هذه الشركة ولو نُقل سجلُّه، لا ما قُدّم به عن غيرها ولو صار سجلُّه هنا
        $of = FilingPapers::companies($shared->pluck('source_id')->map('strval')->all());
        $here = ComplianceItem::withTrashed()->whereIn('id', $shared->pluck('record_id')->unique()->values())->where('company_id', $f->company_id)->orderBy('id')->pluck('id')->flip();
        $shared = $shared->contains(fn (EvidenceLink $e) => isset($of[(string) $e->source_id]) ? $of[(string) $e->source_id] === $f->company_id : isset($here[$e->record_id]));
        $why = trim(hub_str($in['shared_why'] ?? null));
        self::refuse($shared && mb_strlen($why) < 5, 'file', 'هذا الملفُّ نفسُه إيصالُ التزامٍ آخر. إن كانت الجهةُ أعطت إيصالاً واحداً للاثنين فاكتب ذلك في خانته وارفعه ثانيةً.');
        if ($shared) self::log($i, 'إيصالٌ واحدٌ لالتزامين، بقول من سجّله', $why);

        $e = Proof::upload($u, ComplianceItem::MODULE, $i, $file, ['issued_at' => $on, 'note' => 'إيصالُ الجهة', 'next_due' => $next]);
        FilingPapers::keep($f, (string) $e->source_id, self::seesPrivate($u, $f) && ($f->said_private || FilingPapers::isPrivate($f->paper_id)));

        return ['receipt_id' => (string) $e->id, 'shared_why' => $shared ? hub_fit($why, 500) : null];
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

    private static function log(ComplianceItem $i, string $what, ?string $reason = null, ?string $company = null): void
    {
        hub_audit(self::AUDIT, ComplianceItem::MODULE, (string) $i->id, $what, ['company_id' => $company ?? $i->company_id] + ($reason === null ? [] : ['reason' => $reason]));
    }

    private static function refuse(bool $when, string $field, string $why): void
    {
        if ($when) throw ValidationException::withMessages([$field => $why]);
    }
}
