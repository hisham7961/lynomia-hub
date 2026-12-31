<?php

namespace App\Support\Insights\Changes;

use App\Support\Insights\Commerce\CaseFollowUp;
use App\Support\Insights\Commerce\CaseWatch;
use Illuminate\Support\Facades\DB;

/**
 * راصدُ مجموعةٍ من الكواشف على `AlertEngine` القائم: لكلِّ ملاحظةٍ تنبيهٌ واحد، يُغلق حين تزول.
 *
 * والمجهولُ لكلِّ كاشفٍ وحدَه: دفترٌ لم يكتمل استيرادُه يُبقي تنبيهاتِه، ولا يوقف النظرَ في الدفعات.
 * والخاناتُ محدودةٌ في `CaseWatch`، فالهامشُ أوّلاً ثم المصروفاتُ ثم الدفعات: عشرُ دفعاتٍ كبيرةٍ لا تُسكت هبوطَ الهامش.
 */
final class ChangeWatch extends CaseWatch
{
    public function __construct(private readonly string $group)
    {
        if (! isset(ChangeCatalogue::GROUPS[$group])) throw new \InvalidArgumentException("مجموعةٌ غيرُ معروفة: {$group}");
    }

    public function feature(): string
    {
        return ChangeCatalogue::FEATURE;
    }

    public function domain(): string
    {
        return ChangeCatalogue::GROUPS[$this->group]['domain'];
    }

    public function kind(): string
    {
        return $this->domain() . '_followup';
    }

    public function module(): string
    {
        return ChangeCatalogue::GROUPS[$this->group]['module'];
    }

    protected function followUp(): CaseFollowUp
    {
        return ChangeFollowUp::for($this->group);
    }

    /** لا شرطَ فوق القدرة: كلُّ كاشفٍ يقول ما ينقصه */
    protected function linked(string $companyId): bool
    {
        return true;
    }

    protected function cases(string $companyId): ?array
    {
        $s = ChangeScope::scheduled($companyId);
        $raise = $hold = $kept = $still = [];
        $known = false;
        foreach (ChangeCatalogue::of($this->group) as $what) {
            $a = ChangeCatalogue::read($what, $s);
            if (! $a->judged) {
                $kept = [...$kept, ...array_filter(array_map('strval', array_keys($this->open($companyId))), fn (string $k) => str_starts_with($k, $what . ':'))];
                $still = [...$still, ...$this->told($companyId, $what)];
                continue;
            }
            $known = true;
            foreach ($a->changes as $c) {
                $raise[$c->key()] = ['title' => $c->title, 'body' => $c->body . ' المصدر: ' . $c->source . '.', 'severity' => $c->severity, 'subject' => ChangeCatalogue::title($what),
                    'fields' => ChangeCatalogue::GROUPS[$this->group]['fields'], 'link' => self::link($companyId, $c)];
                $hold[] = $c->key();
            }
        }

        // ما لا يُعرف اليوم أوّلَ ما يبقى: لا يُغلَق ليُخلى مكانُه لغيره
        return $known ? ['raise' => $raise, 'hold' => [...$kept, ...$hold], 'still' => [...$still, ...$hold]] : null;
    }

    public static function link(string $companyId, Change $c): string
    {
        return route('companychanges.show', ['company' => $companyId, 'what' => $c->what, 'of' => $c->subject], false);
    }

    /** كلُّ ما قاله هذا الكاشفُ من قبل، مفتوحاً أو مغلقاً: لا يُعرف أتعافى @return list<string> */
    private function told(string $companyId, string $what): array
    {
        $prefix = $this->key($companyId, '');

        return array_values(DB::table('alert_instances')->whereNull('rule_id')->where('domain', $this->domain())->where('company_id', $companyId)->orderBy('id')->pluck('dedup_key')
            ->map(fn ($k) => substr((string) $k, strlen($prefix)))->filter(fn (string $k) => str_starts_with($k, $what . ':'))->all());
    }
}
