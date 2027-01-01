<?php

namespace App\Support\Law\Advisers;

use App\Models\AdviserEngagement;
use App\Models\AdviserQuestion;
use App\Models\AdviserShare;
use App\Models\Attachment;
use App\Models\Company;
use App\Models\User;
use App\Support\Collaboration\AttachmentService;
use App\Support\Documents\DocumentPolicy;
use App\Support\Law\EntityScope;
use App\Support\Law\Facts\FactShape;
use App\Support\Law\LawLog;
use App\Support\Access\OneWrite;
use App\Support\Platform\TwoPeople;
use App\Support\Security\StepUp;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;

/**
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Access/Engagement.php و Domain/Legal/Advisers/*
 *
 * **ما يُسلَّم إلى مستشارٍ من خارج المنشأة، ومن قرّره.** يكتب الطلبَ حاملُ الإذن، ويعتمده حاملٌ آخرُ يقرأ كلَّ ورقةٍ فيه. وما اعتُمد
 * هو ما قُرئ (`seal`). والسحبُ والإنهاءُ من أيٍّ منهم بلا انتظار. وكلُّ كتابةٍ تقفل صفَّ الارتباط، ومثلُها فتحُ الورقة (`AdviserRoom`).
 */
final class AdviserDesk
{
    public const ASKED = 'طلب تسليم أوراق لمستشار';

    public const APPROVED = 'اعتماد تسليم أوراق لمستشار';

    public const REFUSED = 'رد تسليم أوراق لمستشار';

    public const TAKEN = 'سحب ورقة من مستشار';

    public const ENDED = 'إنهاء ارتباط مستشار';

    public const QUESTION = 'سؤال لمستشار';

    /** أيُّ فعلٍ على ورقةٍ سريةٍ مهنياً بعينها. لا يقرؤه في السجلّ إلا حاملُ إذنها (`Privilege::audits`) */
    public const HELD = 'ورقة سرية مهنياً لمستشار';

    /** أطولُ ارتباط. وما بعده بطلبٍ جديد */
    public const DAYS = 366;

    private const PAPERS = 40;

    // ── الطلب ──

    /** @param array<string, mixed> $in */
    public static function invite(User $by, string $type, string $id, array $in): AdviserEngagement
    {
        $of = AdviserScope::subject($by, $type, $id) ?? abort(404, EntityScope::GONE);
        $s = fn (string $k) => trim(hub_str($in[$k] ?? null));
        $company = count($of['companies']) === 1 ? $of['companies'][0] : $s('company');
        self::refuse(! in_array($company, $of['companies'], true), 'company', 'اختر الشركة.');
        $email = mb_strtolower($s('email'));
        [$from, $until] = [$s('from') ?: today()->toDateString(), $s('until')];
        self::refuse(mb_strlen($s('name')) < 3, 'name', 'اكتب اسمَه.');
        self::refuse(filter_var($email, FILTER_VALIDATE_EMAIL) === false || mb_strlen($email) > 190, 'email', 'اكتب بريدَه صحيحاً.');
        self::refuse(! isset(AdviserEngagement::DISCIPLINES[$s('discipline')]), 'discipline', 'اختر تخصّصه.');
        self::refuse(mb_strlen($s('title')) < 3, 'title', 'اكتب العنوانَ الذي يراه.');
        self::refuse(mb_strlen($s('purpose')) < 10, 'purpose', 'اكتب الغرض، في عشرة أحرفٍ على الأقل.');
        self::refuse(! FactShape::isDay($from) || $from < today()->toDateString(), 'from', 'البدايةُ اليومَ أو بعده.');
        self::refuse(! FactShape::isDay($until) || $until < $from, 'until', 'اكتب آخرَ يومٍ له، بعد البداية.');
        self::refuse($until > \Illuminate\Support\Carbon::parse($from)->addDays(self::DAYS - 1)->toDateString(), 'until', 'سنةٌ على الأكثر. وما بعدها بطلبٍ جديد.');
        self::mayHold($email);

        return OneWrite::run(function () use ($by, $of, $company, $email, $from, $until, $s, $in) {
            $e = AdviserEngagement::create(['company_id' => $company, 'name' => hub_fit($s('name'), 160), 'email' => $email, 'discipline' => $s('discipline'), 'subject_type' => $of['type'], 'subject_id' => $of['id'],
                'title' => hub_fit($s('title'), 200), 'purpose' => hub_fit($s('purpose'), 500), 'starts_on' => $from, 'ends_on' => $until, 'state' => 'asked', 'asked_by' => $by->id]);
            self::put($by, $e, (array) ($in['papers'] ?? []), true);
            self::trace(self::ASKED, $e, self::waiting($e, null), '، إلى ' . $until, true);

            return $e;
        });
    }

