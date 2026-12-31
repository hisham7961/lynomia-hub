<?php

namespace Tests\Feature\Platform;

use App\Models\HubNotification;
use App\Models\User;
use App\Support\Collaboration\NotificationLink;
use App\Support\Insights\Duties\DutyBook;
use App\Support\Insights\Strategy\PlanAccess;
use App\Support\Platform\CompanyFeatures;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Mobile\InteractsWithMobileAuth;
use Tests\Feature\Workforce\DigitalCase;

/** قائمةُ الإشعارات تسأل عن كلِّ ما وراءها مرّةً للدفعة، وجوابُها جوابُ السؤال عن كلِّ إشعارٍ وحدَه */
class NoticesTogetherTest extends DigitalCase
{
    use InteractsWithMobileAuth;

    /** @return array<string, list<string>> لكلِّ شاشةٍ رابطُها في شركته ثم في شركةٍ أخرى */
    private function links(): array
    {
        CompanyFeatures::set($this->owner, PlanAccess::FEATURE, (string) $this->alpha->id, true, 'تجربة');
        CompanyFeatures::set($this->owner, DutyBook::FEATURE, (string) $this->alpha->id, true, 'تجربة');
        $plan = fn ($c) => \App\Models\Strategy\Plan::create(['company_id' => $c->id, 'name' => 'خطة ' . $c->id, 'created_by' => $this->owner->id])->id;
        $mine = $this->hired();
        $away = \App\Models\AiDeployment::create(['name' => 'بعيد', 'role_key' => 'stock_watcher', 'company_id' => $this->beta->id, 'state' => 'draft', 'responsible_user_id' => $this->owner->id, 'created_by' => $this->owner->id]);
        $of = fn (string $route, array $x = []) => array_map(fn ($c) => route($route, ['company' => (string) $c->id] + $x, false), [$this->alpha, $this->beta]);

        return ['workforce' => [route('ai.workforce.show', $mine->id, false), route('ai.workforce.show', $away->id, false)], 'plan' => [route('strategy.show', $plan($this->alpha), false), route('strategy.show', $plan($this->beta), false)],
            'gone' => [route('ai.workforce.show', '00000000-0000-4000-8000-000000000001', false), route('strategy.show', '00000000-0000-4000-8000-000000000001', false)],
            'sales' => $of('companysales.index'), 'stock' => $of('companystock.index'), 'customers' => $of('companycustomers.index'), 'books' => $of('companybooks.index'), 'compliance' => $of('compliance.board'),
            'outlook' => $of('companyoutlook.index'), 'outlook_budget' => $of('companyoutlook.index', ['part' => 'budget']), 'quality' => $of('sources.quality', ['area' => 'books']), 'report' => array_map(fn ($c) => route('reportcenter.index', [], false) . '/sales_summary?company=' . $c->id, [$this->alpha, $this->beta]),
            'none' => ['', '/tasks']];
    }

    private function notice(User $u, string $link): HubNotification
    {
        return HubNotification::create(['user_id' => $u->id, 'kind' => 'x', 'text' => 'نصُّ الإشعار', 'link' => $link === '' ? null : $link, 'created_at' => now()]);
    }

    public function test_a_list_of_notices_asks_once_for_what_is_behind_them_all(): void
    {
        $links = $this->links();
        foreach (['/api/mobile/v1/notifications' => true, '/notifications' => false, '/notifications/mini' => false] as $url => $mobile) {
            $u = $this->lead->fresh();
            $this->app['auth']->forgetGuards();
            if ($mobile) $this->withHeaders($this->bearer($this->mobileLogin($u)['access_token']));
            else $this->flushHeaders()->actingAs($u);
            foreach ($links as $kind => [$here, $away]) {
                HubNotification::query()->delete();
                $count = function (int $add) use ($u, $here, $away, $url): int {
                    foreach (range(1, $add) as $i) [$this->notice($u, $here), $this->notice($u, $away)];
                    $n = 0;
                    $on = true;
                    DB::listen(function () use (&$n, &$on) {
                        if ($on) $n++;
                    });
                    $this->get($url)->assertOk();
                    $on = false;

                    return $n;
                };
                $count(1);
                $two = $count(1);
                $this->assertLessThanOrEqual($two + 1, $count(4), "{$url}: {$kind} ({$two})");
            }
        }
    }

    public function test_the_answer_for_a_list_is_the_answer_for_each_alone(): void
    {
        $links = $this->links();
        $blind = $this->person('لا يرى المبالغ', [$this->alpha->id], ['tasks' => ['v' => 1]]);
        $far = $this->person('شركةٌ أخرى', [$this->beta->id]);
        $seen = [];
        foreach ([$this->owner, $this->lead, $blind, $far] as $u) {
            $all = [];
            foreach ($links as $kind => $two) foreach ($two as $i => $link) $all["{$kind}/{$i}"] = $this->notice($u, $link);
            $once = NotificationLink::together($all);
            foreach ($all as $k => $n) {
                $alone = hub_notification_text($u, $n);
                $this->assertSame($alone, hub_notification_text($u, $n, $once), "{$u->name}: {$k}");
                $seen[$u->name][$k] = $alone === 'نصُّ الإشعار';
            }
        }
        // من له الشركةُ يقرأ ما يخصّها وحدَها، ومن ليست له لا يقرأ منه شيئاً، وما لا شركةَ له يُقرأ
        $mine = $seen[$this->lead->name];
        $this->assertSame([true, false, false, true, false, true], [$mine['workforce/0'], $mine['workforce/1'], $mine['gone/0'], $mine['sales/0'], $mine['sales/1'], $mine['none/0']]);
        $this->assertSame([false, true, false, true], [$seen[$far->name]['workforce/0'], $seen[$far->name]['workforce/1'], $seen[$far->name]['sales/0'], $seen[$far->name]['none/1']]);
        $this->assertFalse($seen[$blind->name]['sales/0']);
        $this->assertTrue($seen[$this->owner->name]['plan/0']);
        $this->assertFalse($seen[$this->owner->name]['plan/1'], 'خطةُ شركةٍ لم تُفعَّل فيها');
    }
}
