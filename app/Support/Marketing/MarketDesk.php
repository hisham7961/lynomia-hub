<?php

namespace App\Support\Marketing;

use App\Models\Company;
use App\Models\FinDocument;
use App\Models\MarketingCampaign;
use App\Models\MarketingCost;
use App\Models\MarketingExperiment;
use App\Models\MarketingLink;
use App\Models\User;
use App\Support\Law\Facts\FactShape;
use App\Support\Law\SpendPaper;
use App\Support\Law\Terms\TermDesk;
use App\Support\Law\Terms\TermInvoices;
use App\Support\Platform\BusinessDate;
use App\Support\Platform\Digits;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Enterprise/Marketing/ExperimentDesk.php
 *
 * **ما يُكتب في التسويق.** الحملةُ وكلفتُها وربطُ فواتيرها، ولا يُكتب في فاتورةٍ شيء. والتجربةُ خطّةٌ ثم بدءٌ ثم عدٌّ ثم قراءة: مقياسُها
 * وحدُّها ومن تُرك تُكتب قبل أن تبدأ ولا تتغيّر بعده. ولا شيءَ هنا يصل منصّةَ إعلان.
 */
final class MarketDesk
{
    public const AUDIT = 'تسويق';

    public const DOES = ['campaign', 'cost', 'uncost', 'link', 'unlink', 'plan', 'begin', 'count', 'end', 'read'];

    public const MEASURES = ['bought' => 'اشترى', 'bought_again' => 'اشترى مرّةً أخرى', 'visited' => 'زار الموقع', 'filled_a_cart' => 'ملأ السلّة', 'signed_up' => 'سجّل', 'got_in_touch' => 'تواصل معنا'];

    public const CONTROLS = ['chance' => 'قرعة', 'chosen' => 'اختارهم إنسان'];

    public const STATES = ['draft' => 'خطّة', 'running' => 'جارية', 'ended' => 'انتهت', 'read' => 'قُرئت'];

    private const MOST = 100_000_000;

    /** للويب والجوال @return array<string, mixed> */
    public static function rules(): array
    {
        $s = fn (int $n) => ['nullable', 'string', 'max:' . $n];

        return ['do' => ['required', 'string', 'in:' . implode(',', self::DOES)], 'company' => $s(36), 'id' => $s(36), 'seen' => ['nullable', 'integer', 'min:0'], 'name' => $s(200), 'place' => $s(120), 'goal' => $s(500), 'starts_on' => $s(10), 'ends_on' => $s(10), 'planned' => $s(30), 'currency' => $s(3),
            'spent_on' => $s(10), 'amount' => $s(30), 'note' => $s(300), 'cost' => $s(36), 'side' => $s(4), 'document' => $s(36), 'link' => $s(36), 'campaign' => $s(36), 'question' => $s(500), 'changed' => $s(500), 'measure' => $s(16), 'least_people' => $s(12), 'control' => $s(8), 'control_how' => $s(500),
            'left_out_percent' => $s(4), 'shown_people' => $s(12), 'shown_results' => $s(12), 'out_people' => $s(12), 'out_results' => $s(12), 'conclusion' => $s(1000)];
    }

    /** @param array<string, mixed> $in @return array{say: string, campaign: ?string, experiment: ?string} */
    public static function act(User $u, array $in): array
    {
        abort_unless(MarketScope::mayWrite($u), 403, 'يكتب في التسويق من يعدّل المنشوراتِ وما صُرف عليها');
        $s = fn (string $k) => trim(hub_str($in[$k] ?? null));
        $do = $s('do');

        return DB::transaction(fn () => match ($do) {
            'campaign' => self::campaign($u, $s),
            'cost', 'uncost', 'link', 'unlink' => self::money($u, $do, $s),
            'plan' => self::plan($u, $s),
            'begin', 'count', 'end', 'read' => self::move($u, $do, $s),
            default => abort(404),
        }, 3);
    }

    // ── الحملة ──