    /** أوراقٌ أخرى على ارتباطٍ قائمٍ أو ينتظر: تنتظر هي أيضاً من يعتمدها @param array<string, mixed> $papers */
    public static function add(User $by, AdviserEngagement $e, array $papers): void
    {
        self::held($by, $e, function (AdviserEngagement $e) use ($by, $papers) {
            self::refuse($e->isOver(), 'papers', 'انتهى هذا الارتباط.');
            self::trace(self::ASKED, $e, self::put($by, $e, $papers, false), '، أوراقٌ أخرى');
        });
    }

    /** @param array<string, mixed> $papers معرّفُ المرفق ⇒ {give, label, download, reason} @return Collection<int, AdviserShare> */
    private static function put(User $by, AdviserEngagement $e, array $papers, bool $fresh): Collection
    {
        $papers = array_filter($papers, fn ($p) => is_array($p) && filled($p['give'] ?? null));
        self::refuse($papers === [] && ! $fresh, 'papers', 'اختر ورقةً واحدةً على الأقل.');
        self::refuse(count($papers) > self::PAPERS, 'papers', 'أربعون ورقةً على الأكثر في المرة.');
        $mine = AdviserScope::papers($by, $e);
        $there = AdviserShare::where('engagement_id', $e->id)->whereIn('state', ['asked', 'standing'])->pluck('attachment_id')->all();
        $made = [];
        foreach ($papers as $id => $p) {
            $a = $mine[(string) $id] ?? null;
            self::refuse($a === null, 'papers', 'ورقةٌ ممّا اخترت لم تعد في أوراق هذا الموضوع. أعد فتح الصفحة.');
            $label = hub_fit(trim(hub_str($p['label'] ?? null)), 200) ?: self::name($a);
            self::refuse(in_array((string) $a->id, $there, true), 'papers', "«{$label}» عنده أو تنتظر الاعتماد.");
            $download = filled($p['download'] ?? null);
            $held = AdviserScope::isPrivileged($a);
            $reason = trim(hub_str($p['reason'] ?? null));
            $no = self::unfit($by, $a, $download);
            self::refuse($no !== null, 'papers', "«{$label}»: {$no}");
            self::refuse($held && mb_strlen($reason) < 5, 'papers', "«{$label}» سريةٌ مهنياً. اكتب لماذا تُسلَّم إليه.");
            $made[] = AdviserShare::create(['engagement_id' => $e->id, 'attachment_id' => $a->id, 'label' => $label, 'checksum' => $a->checksum, 'may_download' => $download, 'may_read' => in_array($a->mime, AttachmentService::INLINE_MIMES, true) && AdviserRoom::canMark($a), 'is_privileged' => $held,
                'reason' => $held ? hub_fit($reason, 300) : null, 'state' => 'asked', 'shared_by' => $by->id]);
        }

        return collect($made);
    }

    /** لماذا لا يسلّمها هذا الحسابُ هكذا؟ */
    private static function unfit(User $by, Attachment $a, bool $download): ?string
    {
        if (blank($a->checksum)) return 'ملفٌّ قديمٌ بلا بصمة. ارفعه من جديد ثم سلّمه.';
        if (AdviserScope::isPrivileged($a) && ! DocumentPolicy::opensPrivileged($by)) return 'لا يسلّمها حسابُك.';
        if (! DocumentPolicy::allows($by, $a, $download ? AdviserRoom::DOWNLOAD : AdviserRoom::READ)) return $download ? 'لا تملك تنزيلَها، فلا تأذن به.' : 'لا تملك قراءتَها.';
        if ($download) return null;
        if (! in_array($a->mime, AttachmentService::INLINE_MIMES, true)) return 'لا يُعرض هذا النوعُ في الصفحة. سلّمها بإذن تنزيل، أو ارفعها PDF.';

        return ! AdviserRoom::canMark($a) ? 'لا تُطبع عليها علامةٌ مائية. ارفعها PDF من إصدار 1.4، أو سلّمها بإذن تنزيل.' : null;
    }

