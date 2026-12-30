<?php

namespace App\Support\Ai\Workforce;

use App\Models\AiDeployment;
use App\Models\AiDeploymentVersion;
use App\Models\AiRun;
use App\Models\User;
use App\Support\Platform\CompanyFeatures;
use App\Support\Platform\Redactor;
use App\Support\Platform\TwoPeople;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * **من هم وبأيّ شروط:** يُكتب موظفٌ رقميّ ونسختُه مسودةً، ويعتمدها غيرُ كاتبها، ثم لا تتغيّر.
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Workforce/Staff/Terms.php
 */
final class Staff
{
    /** وحدةُ التدقيق */
    public const MODULE = 'ai_workforce';

    public const AUDIT_DRAFT = 'كتابة شروط موظف رقمي';

    public const AUDIT_APPROVE = 'اعتماد شروط موظف رقمي';

    public const AUDIT_REJECT = 'رفض شروط موظف رقمي';

    public const AUDIT_RETIRE = 'إنهاء عمل موظف رقمي';

    public const CADENCES = ['daily' => 'كل يوم', 'weekly' => 'كل أسبوع'];

    public const STATES = ['draft' => 'لم تُعتمد شروطه بعد', 'active' => 'يعمل', 'retired' => 'انتهى عمله'];

    /** @return Collection<int, AiDeployment> ما يراه هذا القارئ، القائمُ أوّلاً */
    public static function visible(User $u): Collection
    {
        if (! Door::open($u)) return collect();

        return AiDeployment::query()->with(['version.responsible', 'responsible', 'company'])->oldest('created_at')->oldest('id')->get()
            ->filter(fn (AiDeployment $d) => Door::sees($u, $d))->sortBy(fn (AiDeployment $d) => $d->state === 'retired' ? 1 : 0)->values();
    }

    public static function find(User $u, string $id): ?AiDeployment
    {
        $d = AiDeployment::query()->with(['version.responsible', 'responsible', 'company'])->find($id);

        return $d !== null && Door::sees($u, $d) ? $d : null;
    }

    /** شركاتٌ يُكتب فيها موظفٌ رقميّ: مفعَّلةٌ وله إدارتُها @return array<string, string> */
    public static function companies(User $u): array
    {
        $on = CompanyFeatures::onlyEnabled(Judge::FEATURE, hub_company_ids($u));

        return \App\Models\Company::query()->tap(fn ($q) => $q->whereIn('id', $on))->oldest('name_ar')->oldest('id')->get()->filter(fn ($c) => Door::manages($u, (string) $c->id))
            ->mapWithKeys(fn ($c) => [(string) $c->id => (string) ($c->name_ar ?: $c->name_en)])->all();
    }

    /** من يصلح مسؤولاً في هذه الشركة @return array<string, string> */
    public static function people(string $companyId): array
    {
        return User::query()->where('status', User::STATUS_ACTIVE)->with('role')->oldest('name')->oldest('id')->get()
            ->filter(fn (User $p) => Acting::unfit($p, $companyId) === null)->mapWithKeys(fn (User $p) => [(string) $p->id => (string) $p->name])->all();
    }

    /** لماذا لا تُكتب هذه الشروط؟ null = صالحة @param array<string, mixed> $t */
    private static function badTerms(array $t, string $roleKey, string $companyId): ?string
    {
        $role = Roles::get($roleKey);
        if ($role === null) return 'دور غير معروف';
        if ($t['skills'] === [] || array_diff($t['skills'], $role['skills']) !== []) return 'اختر مهارة واحدة على الأقل من مهارات الدور';
        if ($t['level'] < 1 || $t['level'] > Acts::MAX_LEVEL) return 'المستوى بين 1 و' . Acts::MAX_LEVEL;
        if ($t['level'] >= Acts::LEVELS[Acts::OWN_ROUND] && ! isset(self::CADENCES[(string) $t['cadence']])) return 'المستوى الثالث يحتاج موعداً لدورته';
        if ($t['run_cap_micro'] === null || $t['month_cap_micro'] === null) return 'اكتب سقف الكلفة مبلغاً موجباً بالدولار';
        if ($t['run_cap_micro'] > $t['month_cap_micro']) return 'سقف الجولة أكبر من سقف الشهر';

        return self::badPerson(User::query()->find($t['responsible_user_id']), $companyId, $t['skills']);
    }

    /** @param list<string> $skills */
    private static function badPerson(?User $p, string $companyId, array $skills): ?string
    {
        if (($no = Acting::unfit($p, $companyId)) !== null || $p === null) return $no;
        $missing = array_diff($skills, Acting::lends($p, $companyId, $skills));

        return $missing === [] ? null : 'الشخص المسؤول لا يرى الآن ما تقرؤه هذه المهارة، أو أن مصدرها غير مفعّل للشركة: ' . implode('، ', array_map(Roles::skill(...), $missing));
    }