    /** @param \Closure(string): string $s @return array{say: string, campaign: ?string, experiment: ?string} */
    private static function campaign(User $u, \Closure $s): array
    {
        $c = $s('id') === '' ? null : self::lockCampaign($u, $s('id'));
        $co = $c === null ? $s('company') : (string) $c->company_id;
        abort_unless(isset(MarketScope::companies($u)[$co]), 404);
        self::writes($u, $co);
        if ($c !== null) self::fresh($c->lock_version, $s('seen'));
        self::refuse(mb_strlen($s('name')) < 3, 'name', 'سمِّ الحملة.');
        [$from, $to] = [self::day($s('starts_on'), 'starts_on', 'اكتب أوّلَ يوم.'), $s('ends_on') === '' ? null : self::day($s('ends_on'), 'ends_on', 'اكتب آخرَ يومٍ تاريخاً صحيحاً.')];
        self::refuse($to !== null && $to < $from, 'ends_on', 'آخرُ يومٍ قبل أوّلِه.');
        self::refuse(! in_array($s('currency'), TermDesk::CURRENCIES, true), 'currency', 'اختر العملة.');
        self::refuse($c !== null && $c->currency !== $s('currency') && MarketingCost::live()->where('campaign_id', $c->id)->exists(), 'currency', 'كُتبت كلفتُها بعملةٍ أخرى، ولا تُجمع عملتان.');
        $planned = $s('planned') === '' ? null : self::amount($s('planned'), $s('currency'), 'planned');
        $row = ['name' => $s('name'), 'place' => $s('place') ?: null, 'goal' => $s('goal') ?: null, 'starts_on' => $from, 'ends_on' => $to, 'planned' => $planned, 'currency' => $s('currency')];
        if ($c === null) {
            Company::query()->whereKey($co)->lockForUpdate()->value('id');   // ضغطتان على الزرّ حملةٌ واحدة
            self::refuse(MarketingCampaign::query()->where('company_id', $co)->where('name', $row['name'])->whereDate('starts_on', $from)->lockForUpdate()->exists(), 'name', 'كُتبت حملةٌ بهذا الاسم وهذا اليوم من قبل.');
        }
        if ($c === null) $c = MarketingCampaign::create($row + ['company_id' => $co, 'written_by' => $u->id]);
        else $c->update($row + ['lock_version' => $c->lock_version + 1]);
        self::log($co, (string) $c->id, $s('id') === '' ? 'كُتبت حملة' : 'عُدّلت حملة');

        return self::said('حُفظت الحملة', $c);
    }

