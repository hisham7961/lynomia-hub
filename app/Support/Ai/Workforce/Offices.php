<?php

namespace App\Support\Ai\Workforce;

use App\Models\AiDeployment;
use App\Models\AiHold;
use App\Models\AiOffice;
use App\Models\HubNotification;
use App\Models\User;
use App\Support\Ai\Center\AiAccess;
use App\Support\Platform\Redactor;
use App\Support\Platform\SchemaCache;
use App\Support\Platform\TwoPeople;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * **المكاتب (E-002): موظفون رقميون لهم مسؤولٌ بشريٌّ واحدٌ يراهم وكلفتَهم ويوقفهم.** لا يعتمد شروطَهم ولا يُسند إليهم ولا يرفع إيقافاً وضعته
 * الإدارة. ومكتبٌ فقد مسؤولُه حسابَه أو شركتَه لا يعمل من فيه حتى يُسمّى غيرُه. ولشركةٍ واحدة: مكتبُ الشركات المجتمعة تُرك (في التقرير).
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Workforce/Offices/OfficeDesk.php (أُعيدت كتابتُه)
 */
final class Offices
{
    public const AUDIT_OPEN = 'فتح مكتب موظفين رقميين';

    public const AUDIT_CHANGE = 'تعديل مكتب موظفين رقميين';

    public const AUDIT_CLOSE = 'إغلاق مكتب موظفين رقميين';

    public const AUDIT_MOVE = 'نقل موظف رقمي بين المكاتب';

    public static function ready(): bool
    {
        return SchemaCache::hasTable('ai_offices') && SchemaCache::hasColumn('ai_deployments', 'office_id');
    }

    /** اسمُه في جملة: «مكتب المبيعات»، ولا تُكرَّر الكلمةُ إن كانت في اسمه */
    public static function called(string $name): string
    {
        return str_starts_with($name, 'مكتب') ? $name : 'مكتب ' . $name;
    }

    /** لماذا لا يصلح هذا الشخصُ مسؤولاً عن مكتبٍ في هذه الشركة الآن؟ null = يصلح */
    public static function unfit(?User $p, string $companyId): ?string
    {
        if ($p === null || ! TwoPeople::isPerson($p) || hub_is_client($p)) return 'مسؤول المكتب ليس له حساب نشط';

        return Acting::inCompany($p, $companyId) ? null : 'مسؤول المكتب ليست له هذه الشركة';
    }

    public static function answers(User $u, ?AiOffice $o): bool
    {
        return $o !== null && $o->state === 'open' && (string) $o->responsible_user_id === (string) $u->id && Acting::inCompany($u, (string) $o->company_id);
    }

    /** @return Collection<int, AiOffice> المفتوحةُ التي يراها هذا القارئ */
    public static function visible(User $u): Collection
    {
        if (! self::ready() || hub_is_client($u)) return collect();
        $q = AiOffice::query()->with(['responsible', 'company'])->where('state', 'open');
        if (! AiAccess::canView($u)) $q->where('responsible_user_id', $u->id);

        return $q->oldest('name')->oldest('id')->get()->filter(fn (AiOffice $o) => Acting::inCompany($u, (string) $o->company_id))->values();
    }

    /** ما يراه من هذه المكاتب ولو أُغلق: سقفُ المغلق يبقى له من يعطّله @param list<string> $ids @return list<string> */
    public static function known(User $u, array $ids): array
    {
        if (! self::ready() || hub_is_client($u)) return [];
        $all = AiAccess::canView($u);

        return array_values(AiOffice::query()->tap(fn ($q) => $q->whereIn('id', $ids))->oldest('id')->get()
            ->filter(fn (AiOffice $o) => ($all || (string) $o->responsible_user_id === (string) $u->id) && Acting::inCompany($u, (string) $o->company_id))->map(fn (AiOffice $o) => (string) $o->id)->all());
    }

    public static function find(User $u, string $id): ?AiOffice
    {
        return self::visible($u)->firstWhere('id', $id);
    }

    /** من يصلح مسؤولاً عن مكتبٍ في هذه الشركة @return array<string, string> */
    public static function people(string $companyId): array
    {
        return User::query()->where('status', User::STATUS_ACTIVE)->with('role')->oldest('name')->oldest('id')->get()
            ->filter(fn (User $p) => self::unfit($p, $companyId) === null)->mapWithKeys(fn (User $p) => [(string) $p->id => (string) $p->name])->all();
    }

