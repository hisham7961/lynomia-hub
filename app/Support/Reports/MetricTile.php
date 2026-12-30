<?php

namespace App\Support\Reports;

use App\Models\Dashboard;
use App\Models\DashboardWidget;
use App\Models\User;
use App\Support\Platform\WidgetRegistry;

/**
 * **مؤشرٌ من تقريرٍ على لوحة** — الرقمُ الأوّلُ ومقارنتُه ورابطُه، من المحرّك نفسه.
 *
 * في اللوحة السؤالُ وحدَه (مفتاحُ التقرير ومرشّحاتُه)، والجوابُ يُقرأ بحقِّ من ينظر عند كلِّ فتح. فمن شورك اللوحةَ ولا
 * يفتح التقريرَ لا يرى رقمَه ولا اسمَه ولا شركتَه، ولا يُحفظ جوابٌ يبقى بعد سحب الحقّ.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Dashboards
 */
final class MetricTile
{
    public const KEY = 'metric';
    public const LIMIT = 8;   // في اللوحة الواحدة: كلُّ واحدٍ قراءةُ محرّك

    /** @return string|null سببُ ألّا يُضاف */
    public static function pin(Dashboard $board, ReportRun $run): ?string
    {
        if (in_array(self::KEY, WidgetRegistry::hiddenFor(), true)) return 'أخفيت بطاقةَ «مؤشرٌ من تقرير» في «التخصيص»، فلن يظهر المؤشر. أظهرها ثم أضفه';
        $config = ['report' => $run->def->key] + $run->filters->link();
        $mine = $board->widgets->where('widget_key', self::KEY);
        foreach ($mine as $w) if ((array) $w->config == $config) return 'هذا المؤشرُ في اللوحة من قبل';
        if ($mine->count() >= self::LIMIT) return 'في اللوحة ' . self::LIMIT . ' مؤشّراتٍ من التقارير، وهو حدُّها. أزل واحداً أوّلاً';
        DashboardWidget::create(['dashboard_id' => $board->id, 'widget_key' => self::KEY, 'config' => $config, 'x' => 0, 'y' => (int) $board->widgets->max('y') + 1, 'w' => 4, 'h' => 1]);

        return null;
    }

    /** لوحاتُه التي يعدّلها @return array<string, string> */
    public static function boards(User $u): array
    {
        return Dashboard::query()->where('owner_id', $u->id)->when(hub_is_owner($u), fn ($q) => $q->orWhereNotNull('role_id'))->orderBy('sort')->orderBy('name')->orderBy('id')->pluck('name', 'id')->all();
    }

    /** @param array<string, mixed> $config @return array<string, mixed>|null null = لا يفتحه هذا القارئ */
    public static function read(User $u, array $config): ?array
    {
        $run = self::run($u, $config);
        if ($run === null || $run->denied()) return null;
        $a = $run->answer();

        return ['title' => $a['title'], 'company' => $a['company']['name'], 'when' => $run->when(), 'headline' => $a['headline'], 'currency' => $a['currency_label'], 'reason' => $a['reason'],
            'against' => $run->against(), 'comparison_reason' => $a['comparison_reason'], 'complete' => $a['complete'], 'url' => $run->def->url($run->filters->link(), false)];
    }

    /** اسمُه في باني اللوحة لمن يفتحه @param array<string, mixed> $config */
    public static function name(User $u, array $config): string
    {
        $run = self::run($u, $config);

        return $run === null ? '📊 مؤشرٌ لا يفتح لحسابك' : "📊 {$run->def->title}، {$run->filters->words()}";
    }

    /** @param array<string, mixed> $config */
    private static function run(User $u, array $config): ?ReportRun
    {
        return is_string($key = $config['report'] ?? null) && is_string($config['company'] ?? null) ? ReportRun::open($u, $key, $config) : null;
    }
}
