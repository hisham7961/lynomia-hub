<?php

namespace Tests\Feature\Platform;

use App\Models\Company;
use App\Support\Insights\Duties\DutyBook;
use App\Support\Law\EntityScope;
use App\Support\Platform\CompanyFeatures;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/** الصفحةُ تسأل عن القدرات كلِّها مرّةً واحدة، والفعلُ يسأل القاعدةَ كلَّ مرّة */
class FeaturesAskedOncePerPageTest extends TestCase
{
    private string $a;

    private string $b;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedCore();
        [$this->a, $this->b] = [(string) Company::create(['name_ar' => 'ألِف'])->id, (string) Company::create(['name_ar' => 'باء'])->id];
        CompanyFeatures::set($this->owner, EntityScope::FEATURE, $this->a, true, 'تجربة');
        CompanyFeatures::set($this->owner, DutyBook::FEATURE, $this->b, true, 'تجربة');
        Route::any('/_features', function () {
            $ask = fn () => [CompanyFeatures::onlyEnabled(EntityScope::FEATURE), CompanyFeatures::onlyEnabled(DutyBook::FEATURE, [$this->a]), CompanyFeatures::on(DutyBook::FEATURE, $this->b)];
            DB::enableQueryLog();
            $first = $ask();
            $n = count(array_filter(DB::getQueryLog(), fn ($q) => preg_match('/from ["`]company_features/', $q['query']) === 1));
            DB::disableQueryLog();
            // أُطفئت في قاعدةٍ أخرى أثناء الطلب: لا حدثَ عندنا
            DB::table('company_features')->where('company_id', $this->a)->update(['enabled' => false]);
            $outside = $ask()[0];
            CompanyFeatures::set($this->owner, DutyBook::FEATURE, $this->b, false, 'إطفاء');

            return ['first' => $first, 'asked' => $n, 'outside' => $outside, 'after' => $ask()];
        });
    }

    public function test_a_page_asks_once_and_sees_what_it_writes_itself(): void
    {
        $this->getJson('/_features')->assertOk()->assertExactJson(['first' => [[$this->a], [], true], 'asked' => 1, 'outside' => [$this->a], 'after' => [[], [], false]]);
    }

    public function test_an_action_asks_every_time_so_a_switch_off_stops_it(): void
    {
        $this->postJson('/_features')->assertOk()->assertExactJson(['first' => [[$this->a], [], true], 'asked' => 3, 'outside' => [], 'after' => [[], [], false]]);
    }

    public function test_a_company_in_the_bin_is_closed_at_once(): void
    {
        Route::get('/_bin', function () {
            $was = CompanyFeatures::on(EntityScope::FEATURE, $this->a);
            Company::findOrFail($this->a)->delete();

            return [$was, CompanyFeatures::on(EntityScope::FEATURE, $this->a)];
        });
        $this->getJson('/_bin')->assertExactJson([true, false]);
    }
}