    /** أيصلح هذا المكتبُ أن يُعيَّن فيه موظفٌ رقميٌّ لهذه الشركة؟ null = يصلح. `$lock` في معاملةٍ تكتب، فلا يُغلق بين السؤال والكتابة */
    public static function cannotTake(string $officeId, string $companyId, bool $lock = false): ?string
    {
        $o = self::ready() ? AiOffice::query()->whereKey($officeId)->when($lock, fn ($q) => $q->lockForUpdate())->first() : null;
        if ($o === null || $o->state !== 'open' || (string) $o->company_id !== $companyId) return 'هذا المكتب مغلق أو ليس لهذه الشركة';

        return self::unfit(User::query()->with('role')->find($o->responsible_user_id), $companyId);
    }

    /** أله أن يفتح مكتباً في الشركة التي كتبها؟ يُسأل قبل تأكيد الهوية @param array<string, mixed> $in */
    public static function mayNotOpen(User $u, array $in): ?string
    {
        return self::ready() ? Staff::mayNotCreate($u, $in) === null ? null : 'لا تملك فتح مكتب في هذه الشركة' : 'المكاتب غير متاحة بعد';
    }

    public static function mayNotChange(User $u, AiOffice $o): ?string
    {
        return TwoPeople::isPerson($u) && Door::manages($u, (string) $o->company_id) ? null : 'لا تملك تعديل هذا المكتب';
    }

    /** @param array<string, mixed> $in @return array{name:string, about:?string, responsible_user_id:string, needs_review?:bool} */
    private static function read(array $in): array
    {
        $text = fn (string $k, int $max) => mb_substr(trim(Redactor::text(is_string($in[$k] ?? null) ? $in[$k] : '')), 0, $max);

        return ['name' => $text('name', 80), 'about' => $text('about', 300) ?: null, 'responsible_user_id' => is_string($in['responsible'] ?? null) ? $in['responsible'] : '']
            + (Reviews::ready() ? ['needs_review' => filter_var($in['needs_review'] ?? false, FILTER_VALIDATE_BOOL)] : []);
    }

    /** @param array{name:string, about:?string, responsible_user_id:string, needs_review?:bool} $f */
    private static function bad(array $f, string $companyId): ?string
    {
        if ($f['name'] === '') return 'اكتب اسم المكتب';

        return $f['responsible_user_id'] === '' ? 'اختر مسؤول المكتب' : self::unfit(User::query()->with('role')->find($f['responsible_user_id']), $companyId);
    }

    /** @param array<string, mixed> $in @return array{ok:bool, why?:string, office?:AiOffice} */
    public static function open(User $u, array $in): array
    {
        if (($no = self::mayNotOpen($u, $in)) !== null) return ['ok' => false, 'why' => $no];
        $company = (string) $in['company'];
        $f = self::read($in);
        if (($no = self::bad($f, $company)) !== null) return ['ok' => false, 'why' => $no];

        return DB::transaction(function () use ($u, $company, $f) {
            $o = AiOffice::create($f + ['company_id' => $company, 'state' => 'open', 'created_by' => $u->id]);
            hub_audit(self::AUDIT_OPEN, Staff::MODULE, $o->id, $o->name, ['after' => ['company_id' => $company, 'responsible' => $f['responsible_user_id']]]);
            self::tell($u, $o);

            return ['ok' => true, 'office' => $o];
        });
    }

    /** @param array<string, mixed> $in @return array{ok:bool, why?:string} */
    public static function change(User $u, AiOffice $o, array $in): array
    {
        if (($no = self::mayNotChange($u, $o)) !== null) return ['ok' => false, 'why' => $no];
        $f = self::read($in);
        if (($no = self::bad($f, (string) $o->company_id)) !== null) return ['ok' => false, 'why' => $no];

        return DB::transaction(function () use ($u, $o, $f) {
            $o = AiOffice::query()->whereKey($o->id)->tap(fn ($q) => $q->lockForUpdate())->firstOrFail();
            if ($o->state !== 'open') return ['ok' => false, 'why' => 'أُغلق هذا المكتب'];
            $was = (string) $o->responsible_user_id;
            $before = ['name' => $o->name, 'responsible' => $was, 'needs_review' => (bool) $o->needs_review];
            $o->update($f);
            hub_audit(self::AUDIT_CHANGE, Staff::MODULE, $o->id, $o->name, ['before' => $before, 'after' => ['name' => $o->name, 'responsible' => $f['responsible_user_id'], 'needs_review' => (bool) $o->needs_review]]);
            if ($was !== $f['responsible_user_id']) self::tell($u, $o);

            return ['ok' => true];
        });
    }

