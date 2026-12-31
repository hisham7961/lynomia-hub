<?php

namespace Tests\Feature\Law;

use App\Models\Attachment;
use App\Models\Company;
use App\Models\Document;
use App\Models\GovernanceAct;
use App\Models\LegalCase;
use App\Models\LegalEntity;
use App\Models\LegalEntityCompany;
use App\Models\Role;
use App\Models\User;
use App\Support\Ai\Ask\AskPolicy;
use App\Support\Documents\DocumentPolicy;
use App\Support\Documents\Privilege;
use App\Support\Law\ActDesk;
use App\Support\Law\EntityScope;
use App\Support\Law\Facts\FactBook;
use App\Support\Law\LinkDesk;
use App\Support\Platform\CompanyFeatures;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\Feature\Mobile\InteractsWithMobileAuth;

/** ثلاثُ شركات: المفعَّلةُ الأوليان، والثالثةُ مطفأة. واليومُ ثابت */
trait LawFixture
{
    use InteractsWithMobileAuth;

    protected const READ = ['v' => 1, 'lawView' => 1];

    protected const WRITE = ['v' => 1, 'lawView' => 1, 'lawEdit' => 1, 'lawPrivate' => 1];

    protected Company $co;

    protected Company $sister;

    protected Company $off;

    protected function bootLaw(string $now = '2027-03-10 09:00'): void
    {
        $this->travelTo(CarbonImmutable::parse($now, config('app.timezone')));
        $this->seedCore();
        Storage::fake('local');
        $this->co = Company::create(['name_ar' => 'متجرُ الواحة', 'country' => 'الكويت', 'type' => 'ذ.م.م', 'reg_no' => '448812', 'currency' => 'د.ك', 'status' => 'نشطة', 'founded' => '2019-05-01']);
        $this->sister = Company::create(['name_ar' => 'توصيلُ الواحة', 'country' => 'الكويت', 'reg_no' => '448812', 'status' => 'نشطة']);
        $this->off = Company::create(['name_ar' => 'مصنعُ التلّ', 'country' => 'الكويت', 'status' => 'نشطة']);
        foreach ([$this->co, $this->sister] as $c) CompanyFeatures::set($this->owner, EntityScope::FEATURE, (string) $c->id, true, 'تجربة');
    }

    /** اختار كلمةَ مروره بنفسه (`password_set_by` فارغ)، وإلا نُسبت إلى من دخل الاختبارُ به @param array<string, int> $companies مفاتيحُ `companies` @param list<string>|null $only شركاتُه @param array<string, mixed> $role */
    protected function person(array $companies = self::READ, ?array $only = null, array $role = []): User
    {
        $matrix = ($role['matrix'] ?? []) + ['companies' => $companies];
        $r = Role::create(['matrix' => $matrix] + $role + ['name' => 'دور ' . Str::random(6), 'scope' => 'all', 'flags' => []]);

        return User::create(['name' => 'شخص ' . Str::random(5), 'email' => Str::random(9) . '@example.test', 'password' => 'Secret!2026x', 'password_set_by' => null, 'role_id' => $r->id, 'status' => 'نشط', 'password_changed_at' => now(), 'companies' => $only ?? [$this->co->id]]);
    }

    /** @param array<string, mixed> $a */
    protected function entity(array $a = []): LegalEntity
    {
        return LegalEntity::query()->create($a + ['name_ar' => 'شركة الواحة للتجارة ذ.م.م', 'country' => 'KW', 'form' => 'ذ.م.م', 'registration_no' => '448812', 'currency' => 'KWD', 'formed_on' => '2019-05-01', 'status' => 'active']);
    }

    /** @param array<string, mixed> $a */
    protected function lawsuit(array $a = []): LegalCase
    {
        return LegalCase::query()->create($a + ['title' => 'نزاعُ توريدٍ مع المورّد', 'company_id' => $this->co->id, 'kind' => 'نزاع', 'opponent' => 'شركة التوريد', 'status' => 'قيد النظر']);
    }

    /** ورقةٌ موقعةٌ في الملفات @param array<string, mixed> $a */
    protected function signed(array $a = []): Document
    {
        return Document::query()->create($a + ['name' => 'محضرٌ موقَّع', 'company_id' => $this->co->id, 'att_id' => 'hub/minutes-' . Str::random(6) . '.pdf', 'doc_status' => 'فعال']);
    }

    /** محضرٌ مسودةٌ لا ينقصه شيء @param array<string, mixed> $a */
    protected function minutes(array $a = []): GovernanceAct
    {
        return GovernanceAct::query()->create($a + ['title' => 'محضرُ الجمعية العادية', 'company_id' => $this->co->id, 'kind' => 'اجتماع جمعية', 'body' => 'الجمعية العامة العادية', 'minute_no' => '14', 'decided_on' => '2027-03-01',
            'resolution' => 'إقرارُ الميزانية', 'document_id' => array_key_exists('document_id', $a) ? null : $this->signed()->id]);
    }

    /** يكتب المحاضر @param array<string, int> $acts @param list<string>|null $only @param array<string, mixed> $role */
    protected function secretary(array $acts = ['v' => 1, 'a' => 1, 'e' => 1, 'd' => 1, 'fieldsec' => 1, 'export' => 1], ?array $only = null, array $role = []): User
    {
        return $this->person(['v' => 1, 'lawView' => 1, 'lawPrivate' => 1], $only, ['matrix' => ($role['matrix'] ?? []) + ['acts' => $acts, 'files' => ['v' => 1]]] + $role);
    }

