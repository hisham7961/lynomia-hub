<?php

namespace Tests\Feature\Strategy;

use App\Models\Project;
use App\Models\User;
use App\Support\Insights\Strategy\Flow\FlowBook;
use App\Support\Insights\Strategy\Flow\Stages;
use App\Support\Insights\Strategy\SectionAccess;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/** شركةٌ يمرُّ عملُها بمراحله. واليومُ الثاني من يوليو 2026، التاسعةُ صباحاً */
trait FlowFixture
{
    use MarketFixture;

    /** يقرأ العمليات كلَّها ويكتب مهلَها */
    protected User $lead;

    protected Project $site;

    protected function bootFlow(): void
    {
        $this->bootStrategy();
        $this->feature(SectionAccess::VALUE);
        $this->lead = $this->reader([$this->co->id], self::flowMatrix());
        $this->site = $this->project('مستودع الشويخ');
    }

    /** @return array<string, array<string, int>> */
    protected static function flowMatrix(string ...$without): array
    {
        return array_diff_key(array_fill_keys(['okrs', 'tasks', 'tickets', 'requests', 'purchases', 'approvals'], ['v' => 1, 'a' => 1, 'e' => 1]), array_flip($without));
    }

    /** سجلٌّ يمرُّ بمراحله: وقتُ دخول كلِّ مرحلةٍ ثم المرحلة @param array<string, string> $path @param array<string, mixed> $x */
    protected function goes(array $path, string $module = 'tickets', array $x = []): Model
    {
        $now = now();
        $class = '\\App\\Models\\' . hub_mod($module)['model'];
        $m = null;
        foreach ($path as $at => $stage) {
            $this->travelTo($at);
            if ($m === null) $m = $class::create($x + ['status' => $stage] + self::must($module) + ($module === 'requests' ? ['project_id' => $this->site->id] : ['company_id' => $this->co->id]));
            else $m->refresh()->update(['status' => $stage]);
        }
        $this->travelTo($now);

        return $m;
    }

    /** خمسُ تذاكرَ حُلّت: بقيت جديدةً ساعاتٍ، ثم قيد المعالجة أياماً */
    protected function solved(string $day = '2026-06-01'): void
    {
        foreach ([1 => 1, 2 => 2, 3 => 3, 4 => 4, 50 => 5] as $hours => $days) {
            $at = \Illuminate\Support\Carbon::parse("{$day} 09:00");
            $this->goes([$at->toDateTimeString() => 'جديدة', $at->copy()->addHours($hours)->toDateTimeString() => 'قيد المعالجة', $at->copy()->addHours($hours)->addDays($days)->toDateTimeString() => 'تم الحل']);
        }
    }

    /** @return array<string, mixed> */
    protected function flow(string $module = 'tickets', int $days = 90, ?User $u = null): array
    {
        return FlowBook::one($u ?? $this->lead, (string) $this->co->id, $module, $days);
    }

    /** @param array<string, mixed> $p @return array<string, mixed> */
    protected static function at(array $p, string $stage): array
    {
        return array_values(array_filter($p['stages'], fn (array $s) => $s['name'] === $stage))[0];
    }

    /** @return list<string> عناوينُ تنبيهات المهل القائمة */
    protected function lateness(): array
    {
        return DB::table('alert_instances')->where('dedup_key', 'like', 'value:stage:%')->where('status', '!=', 'resolved')->orderBy('id')->pluck('title')->map('strval')->all();
    }

    /** @return array<string, string> */
    private static function must(string $module): array
    {
        return match ($module) {
            'tickets' => ['subject' => 'الطابعةُ لا تعمل'],
            'purchases' => ['doc_no' => 'PO-' . DB::table('purchases')->count()],
            'approvals' => ['title' => 'صرفُ سلفة', 'type' => 'أخرى'],
            default => ['title' => 'جردُ الرفوف'],
        };
    }

    /** @return list<string> */
    protected static function modules(): array
    {
        return array_keys(Stages::ALL);
    }
}