    public static function name(Attachment $a): string
    {
        return hub_fit((string) ($a->original_name ?: 'ورقة'), 200);
    }

    // ── الاعتماد ──

    /** ما ينتظر الاعتمادَ كما هو الآن: من يعتمد يعتمد ما قرأه @param Collection<int, AdviserShare>|null $asked */
    public static function seal(AdviserEngagement $e, ?Collection $asked = null): string
    {
        $asked ??= self::waiting($e, null);

        return hash('sha256', (string) json_encode([$e->state, $e->name, $e->email, $e->discipline, $e->subject_type, $e->subject_id, $e->company_id, $e->title, $e->purpose, $e->starts_on->toDateString(), $e->ends_on->toDateString(),
            array_map(fn (AdviserShare $s): array => [$s->id, $s->attachment_id, $s->checksum, $s->label, $s->may_download, $s->is_privileged, $s->reason], $asked->sortBy('id')->values()->all())], JSON_UNESCAPED_UNICODE));
    }

    /**
     * ما ينتظر على هذا الارتباط ويعرف به هذا الحساب: ورقةٌ سريةٌ تنتظر لا يعرف بها من لا يحمل إذنَها، ولا يمسّها اعتمادُه. فإن اعتمد
     * الطلبَ بقيت هي تنتظر حاملَه. و`null` كلُّه.
     *
     * @return Collection<int, AdviserShare>
     */
    public static function waiting(AdviserEngagement $e, ?User $u): Collection
    {
        return $e->shares()->where('state', 'asked')->get()->filter(fn (AdviserShare $s) => $u === null || self::knows($u, $s))->values()->toBase();
    }

    /** لماذا لا يعتمده هذا الحساب؟ @param Collection<int, AdviserShare> $asked */
    public static function whyNot(User $u, AdviserEngagement $e, Collection $asked): ?string
    {
        if ($e->isOver()) return 'انتهى هذا الارتباط.';
        if (($no = TwoPeople::whyNot($u, self::row($e, $asked))) !== null) return $no;
        $mine = AdviserScope::papers($u, $e);
        // بلا سببٍ، وقبل أيِّ سببٍ آخر: «لا تقرؤها» و«لم تعد هنا» و«صارت سرية» جوابٌ واحد
        foreach ($asked as $s) if (! isset($mine[(string) $s->attachment_id]) || ! self::knows($u, $s)) return 'لا يعتمده حسابُك: يعتمده من يقرأ كلَّ ورقةٍ فيه.';
        foreach ($asked as $s) {
            $a = $mine[(string) $s->attachment_id];
            if ((string) $a->checksum !== (string) $s->checksum || AdviserScope::isPrivileged($a) !== $s->is_privileged) return "تغيّرت «{$s->label}» بعد أن كُتب الطلب. رُدّه ليُكتب من جديد.";
            if (($no = self::unfit($u, $a, $s->may_download)) !== null) return "«{$s->label}»: {$no}";
        }

        return null;
    }

    /** أصحابُ الطلب كما يقرؤهم `TwoPeople`: من دعا ومن سلّم @param Collection<int, AdviserShare> $asked */
    private static function row(AdviserEngagement $e, Collection $asked): object
    {
        return (object) ['requested_by' => $e->state === 'asked' ? $e->asked_by : null, 'meta' => ['prepared_by' => $asked->pluck('shared_by')->filter()->unique()->values()->all()]];
    }