    /** ويعتمدها @param array<string, mixed> $role */
    protected function approver(array $role = []): User
    {
        return $this->secretary(['v' => 1, 'e' => 1, 'approve' => 1, 'fieldsec' => 1], null, $role);
    }

    /** طلبه واحدٌ واعتمده آخر */
    protected function approved(?GovernanceAct $a = null): GovernanceAct
    {
        $a ??= $this->minutes();
        $this->actingAs($by = $this->secretary());
        ActDesk::ask($by, $a, GovernanceAct::APPROVED);
        $this->actingAs($by = $this->approver());
        $this->unasked(fn () => ActDesk::decide($by, $a, true, ActDesk::seen($a->fresh())));

        return $a->fresh();
    }

    /**
     * المكتبُ يُنادى مباشرةً بعد طلبٍ سبقه في الاختبار: لا جلسةَ له يُسأل فيها «من أنت». والسؤالُ نفسُه في اختبارات الأبواب
     *
     * @template T
     *
     * @param  callable(): T  $do
     * @return T
     */
    protected function unasked(callable $do): mixed
    {
        $was = app('request');
        app()->instance('request', \Illuminate\Http\Request::create('/'));
        try {
            return $do();
        } finally {
            app()->instance('request', $was);
        }
    }

    /** ربطٌ تُحقِّق منه */
    protected function linked(LegalEntity $e, Company $c): LegalEntityCompany
    {
        return LegalEntityCompany::query()->create(['legal_entity_id' => $e->id, 'company_id' => $c->id, 'state' => 'verified', 'verified_at' => now()]);
    }

    /** @param array<string, string> $value */
    protected function fact(LegalEntity|Company $of, string $key, array $value, string $from = '2024-01-01', ?string $to = null, string $grade = 'asserted'): \App\Models\LegalEntityFact
    {
        return FactBook::insert($of, $key, $value, $from, $to, ['provenance' => $grade, 'created_by' => $this->owner->id]);
    }

    protected function confirmed(User $u): static
    {
        return $this->actingAs($u)->withSession(['stepup.ok_until' => now()->addMinutes(10)->timestamp]);
    }

    /** مرفقٌ على سجلّ، وملفُّه على القرص */
    protected function paper(string $module, string $record, string $name = 'مشورةُ المكتب.txt', string $bytes = 'رأيُ المحامي في النزاع'): Attachment
    {
        $pdf = str_ends_with($name, '.pdf');
        Storage::disk('local')->put($path = 'hub/att/' . Str::random(10) . ($pdf ? '.pdf' : '.txt'), $bytes);

        return Attachment::create(['module' => $module, 'record_id' => $record, 'disk' => 'local', 'path' => $path, 'original_name' => $name, 'mime' => $pdf ? 'application/pdf' : 'text/plain', 'size' => strlen($bytes), 'checksum' => hash('sha256', $bytes), 'uploaded_by' => $this->owner->id]);
    }

    /** يعدّل العقودَ والملفات ويصدّرها ويقرأ التدقيق، ويسأل «اسأل Hub» @param array<string, int> $companies @param array<string, mixed> $role @param list<string>|null $only */
    protected function clerk(array $companies = self::READ, array $role = [], ?array $only = null): User
    {
        $all = ['v' => 1, 'a' => 1, 'e' => 1, 'd' => 1, 'export' => 1, 'attach' => 1];

        return $this->person($companies, $only, $role + ['matrix' => ['contracts' => $all, 'files' => $all, 'projects' => $all, 'cases' => ['v' => 1]], 'flags' => ['audit' => 1, 'exp' => 1, AskPolicy::FLAG => 1]]);
    }

    /** ويحمل إذنَ الأوراق السرية مهنياً @param array<string, mixed> $role */
    protected function counsel(array $role = []): User
    {
        return $this->clerk(self::READ + [DocumentPolicy::PRIVILEGED => 1], $role);
    }

    /** ورقةٌ وُسمت، بيد من يحمل إذنَها */
    protected function privileged(Document|Attachment $paper, string $why = 'مشورةُ المكتب في نزاع التوريد'): Document|Attachment
    {
        $was = auth()->user();
        $this->actingAs($by = $this->counsel());
        Privilege::mark($by, $paper, $why);
        $was === null ? auth()->logout() : $this->actingAs($was);

        return $paper->refresh();
    }

    /** من هاتفه */
    protected function phone(User $u): static
    {
        return $this->withHeaders($this->bearer($this->mobileLogin($u)['access_token']));
    }

    /** ما في جوابٍ من كلام: JSON يهرّب العربية، فلا يُبحث فيها بنصِّه */
    protected function words(\Illuminate\Testing\TestResponse $r): string
    {
        return (string) json_encode($r->json(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    protected function seen(LegalEntityCompany $l): string
    {
        return LinkDesk::seen($l->fresh());
    }

    /** ما قيل حين رُدّ @return array<string, list<string>> */
    protected function refusal(callable $do): array
    {
        try {
            $do();
        } catch (ValidationException $x) {
            return $x->errors();
        }
        $this->fail('مرّ ما يجب أن يُردّ');
    }
}