    /** @param array<string, mixed> $in @return array<string, mixed> */
    private static function terms(array $in): array
    {
        $level = (int) ($in['level'] ?? 1);
        $skills = array_values(array_unique(array_filter((array) ($in['skills'] ?? []), 'is_string')));
        sort($skills);

        return ['responsible_user_id' => (string) ($in['responsible'] ?? ''), 'skills' => $skills, 'level' => $level,
            'cadence' => $level >= Acts::LEVELS[Acts::OWN_ROUND] ? (string) ($in['cadence'] ?? '') : null,
            'run_cap_micro' => Money::micro((string) ($in['run_cap'] ?? '')), 'month_cap_micro' => Money::micro((string) ($in['month_cap'] ?? '')),
            'instructions' => ($i = mb_substr(trim(Redactor::text((string) ($in['instructions'] ?? ''))), 0, 1000)) === '' ? null : $i];
    }

    /** @param array<string, mixed> $in @return array{ok:bool, why?:string, deployment?:AiDeployment} */
    public static function create(User $u, array $in): array
    {
        $company = (string) ($in['company'] ?? '');
        if (! TwoPeople::isPerson($u) || ! isset(self::companies($u)[$company])) return ['ok' => false, 'why' => 'لا تملك إنشاء موظف رقمي في هذه الشركة'];
        $name = mb_substr(trim(Redactor::text((string) ($in['name'] ?? ''))), 0, 80);
        if ($name === '') return ['ok' => false, 'why' => 'اكتب اسماً للموظف الرقمي'];
        $role = (string) ($in['role'] ?? '');
        $t = self::terms($in);
        if (($no = self::badTerms($t, $role, $company)) !== null) return ['ok' => false, 'why' => $no];

        return DB::transaction(function () use ($u, $company, $name, $role, $t) {
            $d = AiDeployment::create(['name' => $name, 'role_key' => $role, 'company_id' => $company, 'state' => 'draft', 'responsible_user_id' => $t['responsible_user_id'], 'created_by' => $u->id]);
            self::write($u, $d, $t);

            return ['ok' => true, 'deployment' => $d];
        });
    }

    /** نسخةٌ جديدة، أو تحريرُ المسودة القائمة. والساريةُ تبقى حتى تُعتمد غيرُها @param array<string, mixed> $in @return array{ok:bool, why?:string} */
    public static function draft(User $u, AiDeployment $d, array $in): array
    {
        if (! TwoPeople::isPerson($u) || ! Door::manages($u, $d->company_id)) return ['ok' => false, 'why' => 'لا تملك كتابة شروطه'];
        if ($d->state === 'retired') return ['ok' => false, 'why' => 'انتهى عمل هذا الموظف الرقمي'];
        $t = self::terms($in);
        if (($no = self::badTerms($t, $d->role_key, $d->company_id)) !== null) return ['ok' => false, 'why' => $no];
        DB::transaction(fn () => self::write($u, $d, $t));

        return ['ok' => true];
    }

    /** @param array<string, mixed> $t */
    private static function write(User $u, AiDeployment $d, array $t): void
    {
        AiDeployment::query()->whereKey($d->id)->tap(fn ($q) => $q->lockForUpdate())->first(['id']);
        $open = AiDeploymentVersion::query()->where('deployment_id', $d->id)->where('state', 'draft')->latest('number')->first();
        // من حرّر المسودةَ صار كاتبَها: لا يعتمد أحدٌ ما كتبه بتحريرِ ما كتبه غيرُه
        $v = $open ?? new AiDeploymentVersion(['deployment_id' => $d->id, 'state' => 'draft', 'number' => 1 + (int) AiDeploymentVersion::query()->where('deployment_id', $d->id)->max('number')]);
        $v->fill($t + ['created_by' => $u->id])->save();
        if ($d->version_id === null) $d->forceFill(['responsible_user_id' => $t['responsible_user_id']])->save();
        hub_audit(self::AUDIT_DRAFT, self::MODULE, $d->id, $d->name, ['after' => ['version' => $v->number] + self::shown($v)]);
    }

    /** @return array<string, mixed> */
    private static function shown(AiDeploymentVersion $v): array
    {
        return ['responsible' => $v->responsible_user_id, 'skills' => implode(',', (array) $v->skills), 'level' => $v->level, 'cadence' => $v->cadence, 'run_cap_usd' => Money::usd($v->run_cap_micro), 'month_cap_usd' => Money::usd($v->month_cap_micro)];
    }

