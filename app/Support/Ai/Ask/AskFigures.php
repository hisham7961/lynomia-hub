<?php

namespace App\Support\Ai\Ask;

use App\Models\User;
use App\Support\Collaboration\NotificationLink;
use App\Support\Insights\Commerce\CustomerFollowUp;
use App\Support\Insights\Commerce\StockFollowUp;
use App\Support\Insights\Duties\DutyFollowUp;
use App\Support\Insights\Duties\PlanFollowUp;
use App\Support\Insights\Planning\BudgetFollowUp;
use App\Support\Insights\Planning\CashFollowUp;
use App\Support\Insights\Planning\Outlook;
use App\Support\Insights\Sales\SalesFollowUp;
use App\Support\Metrics\Commerce\PerRequest;

/**
 * الأرقامُ التي قاستها الأدواتُ خلف جواب — تعريفُها وفترتُها وشاشتُها، للويب والجوال.
 * والمساعدُ لا ينفّذ: من أراد المتابعةَ يُحال إلى الشاشة التي يقرّر فيها.
 */
final class AskFigures
{
    /**
     * @param  list<array<string, mixed>>  $sources  من `AskContext::sources` أو من جوابٍ محفوظ (بلا قيم)
     * @param  ?\DateTimeInterface  $asked  وقتُ السؤال في جوابٍ محفوظ
     * @return list<array{url: string, screen: ?array{name: string, params: array<string, string>}, can_follow_up: bool, items: list<array<string, string|bool|null>>, title?: string}>
     */
    public static function shape(User $u, array $sources, ?\DateTimeInterface $asked = null): array
    {
        $out = [];
        foreach ($sources as $s) {
            foreach ((array) ($s['measured'] ?? []) as $m) {
                if (! is_array($m) || ! is_string($url = $m['source'] ?? null)) continue;
                $screen = NotificationLink::screenOf($url);
                $out[$url] ??= ['url' => $url, 'screen' => $screen, 'can_follow_up' => match ($screen['name'] ?? '') {
                    'sales' => SalesFollowUp::mayDecide($u, (string) ($screen['params']['company'] ?? '')),
                    'stock' => (new StockFollowUp())->mayDecide($u, (string) ($screen['params']['company'] ?? '')),
                    'customers' => (new CustomerFollowUp())->mayDecide($u, (string) ($screen['params']['company'] ?? '')),
                    'compliance' => (($screen['params']['tab'] ?? '') === 'plans' ? new PlanFollowUp() : new DutyFollowUp())->mayDecide($u, (string) ($screen['params']['company'] ?? '')),
                    'outlook' => self::inOutlook($u, (string) ($screen['params']['company'] ?? ''), (string) ($screen['params']['basis'] ?? '')),
                    default => false,
                }, 'items' => []];
                $item = ['label' => (string) $m['label'], 'value' => isset($m['value']) ? (string) $m['value'] : null, 'unit' => (string) $m['unit'],
                    'currency' => $m['currency'] ?? null, 'definition' => (string) $m['definition'],
                    'from' => $m['period']['from'] ?? null, 'to' => $m['period']['to'] ?? null, 'as_of' => $m['as_of'] ?? null] + FigureAge::of($m, $asked) + (empty($m['expected']) ? [] : ['expected' => true]);
                if (! in_array($item, $out[$url]['items'], true)) $out[$url]['items'][] = $item;
            }
            // تقاريرُ دلّ عليها الجواب بلا أرقام: رابطُها من الأداة لا من النموذج
            foreach ((array) ($s['seen']['links'] ?? []) as $l) {
                if (is_array($l) && is_string($l['url'] ?? null)) $out[$l['url']] ??= ['url' => $l['url'], 'screen' => NotificationLink::screenOf($l['url']), 'can_follow_up' => false, 'items' => [], 'title' => (string) ($l['title'] ?? '')];
            }
        }

        return array_values($out);
    }

    /** «إلى أين نتجه» لا تعرض متابعةً إلا لنقدٍ يضيق أو مصروفٍ تجاوز، فلا زرَّ يقود إلى قسمٍ ليس فيها. ويُحسب مرّةً لأجوبة الخيط كلِّها */
    private static function inOutlook(User $u, string $company, string $basis): bool
    {
        if ($company === '' || (! (new CashFollowUp())->mayDecide($u, $company) && ! (new BudgetFollowUp())->mayDecide($u, $company))) return false;

        return PerRequest::once("outlook-follow:{$u->id}:{$company}:{$basis}", fn () => Outlook::follows($u, $company, $basis)) !== [];
    }
}