    public static function approve(User $u, AdviserEngagement $e, string $seal): void
    {
        // بريدٌ واحدٌ لا يُفتح به حسابان، ولو اعتُمد له في شركتين معاً
        $lock = Cache::lock('adviser:' . hash('sha256', $e->email), 20);
        try {
            $lock->block(5);
        } catch (LockTimeoutException) {
            throw ValidationException::withMessages(['seal' => OneWrite::BUSY]);
        }
        try {
            self::held($u, $e, function (AdviserEngagement $e) use ($u, $seal) {
            $asked = self::waiting($e, $u);
            self::refuse($e->state !== 'asked' && $asked->isEmpty(), 'seal', 'لا شيءَ ينتظر الاعتماد.');
            self::refuse(! hash_equals(self::seal($e, $asked), $seal), 'seal', 'تغيّر الطلبُ وأنت تقرؤه. اقرأه من جديد ثم اعتمده.');
            $no = self::whyNot($u, $e, $asked);
            self::refuse($no !== null, 'seal', (string) $no);
            self::refuse(! AdviserScope::holds($e), 'seal', 'لم يعد الموضوعُ لهذه الشركة.');
            $to = self::mayHold($e->email);
            StepUp::demand('action:law:adviser');
            $new = $to === null;
            $to ??= AdviserAccount::open($e->name, $e->email);
            $first = $e->state === 'asked';
            if ($first) $e->update(['state' => 'standing', 'user_id' => $to->id, 'decided_by' => $u->id, 'decided_at' => now()]);
            foreach ($asked as $s) $s->update(['state' => 'standing', 'decided_by' => $u->id, 'decided_at' => now()]);
            self::trace(self::APPROVED, $e, $asked, '، إلى ' . $e->ends_on->toDateString(), $first);
            if ($first || $asked->contains(fn (AdviserShare $s) => ! $s->is_privileged)) LawLog::ownerDecidedOwn($u, self::row($e, $asked), self::company($e), $e->name, array_filter([(string) $e->asked_by]));
            $new || ! AdviserAccount::isIn($to) ? AdviserAccount::write($to) : AdviserPost::shared($to);
            });
        } finally {
            $lock->release();
        }
    }

    public static function refuseAsk(User $u, AdviserEngagement $e, string $reason): void
    {
        self::held($u, $e, function (AdviserEngagement $e) use ($u, $reason) {
            self::refuse(mb_strlen(trim($reason)) < 5, 'reason', 'اكتب السبب.');
            $first = $e->state === 'asked';
            // ردُّ الطلب الأوّل يردّه بكلِّ ما فيه
            $asked = self::waiting($e, $first ? null : $u);
            self::refuse(! $first && $asked->isEmpty(), 'reason', 'لا شيءَ ينتظر.');
            $why = ['ended_by' => $u->id, 'ended_at' => now(), 'ended_reason' => hub_fit(trim($reason), 300)];
            foreach ($asked as $s) $s->update(['state' => 'refused'] + $why);
            if ($first) $e->update(['state' => 'refused'] + $why);
            self::trace(self::REFUSED, $e, $asked, '', $first);
        });
    }

    // ── بعده ──

    public static function take(User $u, AdviserEngagement $e, string $shareId, string $reason): void
    {
        self::held($u, $e, function (AdviserEngagement $e) use ($u, $shareId, $reason) {
            $s = AdviserShare::where('engagement_id', $e->id)->whereIn('state', ['asked', 'standing'])->whereKey($shareId)->lockForUpdate()->first();
            // والسريةُ لا يعرف بها من لا يحمل إذنَها، ولا من ردِّ السحب
            abort_if($s === null || ! self::knows($u, $s), 404, EntityScope::GONE);
            self::refuse(mb_strlen(trim($reason)) < 5, 'reason', 'اكتب السبب.');
            $s->update(['state' => 'taken', 'ended_by' => $u->id, 'ended_at' => now(), 'ended_reason' => hub_fit(trim($reason), 300)]);
            self::trace(self::TAKEN, $e, collect([$s]));
        });
    }