    /** يُغلق فارغاً: من يعمل فيه يُنقل أو يُنهى عملُه أوّلاً. وصفُّه يبقى لكلفةٍ نُسبت إليه @return array{ok:bool, why?:string} */
    public static function close(User $u, AiOffice $o, string $why): array
    {
        if (($no = self::mayNotChange($u, $o)) !== null) return ['ok' => false, 'why' => $no];
        $why = mb_substr(trim(Redactor::text($why)), 0, 300);
        if ($why === '') return ['ok' => false, 'why' => 'اكتب السبب'];

        return DB::transaction(function () use ($u, $o, $why) {
            $o = AiOffice::query()->whereKey($o->id)->tap(fn ($q) => $q->lockForUpdate())->firstOrFail();
            if ($o->state !== 'open') return ['ok' => false, 'why' => 'أُغلق هذا المكتب من قبل'];
            if (AiDeployment::query()->where('office_id', $o->id)->where('state', '!=', 'retired')->exists()) return ['ok' => false, 'why' => 'في المكتب موظفون رقميون. انقلهم أو أنهِ عملهم أولاً'];
            $o->forceFill(['state' => 'closed', 'closed_by' => $u->id, 'closed_at' => now(), 'closed_why' => $why])->save();
            // إيقافٌ على مكتبٍ لم يعد قائماً لا يبقى معلّقاً على الشاشة
            foreach (AiHold::query()->where('office_id', $o->id)->where('lifted_at', null)->oldest('id')->get() as $h) $h->forceFill(['lifted_by' => $u->id, 'lifted_at' => now(), 'lifted_why' => 'أُغلق المكتب'])->save();
            hub_audit(self::AUDIT_CLOSE, Staff::MODULE, $o->id, $o->name, ['reason' => $why]);

            return ['ok' => true];
        });
    }

    /** إلى مكتبٍ آخر، أو بلا مكتب. ومهامُّه وكلفتُه الماضية تبقى حيث كانت @return array{ok:bool, why?:string} */
    public static function move(User $u, AiDeployment $d, ?string $officeId): array
    {
        if (! self::ready()) return ['ok' => false, 'why' => 'المكاتب غير متاحة بعد'];
        if (! TwoPeople::isPerson($u) || ! Door::manages($u, (string) $d->company_id)) return ['ok' => false, 'why' => 'لا تملك نقله'];

        return DB::transaction(function () use ($d, $officeId) {
            // المكتبُ قبل الموظف، كما في الإغلاق
            if ($officeId !== null && ($no = self::cannotTake($officeId, (string) $d->company_id, true)) !== null) return ['ok' => false, 'why' => $no];
            $d = AiDeployment::query()->whereKey($d->id)->tap(fn ($q) => $q->lockForUpdate())->firstOrFail();
            if ($d->state === 'retired') return ['ok' => false, 'why' => 'انتهى عمل هذا الموظف الرقمي'];
            $before = $d->office_id;
            if ($before === $officeId) return ['ok' => true];
            $d->forceFill(['office_id' => $officeId])->save();
            hub_audit(self::AUDIT_MOVE, Staff::MODULE, $d->id, $d->name, ['before' => ['office_id' => $before], 'after' => ['office_id' => $officeId]]);

            return ['ok' => true];
        });
    }

    private static function tell(User $by, AiOffice $o): void
    {
        if ((string) $by->id === (string) $o->responsible_user_id) return;
        HubNotification::create(['user_id' => $o->responsible_user_id, 'kind' => 'workforce', 'text' => '🏢 أنت الآن مسؤول عن مكتب «' . $o->name . '» للموظفين الرقميين: ترى عملهم وكلفتهم، ولك أن توقفهم',
            'link' => route('ai.workforce', absolute: false), 'read' => false, 'created_at' => now()]);
    }

    /** ما تعرضه الشاشةُ والجوال @param Collection<int, AiDeployment> $seen من يراهم القارئ @return list<array<string, mixed>> */
    public static function cards(User $u, Collection $seen): array
    {
        $all = self::visible($u);
        $on = $all->isEmpty() ? collect() : AiHold::query()->where('lifted_at', null)->where('scope', 'office')->tap(fn ($q) => $q->whereIn('office_id', $all->pluck('id')))->pluck('office_id');

        return array_values($all->map(fn (AiOffice $o) => ['id' => $o->id, 'name' => $o->name, 'about' => $o->about, 'company' => ['id' => (string) $o->company_id, 'name' => (string) ($o->company?->name_ar ?: $o->company?->name_en)],
            'responsible' => ['id' => (string) $o->responsible_user_id, 'name' => (string) $o->responsible?->name], 'not_working' => self::unfit($o->responsible, (string) $o->company_id),
            'needs_review' => (bool) $o->needs_review, 'employees' => $seen->where('office_id', $o->id)->where('state', '!=', 'retired')->count(),
            'can' => ['stop' => ! $on->contains($o->id) && HoldBook::mayPlace($u, 'office', null, null, $o), 'manage' => self::mayNotChange($u, $o) === null]])->all());
    }
}