    /** @param \Closure(string): string $s @return array{say: string, campaign: ?string, experiment: ?string} */
    private static function money(User $u, string $do, \Closure $s): array
    {
        $c = self::lockCampaign($u, $s('id'));
        if ($do === 'cost') {
            $day = self::day($s('spent_on'), 'spent_on', 'اكتب يومَ الصرف.');
            self::refuse($day > BusinessDate::today(), 'spent_on', 'هذا اليومُ لم يأتِ بعد. تُكتب الكلفةُ بعد أن تُصرف.');
            $n = self::amount($s('amount'), (string) $c->currency, 'amount');
            self::refuse(mb_strlen($s('note')) < 3, 'note', 'اكتب علامَ صُرفت، ومن أين عُرف المبلغ.');
            self::refuse(MarketingCost::live()->where('campaign_id', $c->id)->whereDate('spent_on', $day)->where('amount', $n)->where('note', $s('note'))->lockForUpdate()->exists(), 'note', 'كُتبت هذه الكلفةُ من قبل. إن كانت غيرَها فميّزها في الوصف.');
            $x = MarketingCost::create(['campaign_id' => $c->id, 'spent_on' => $day, 'amount' => $n, 'note' => $s('note'), 'written_by' => $u->id]);
            self::log((string) $c->company_id, (string) $c->id, 'كُتبت كلفةٌ على حملة', ['cost' => (string) $x->id]);

            return self::said('كُتبت الكلفة', $c);
        }
        if ($do === 'uncost') {
            $x = MarketingCost::live()->where('campaign_id', $c->id)->find($s('cost'));
            self::refuse($x === null, 'cost', 'أُزيلت هذه الكلفةُ من قبل.');
            $x->update(['removed_by' => $u->id, 'removed_at' => now()]);
            self::log((string) $c->company_id, (string) $c->id, 'أُزيلت كلفةٌ من حملة', ['cost' => (string) $x->id]);

            return self::said('أُزيلت الكلفة', $c);
        }
        abort_unless(TermInvoices::reads($u), 403, 'يربط الفاتورةَ من يقرأ الفواتير');
        if ($do === 'link') {
            $side = $s('side');
            self::refuse(! isset(CampaignMoney::KINDS[$side]), 'side', 'اختر: من كلفتها أم من مبيعاتها.');
            $id = $s('document');
            FinDocument::query()->whereKey($id)->lockForUpdate()->value('id');   // لا تأخذها حملتان معاً
            $d = $id === '' ? null : hub_scope(FinDocument::query(), 'fin', $u)->find($id);
            self::refuse($d === null, 'document', 'اختر الفاتورةَ من القائمة.');
            self::refuse(($why = CampaignMoney::unfit($d, $c, $side)) !== null, 'document', "لا تُربط: {$d->doc_no} {$why}.");
            $id = (string) $d->id;   // لا كما أُرسل: الحروفُ الكبيرةُ تُطابقه في MySQL ولا تساويه
            // قراءةٌ تقفل: لقطةُ المعاملة أقدمُ من قفل الفاتورة، فلا ترى من سبق
            $taken = 'هذه الفاتورةُ مربوطةٌ بحملةٍ من قبل.';
            foreach (MarketingLink::query()->tap(fn ($q) => $q->where('live_key', $id)->orderBy('id')->lockForUpdate())->get() as $l) {
                self::refuse(MarketingCampaign::query()->whereKey($l->campaign_id)->where('company_id', $d->company_id)->exists(), 'document', $taken);
                $l->update(['live_key' => null, 'removed_by' => $u->id, 'removed_at' => now()]);   // انتقلت الفاتورةُ إلى شركةٍ أخرى
                $was = MarketingCampaign::query()->whereKey($l->campaign_id)->value('company_id');
                self::log((string) $was, (string) $l->campaign_id, 'فُكّ ربطُ فاتورةٍ بحملةٍ لأنّها لم تعد لشركتها', ['document' => $id]);
            }
            try {
                MarketingLink::create(['campaign_id' => $c->id, 'side' => $side, 'fin_document_id' => $id, 'live_key' => $id, 'linked_by' => $u->id]);
            } catch (UniqueConstraintViolationException) {
                throw ValidationException::withMessages(['document' => $taken]);
            }
            self::log((string) $c->company_id, (string) $c->id, 'رُبطت فاتورةٌ بحملة', ['document' => $id]);

            return self::said('رُبطت الفاتورة', $c);
        }
        $l = MarketingLink::live()->where('campaign_id', $c->id)->find($s('link'));
        // وفاتورةٌ لا يراها جوابُها جوابُ ما فُكّ
        self::refuse($l === null || ! hub_scope(FinDocument::withTrashed()->whereKey($l->fin_document_id), 'fin', $u)->exists(), 'link', 'فُكّ هذا الربطُ من قبل.');
        $l->update(['live_key' => null, 'removed_by' => $u->id, 'removed_at' => now()]);
        self::log((string) $c->company_id, (string) $c->id, 'فُكّ ربطُ فاتورةٍ بحملة', ['document' => (string) $l->fin_document_id]);

        return self::said('فُكّ الربط', $c);
    }

    // ── التجربة ──