    public static function end(User $u, AdviserEngagement $e, string $reason): void
    {
        self::held($u, $e, function (AdviserEngagement $e) use ($u, $reason) {
            self::refuse(mb_strlen(trim($reason)) < 5, 'reason', 'اكتب السبب.');
            self::refuse($e->state !== 'standing', 'reason', 'ليس قائماً.');
            $why = ['ended_by' => $u->id, 'ended_at' => now(), 'ended_reason' => hub_fit(trim($reason), 300)];
            $e->update(['state' => 'ended'] + $why);
            AdviserShare::where('engagement_id', $e->id)->where('state', 'asked')->update(['state' => 'refused', 'updated_at' => now()] + $why);
            LawLog::write(self::ENDED, self::company($e), $e->name);
        });
    }

    public static function ask(User $u, AdviserEngagement $e, string $question): void
    {
        self::held($u, $e, function (AdviserEngagement $e) use ($u, $question) {
            self::refuse(mb_strlen(trim($question)) < 5, 'question', 'اكتب السؤال.');
            self::refuse(! AdviserRoom::isOpen($e), 'question', 'الارتباطُ ليس قائماً اليوم.');
            AdviserQuestion::create(['engagement_id' => $e->id, 'kind' => 'question', 'body' => hub_fit(trim($question), 4000), 'asked_by' => $u->id]);
            LawLog::write(self::QUESTION, self::company($e), $e->name);
            $to = User::find($e->user_id);
            if ($to !== null) AdviserPost::asked($to);
        });
    }

    public static function unask(User $u, AdviserEngagement $e, string $id): void
    {
        self::held($u, $e, function (AdviserEngagement $e) use ($id) {
            $q = AdviserQuestion::where('engagement_id', $e->id)->where('kind', 'question')->whereKey($id)->lockForUpdate()->first() ?? abort(404, EntityScope::GONE);
            self::refuse($q->answered_at !== null, 'question', 'أجاب عنه.');
            if ($q->withdrawn_at === null) $q->update(['withdrawn_at' => now()]);
        });
    }

    /** رابطُ الدخول ثانيةً */
    public static function resend(User $u, AdviserEngagement $e): void
    {
        self::held($u, $e, function (AdviserEngagement $e) {
            $to = User::find($e->user_id);
            self::refuse($to === null || ! $to->isAdviser() || ! $to->isOpen() || ! self::mayEnter($e), 'seal', 'لم يعد ارتباطُه قائماً.');
            // ومن كان له حسابٌ من شركةٍ أخرى يصله تذكير، والجوابُ هنا واحد
            AdviserAccount::isIn($to) ? AdviserPost::shared($to) : AdviserAccount::write($to);
        });
    }

    /** أله أن يدخل حسابَه قبل يوم بدايته؟ نعم، ولا يجد فيه ورقةً حتى يأتي */
    public static function mayEnter(AdviserEngagement $e): bool
    {
        return $e->state === 'standing' && ! $e->isOver() && AdviserScope::live($e);
    }

    // ── ما أُغلق لا يعود ──

    /** الموضوعُ نُقل أو فُكّ عن الشركة: ينتهي ارتباطُه، فلا يعود بعودته. يُنادى من `LegalCase` و`Contract` و`LegalEntityCompany` */
    public static function left(string $type, string $id, string $companyId): void
    {
        if (! hub_has_col('adviser_engagements', 'state')) return;
        foreach (AdviserEngagement::where('subject_type', $type)->where('subject_id', $id)->where('company_id', $companyId)->whereIn('state', ['asked', 'standing'])->orderBy('id')->lockForUpdate()->get() as $e) self::close($e, 'لم يعد الموضوعُ لهذه الشركة');
    }

    /** ما هو مغلقٌ الآن وصفُّه قائم: تُسأل قبل أن تكتب الاستعادةُ شيئاً @return array{engagements: list<string>, shares: list<string>} */
    public static function shut(): array
    {
        $out = ['engagements' => [], 'shares' => []];
        if (! hub_has_col('adviser_engagements', 'state')) return $out;
        foreach (AdviserEngagement::whereIn('state', ['asked', 'standing'])->whereDate('ends_on', '>=', today()->toDateString())->orderBy('id')->get() as $e) {
            if (! AdviserScope::holds($e)) {
                $out['engagements'][] = (string) $e->id;
                continue;
            }
            $open = array_column(AdviserRoom::papers($e), 'id');
            array_push($out['shares'], ...array_diff($e->shares()->where('state', 'standing')->pluck('id')->map('strval')->all(), $open));
        }

        return $out;
    }

