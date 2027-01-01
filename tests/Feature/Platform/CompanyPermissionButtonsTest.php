<?php

namespace Tests\Feature\Platform;

use App\Models\Role;
use App\Models\User;
use App\Models\UserCompanyPermission;
use App\Support\Access\CompanyAuthority;
use App\Support\Law\EntityScope;
use App\Support\Platform\CompanyFeatures;
use App\Support\Platform\RecordCompany;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Tests\Support\HiddenFields\World;
use Tests\TestCase;

/** الزرُّ لا يُعرض حيث يُردّ: صفحةُ سجلٍّ في كلِّ وحدة، لمن دورُه يقرأ وله كلُّ فعلٍ في شركةٍ بعينها. */
class CompanyPermissionButtonsTest extends TestCase
{
    use World;

    /** أبوابٌ يسأل خادمُها عن سجلِّ التعليق بنفسه (`CommentActions::canModerate`) */
    private const ASKED_BY_RECORD = ['comments.pin', 'comments.resolve'];

    /** @return list<string> أبوابُ الكتابة التي تعرضها الصفحة */
    private function offered(string $html): array
    {
        $out = [];
        preg_match_all('~<form\b[^>]*>.*?</form>~su', $html, $m);
        foreach ($m[0] as $form) {
            if (! preg_match('~\baction="([^"]+)"~', $form, $a) || ! preg_match('~<form[^>]*method="post"~i', $form)) continue;
            $method = preg_match('~name="_method"\s+value="(\w+)"~i', $form, $x) ? strtoupper($x[1]) : 'POST';
            try {
                $out[] = (string) Route::getRoutes()->match(Request::create(html_entity_decode($a[1]), $method))->getName();
            } catch (\Throwable) {
                $out[] = $method . ' ' . $a[1];
            }
        }
        if (preg_match('~href="[^"]*/m/[a-z0-9_]+/[0-9a-f-]{36}/edit~', $html)) $out[] = 'm.edit';

        return array_values(array_unique($out));
    }

    public function test_a_record_page_offers_only_what_its_company_allows(): void
    {
        $this->seedCore();
        $this->makeReader();
        $this->mask('none');
        $this->seedWorld();
        // والملفُّ القانونيّ مفتوحٌ لشركاته: وحداتُه تُسأل كغيرها
        foreach ($this->ids['companies'] as $c) CompanyFeatures::set($this->owner, EntityScope::FEATURE, $c, true, 'اختبار');
        $read = ['companies' => ['v' => 1, 'lawPrivate' => 1], 'cases' => ['v' => 1, 'fieldsec' => 1], 'acts' => ['v' => 1, 'fieldsec' => 1]] + array_fill_keys(array_keys(hub_modules()), ['v' => 1]);
        $role = Role::create(['name' => 'يقرأ', 'scope' => 'all', 'flags' => [], 'matrix' => $read]);
        $mk = fn (string $n) => User::create(['name' => $n, 'email' => $n . '@t.local', 'password' => 'Secret!2026x', 'role_id' => $role->id, 'status' => 'نشط',
            'password_changed_at' => now(), 'companies' => $this->ids['companies']]);
        [$plain, $kid] = [$mk('plain'), $mk('kid')];
        $home = $this->ids['companies'][0];
        foreach (array_keys(hub_modules()) as $m) {
            $ops = array_values(array_filter(['a', 'e', 'd', ...array_keys(hub_fine_perms_for($m))], fn ($op) => CompanyAuthority::grantable($m, $op)));
            if ($ops) UserCompanyPermission::create(['user_id' => $kid->id, 'company_id' => $home, 'module' => $m, 'ops' => $ops, 'starts_at' => now(), 'reason' => 'اختبار الأزرار', 'granted_by' => $this->owner->id]);
        }

        $doors = config('hub_company_rights.doors');
        $more = $same = 0;
        $law = [];
        foreach (array_keys(hub_modules()) as $m) {
            foreach ([0, 1] as $r) {
                $url = '/m/' . $m . '/' . $this->ids[$m][$r];
                $was = $this->actingAs($plain)->get($url);
                $now = $this->actingAs($kid)->get($url);
                $this->assertSame($was->status(), $now->status(), $url . ' انفتح بمنحةِ فعل');
                if ($now->status() !== 200) continue;
                $extra = array_values(array_diff($this->offered((string) $now->getContent()), $this->offered((string) $was->getContent())));
                if (RecordCompany::of($m, $this->ids[$m][$r]) === $home) {
                    $this->assertSame([], array_values(array_filter($extra, fn ($d) => ! isset($doors[$d]) && ! in_array($d, self::ASKED_BY_RECORD, true))), $url . ' يعرض باباً يُردّ');
                    // والمحضرُ المعتمدُ لا يُعدّل بيد أحد
                    if (CompanyAuthority::grantable($m, 'e') && ! ($m === 'acts' && $r === 1)) $this->assertContains('m.edit', $extra, $url);
                    $more++;
                    if (in_array($m, ['acts', 'cases', 'letters'], true)) $law[$m] = array_merge($law[$m] ?? [], $extra);
                } else {
                    $this->assertSame([], $extra, $url . ' من شركةٍ أخرى ويعرض ما يُردّ');
                    $same++;
                }
            }
        }
        $this->assertSame(['acts', 'cases', 'letters'], collect($law)->keys()->sort()->values()->all());
        $this->assertContains('law.case.cost', $law['cases']);
        $this->assertGreaterThan(20, $more);
        $this->assertGreaterThan(20, $same);
    }
}