    /** @param \Closure(string): string $s @return array{say: string, campaign: ?string, experiment: ?string} */
    private static function plan(User $u, \Closure $s): array
    {
        $e = $s('id') === '' ? null : self::lockExperiment($u, $s('id'));
        $co = $e === null ? $s('company') : (string) $e->company_id;
        abort_unless(isset(MarketScope::companies($u)[$co]), 404);
        self::writes($u, $co);
        if ($e !== null) {
            self::refuse($e->state !== 'draft', 'id', 'بدأت التجربة، فلا تتغيّر خطّتُها.');
            self::fresh($e->lock_version, $s('seen'));
        }
        self::refuse(mb_strlen($s('name')) < 3, 'name', 'سمِّ التجربة.');
        self::refuse(mb_strlen($s('question')) < 5, 'question', 'اكتب ما تريد أن تعرفه.');
        self::refuse(mb_strlen($s('changed')) < 5, 'changed', 'اكتب ما الذي يتغيّر لمن تصله التجربة.');
        self::refuse(! isset(self::MEASURES[$s('measure')]), 'measure', 'اختر ما يُعدّ.');
        $least = self::number($s('least_people'), 'least_people');
        self::refuse($least < ExperimentReading::LEAST_PEOPLE, 'least_people', 'الحدُّ ' . ExperimentReading::LEAST_PEOPLE . ' شخصٍ في كلِّ مجموعةٍ على الأقلّ. ما دونه تصنعه الصدفة.');
        self::refuse(! isset(self::CONTROLS[$s('control')]), 'control', 'اختر كيف يُترك من لا تصله.');
        self::refuse(mb_strlen($s('control_how')) < 5, 'control_how', 'اكتب من يُترك وكيف.');
        $percent = null;
        if ($s('control') === 'chance') {
            $percent = self::number($s('left_out_percent'), 'left_out_percent');
            self::refuse($percent < 1 || $percent > 99, 'left_out_percent', 'اكتب كم في المئة تتركهم القرعة، من 1 إلى 99.');
        }
        [$from, $to] = [self::day($s('starts_on'), 'starts_on', 'اكتب أوّلَ يوم.'), self::day($s('ends_on'), 'ends_on', 'اكتب آخرَ يوم.')];
        self::refuse($to < $from, 'ends_on', 'آخرُ يومٍ قبل أوّلِه.');
        $camp = $s('campaign') === '' ? null : MarketScope::campaign($u, $s('campaign'));
        self::refuse($s('campaign') !== '' && ($camp === null || (string) $camp->company_id !== $co), 'campaign', 'اختر الحملةَ من القائمة.');
        $row = ['campaign_id' => $camp?->id, 'title' => $s('name'), 'question' => $s('question'), 'changed' => $s('changed'), 'measure' => $s('measure'), 'least_people' => $least, 'control' => $s('control'), 'control_how' => $s('control_how'),
            'left_out_percent' => $percent, 'starts_on' => $from, 'ends_on' => $to, 'planned_at' => now()];
        if ($e === null) {
            Company::query()->whereKey($co)->lockForUpdate()->value('id');
            self::refuse(MarketingExperiment::query()->where('company_id', $co)->where('title', $row['title'])->whereDate('starts_on', $from)->lockForUpdate()->exists(), 'name', 'كُتبت تجربةٌ بهذا الاسم وهذا اليوم من قبل.');
        }
        if ($e === null) $e = MarketingExperiment::create($row + ['company_id' => $co, 'state' => 'draft', 'written_by' => $u->id]);
        else $e->update($row + ['lock_version' => $e->lock_version + 1]);
        self::log($co, (string) $e->id, $s('id') === '' ? 'كُتبت خطّةُ تجربة' : 'عُدّلت خطّةُ تجربة');

        return self::said('حُفظت الخطّة', null, $e);
    }

    /** @param \Closure(string): string $s @return array{say: string, campaign: ?string, experiment: ?string} */
    private static function move(User $u, string $do, \Closure $s): array
    {
        $e = self::lockExperiment($u, $s('id'));
        $from = ['begin' => ['draft'], 'count' => ['running', 'ended'], 'end' => ['running'], 'read' => ['ended']][$do] ?? [];
        self::refuse(! in_array($e->state, $from, true), 'id', 'التجربةُ «' . self::STATES[$e->state] . '»، ولا يصلح لها هذا الآن.');
        self::fresh($e->lock_version, $s('seen'));
        $today = BusinessDate::today();
        [$new, $say] = match ($do) {
            'begin' => self::begin($e, $today),
            'count' => [self::counts($s), 'حُفظ ما عُدّ'],
            'end' => self::end($e, self::day($s('ends_on'), 'ends_on', 'اكتب آخرَ يومٍ جرت فيه.'), $today),
            default => self::close($u, $e, $s('conclusion')),
        };
        $e->update($new + ['lock_version' => $e->lock_version + 1]);
        self::log((string) $e->company_id, (string) $e->id, ['begin' => 'بدأت تجربة', 'count' => 'كُتب ما عُدّ في تجربة', 'end' => 'انتهت تجربة', 'read' => 'قُرئت تجربة'][$do] ?? 'تجربة', ['state' => $e->state]);

        return self::said($say, null, $e);
    }

    /** @return array{0: array<string, mixed>, 1: string} */
    private static function begin(MarketingExperiment $e, string $today): array
    {
        self::refuse($e->starts_on->toDateString() > $today, 'id', 'يومُها الأوّلُ ' . $e->starts_on->toDateString() . '، ولم يأتِ بعد.');
        self::refuse($e->ends_on->toDateString() < $today, 'id', 'مضى آخرُ يومٍ في خطّتها. عدّل الخطّةَ قبل أن تبدأ.');

        return [['state' => 'running', 'begun_at' => now()], 'بدأت التجربة، ولا تتغيّر خطّتُها بعد الآن'];
    }