    /** بعد الاستعادة: ما كان مغلقاً يبقى، ولو عادت ورقتُه أو قضيتُه @param array{engagements: list<string>, shares: list<string>} $shut */
    public static function keepShut(array $shut): int
    {
        $why = ['ended_at' => now(), 'ended_reason' => 'كانت مغلقةً يومَ استُعيدت النسخة'];
        foreach (AdviserEngagement::whereIn('id', $shut['engagements'])->orderBy('id')->get() as $e) self::close($e, 'كان موضوعُه قد نُقل أو حُذف يومَ استُعيدت النسخة');
        foreach (AdviserShare::whereIn('id', $shut['shares'])->where('state', 'standing')->orderBy('id')->get() as $s) $s->update(['state' => 'taken'] + $why);

        return count($shut['engagements']) + count($shut['shares']);
    }

    private static function close(AdviserEngagement $e, string $reason): void
    {
        $why = ['ended_by' => auth()->id(), 'ended_at' => now(), 'ended_reason' => $reason];
        $asked = $e->state === 'asked';
        $e->update(['state' => $asked ? 'refused' : 'ended'] + $why);
        foreach ($e->shares()->where('state', 'asked')->get() as $s) $s->update(['state' => 'refused'] + $why);
        LawLog::write($asked ? self::REFUSED : self::ENDED, self::company($e), $e->name);
    }

    // ── داخلي ──

    /** أيعرف بهذه الورقة؟ */
    public static function knows(User $u, AdviserShare $s): bool
    {
        return ! $s->is_privileged || DocumentPolicy::opensPrivileged($u);
    }

    /** حسابُ المستشار القائمُ بهذا البريد، أو null إن لم يكن له حساب. وبريدُ موظفٍ أو عميلٍ يُردّ */
    private static function mayHold(string $email): ?User
    {
        $q = User::withTrashed();
        $q->whereRaw('LOWER(email) = ?', [$email])->orderBy('id');
        $u = $q->first();
        // جوابٌ واحد: من يدعو في شركةٍ لا يعرف أنّ صاحبَ البريد كان مستشاراً في غيرها
        self::refuse($u !== null && (! $u->isAdviser() || $u->trashed() || ! $u->isOpen()), 'email', 'لا يُدعى مستشارٌ بهذا البريد. اطلب منه بريداً آخر، أو اسأل من يدير الحسابات.');

        return $u;
    }

    /** الصفُّ مقفلاً وكما هو الآن، وصاحبُ الفعل يُسأل عنه ثانيةً @param \Closure(AdviserEngagement): void $act */
    private static function held(User $u, AdviserEngagement $e, \Closure $act): void
    {
        OneWrite::run(function () use ($u, $e, $act) {
            AdviserEngagement::whereKey($e->id)->lockForUpdate()->value('id');
            DocumentPolicy::forget();
            $act(AdviserScope::find($u, (string) $e->id));
        });
    }

    /** أثرُ الفعل. وما كان على ورقةٍ سريةٍ فسطرٌ وحدَه لا يقرؤه إلا حاملُ إذنها، ولا يُكتب في الآخر أنّه كان @param Collection<int, AdviserShare> $of */
    private static function trace(string $what, AdviserEngagement $e, Collection $of, string $more = '', bool $always = false): void
    {
        $held = $of->filter(fn (AdviserShare $s) => $s->is_privileged);
        if ($always || $held->count() < $of->count()) LawLog::write($what, self::company($e), $e->name . $more);
        if ($held->isNotEmpty()) LawLog::write(self::HELD, self::company($e), $e->name, ['after' => ['what' => $what, 'papers' => $held->pluck('attachment_id')->values()->all()]]);
    }

    private static function company(AdviserEngagement $e): Company
    {
        return Company::withTrashed()->findOrFail($e->company_id);
    }

    /** @phpstan-assert false $when */
    private static function refuse(bool $when, string $field, string $why): void
    {
        if ($when) throw ValidationException::withMessages([$field => $why]);
    }
}