    /**
     * لماذا لا يحسم هذا الشخصُ هذه المسودة؟ null = يحسمها. غيرُ كاتبها، ومعها موافقةُ من سيُسأل عنه: إمّا أنه كتبها أو أنه يعتمدها.
     * والمالكُ مستثنىً من الاثنين ويُسجَّل استثناؤه.
     */
    public static function cannotDecide(User $u, AiDeployment $d, AiDeploymentVersion $v): ?string
    {
        if (! TwoPeople::isPerson($u) || hub_is_client($u) || ! Acting::inCompany($u, $d->company_id)) return 'لا تملك اعتماد شروطه';
        if ($d->state === 'retired' || $v->state !== 'draft') return 'هذه النسخة حُسمت من قبل';
        if (hub_is_owner($u)) return null;
        $answers = (string) $v->responsible_user_id === (string) $u->id;
        if (! $answers && ! Door::manages($u, $d->company_id)) return 'لا تملك اعتماد شروطه';
        if (TwoPeople::blocks($u, $v)) return 'كتبتها أنت، فيعتمدها غيرك';

        return $answers || (string) $v->created_by === (string) $v->responsible_user_id ? null : 'يعتمدها الشخص المسؤول المذكور فيها، أو مالك النظام';
    }

    /** @return array{ok:bool, why?:string} */
    public static function approve(User $u, AiDeployment $d, AiDeploymentVersion $v): array
    {
        return DB::transaction(function () use ($u, $d, $v) {
            $d = AiDeployment::query()->whereKey($d->id)->tap(fn ($q) => $q->lockForUpdate())->firstOrFail();
            $v = AiDeploymentVersion::query()->whereKey($v->id)->where('deployment_id', $d->id)->tap(fn ($q) => $q->lockForUpdate())->firstOrFail();
            if (($no = self::cannotDecide($u, $d, $v)) !== null) return ['ok' => false, 'why' => $no];
            // ما صلح يوم كُتب قد لا يصلح اليوم
            if (($no = self::badPerson(User::query()->find($v->responsible_user_id), $d->company_id, (array) $v->skills)) !== null) return ['ok' => false, 'why' => $no];
            $v->forceFill(['digest' => $v->seal(), 'state' => 'approved', 'decided_by' => $u->id, 'decided_at' => now()])->save();
            $before = $d->version_id;
            $d->forceFill(['version_id' => $v->id, 'state' => 'active', 'responsible_user_id' => $v->responsible_user_id])->save();
            hub_audit(self::AUDIT_APPROVE, self::MODULE, $d->id, $d->name, ['before' => ['version_id' => $before], 'after' => ['version' => $v->number, 'digest' => $v->digest] + self::shown($v)]);
            TwoPeople::recordOwner($u, self::MODULE, $v, 'approved');

            return ['ok' => true];
        });
    }

    /** @return array{ok:bool, why?:string} */
    public static function reject(User $u, AiDeployment $d, AiDeploymentVersion $v, string $why): array
    {
        $why = mb_substr(trim(Redactor::text($why)), 0, 300);
        if ($why === '') return ['ok' => false, 'why' => 'اكتب سبب الرفض'];

        return DB::transaction(function () use ($u, $d, $v, $why) {
            $v = AiDeploymentVersion::query()->whereKey($v->id)->where('deployment_id', $d->id)->tap(fn ($q) => $q->lockForUpdate())->firstOrFail();
            if (($no = self::cannotDecide($u, $d, $v)) !== null) return ['ok' => false, 'why' => $no];
            $v->forceFill(['state' => 'rejected', 'decided_by' => $u->id, 'decided_at' => now(), 'decision_note' => $why])->save();
            hub_audit(self::AUDIT_REJECT, self::MODULE, $d->id, $d->name, ['reason' => $why, 'after' => ['version' => $v->number]]);

            return ['ok' => true];
        });
    }

    /** ينتهي عملُه: لا يُمحى هو ولا ما عمله، وما بيده من مهامّ يعود بلا مسؤول @return array{ok:bool, why?:string} */
    public static function retire(User $u, AiDeployment $d, string $why): array
    {
        if (! TwoPeople::isPerson($u) || ! Door::manages($u, $d->company_id)) return ['ok' => false, 'why' => 'لا تملك إنهاء عمله'];
        $why = mb_substr(trim(Redactor::text($why)), 0, 300);
        if ($why === '') return ['ok' => false, 'why' => 'اكتب السبب'];

        return DB::transaction(function () use ($d, $why) {
            $d = AiDeployment::query()->whereKey($d->id)->tap(fn ($q) => $q->lockForUpdate())->firstOrFail();
            if ($d->state === 'retired') return ['ok' => false, 'why' => 'انتهى عمله من قبل'];
            $d->forceFill(['state' => 'retired'])->save();
            foreach (AiRun::query()->where('deployment_id', $d->id)->tap(fn ($q) => $q->whereIn('state', ['queued', 'running', 'held', 'blocked']))->oldest('id')->tap(fn ($q) => $q->lockForUpdate())->get() as $r) Orders::close($r, 'انتهى عمل الموظف الرقمي');
            hub_audit(self::AUDIT_RETIRE, self::MODULE, $d->id, $d->name, ['reason' => $why]);

            return ['ok' => true];
        });
    }
}