    /** @return array{0: array<string, mixed>, 1: string} */
    private static function end(MarketingExperiment $e, string $last, string $today): array
    {
        self::refuse($last < $e->starts_on->toDateString(), 'ends_on', 'هذا قبل يومها الأوّل.');
        self::refuse($last > $today, 'ends_on', 'هذا اليومُ لم يأتِ بعد.');

        return [['state' => 'ended', 'ends_on' => $last, 'planned_until' => $e->ends_on->toDateString()], 'انتهت التجربة'];
    }

    /** @return array{0: array<string, mixed>, 1: string} */
    private static function close(User $u, MarketingExperiment $e, string $said): array
    {
        self::refuse($e->shown_people === null, 'conclusion', 'اكتب ما عُدّ في المجموعتين أوّلاً.');
        self::refuse(mb_strlen($said) < 5, 'conclusion', 'اكتب ما تستنتجه، وما لا تقوله الأرقام.');

        return [['state' => 'read', 'conclusion' => $said, 'read_by' => $u->id, 'read_at' => now()], 'أُغلقت التجربةُ بما استنتجتَه'];
    }

    /** @param \Closure(string): string $s @return array<string, int> */
    private static function counts(\Closure $s): array
    {
        $n = [];
        foreach (['shown_people', 'shown_results', 'out_people', 'out_results'] as $k) $n[$k] = self::number($s($k), $k);
        foreach (['shown', 'out'] as $g) self::refuse($n[$g . '_results'] > $n[$g . '_people'], $g . '_results', 'من فعل أكثرُ ممّن في المجموعة. يُعدّ كلُّ شخصٍ مرّةً واحدة.');

        return $n;
    }

    // ── داخلي ──

    /** بعد أن عُرفت شركتُه: من له الفعلُ في شركةٍ لا يكتب في أخرى يقرؤها */
    private static function writes(User $u, string $company): void
    {
        abort_unless(MarketScope::mayWrite($u, $company), 403, 'لا تكتب في التسويق لهذه الشركة');
    }

    private static function lockCampaign(User $u, string $id): MarketingCampaign
    {
        MarketingCampaign::query()->whereKey($id)->lockForUpdate()->value('id');

        $c = MarketScope::campaign($u, $id) ?? abort(404);
        self::writes($u, (string) $c->company_id);

        return $c;
    }

    private static function lockExperiment(User $u, string $id): MarketingExperiment
    {
        MarketingExperiment::query()->whereKey($id)->lockForUpdate()->value('id');

        $e = MarketScope::experiment($u, $id) ?? abort(404);
        self::writes($u, (string) $e->company_id);

        return $e;
    }

    private static function fresh(int $now, string $seen): void
    {
        self::refuse($seen !== (string) $now, 'seen', 'تغيّر هذا بعد أن فتحتَ الصفحة. افتحها من جديد.');
    }

    private static function day(string $d, string $field, string $why): string
    {
        self::refuse($d === '' || ! FactShape::isDay($d), $field, $why);

        return $d;
    }

    private static function amount(string $n, string $currency, string $field): string
    {
        [$n, $wrong] = SpendPaper::typed($n, $currency);
        self::refuse($wrong !== null, $field, (string) $wrong);

        return $n;
    }

    private static function number(string $n, string $field): int
    {
        $n = Digits::latin($n);
        self::refuse(preg_match('/^\d{1,9}$/D', $n) !== 1 || (int) $n > self::MOST, $field, 'اكتب عدداً صحيحاً.');

        return (int) $n;
    }

    /** @return array{say: string, campaign: ?string, experiment: ?string} */
    private static function said(string $say, ?MarketingCampaign $c = null, ?MarketingExperiment $e = null): array
    {
        return ['say' => $say, 'campaign' => $c === null ? null : (string) $c->id, 'experiment' => $e === null ? null : (string) $e->id];
    }

    /** بلا اسمٍ ولا مبلغ: الأثرُ يقرؤه من لا يفتح القسم @param array<string, string> $after */
    private static function log(string $company, string $id, string $what, array $after = []): void
    {
        hub_audit(self::AUDIT, null, $id, $what, ['company_id' => $company, 'after' => ['id' => $id] + $after]);
    }

    /** @phpstan-assert false $when */
    private static function refuse(bool $when, string $field, string $why): void
    {
        if ($when) throw ValidationException::withMessages([$field => $why]);
    }
}
