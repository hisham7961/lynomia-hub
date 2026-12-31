<?php

namespace App\Support\Connect\Shown;

use App\Casts\Moment;
use App\Models\Connect\ConnectAccount;
use App\Models\Connect\ConnectHook;
use App\Models\Connect\ConnectHookRefusal;
use App\Models\Connect\ConnectSecret;
use App\Models\Connect\ConnectSource;
use App\Models\Connect\ConnectStream;
use App\Models\User;
use App\Support\Connect\Hooks\Silence;
use App\Support\Connect\Life\Keepers;
use App\Support\Connect\Runs\Its;
use App\Support\Connect\Said;
use App\Support\Fabric\Datasets\Words;
use App\Support\Fabric\FactScope;
use App\Support\Ops\AlertEngine;
use App\Support\Platform\BusinessDate;
use App\Support\Platform\CompanyFeatures;
use App\Support\Platform\Counted;
use App\Support\Platform\SchemaCache;
use Illuminate\Support\Facades\DB;

/**
 * **ما يُنبَّه عنه من يدير الموصلات**: حقٌّ تنتهي مدّتُه أو انتهى، ومصدرٌ تأخّر جديدُه، ورسائلُ مصدرٍ سكتت. تنبيهٌ واحدٌ
 * لكلٍّ منها على محرّك التنبيه القائم، يُقال مرّةً ويُغلق حين يعود.
 *
 * ولا يُنبَّه عمّا أوقفه شخص، ولا عن مصدرٍ وقف لانتهاء حقِّه: الحقُّ وحدَه يُقال.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Providers/Enterprise/{Life/TellsOfALife,Runs/TellsWhoMayRenew}.php
 */
final readonly class Alerts
{
    /** `alert_instances.domain`، وبابُ قراءته {@see Keepers::readers()} */
    public const DOMAIN = 'connect';

    /** قبل نهاية الحقِّ بشهرٍ وبأسبوعٍ وبيوم: يُقال مرّةً عند كلٍّ منها */
    private const BEFORE = [1 => 'high', 7 => 'medium', 30 => 'low'];

    /** وقفت لأنّ ما أُعطي أوسعُ ممّا ينبغي، ولم تنتهِ مدّتُها */
    private const TOO_WIDE = ['right_beyond', 'right_too_wide'];

    public function __construct(private Its $its, private WhatIsConnected $connected, private Silence $silence) {}

    /** @return int كم تنبيهاً قائماً */
    public function tell(): int
    {
        $companies = CompanyFeatures::onlyEnabled(FactScope::FEATURE);
        $open = DB::table('alert_instances')->where('domain', self::DOMAIN)->whereNull('rule_id')->where('status', '<>', 'resolved')->orderBy('id')->pluck('dedup_key')->all();
        $due = $companies === [] ? [] : $this->rights($companies) + $this->late($companies) + $this->quiet($companies);
        $keepers = $due === [] ? [] : self::keepers($companies);

        foreach ($due as $key => $one) AlertEngine::raise($key, $one + ['module' => Keepers::MODULE, 'domain' => self::DOMAIN, 'recipients' => $keepers[$one['company_id']] ?? []]);
        foreach (array_diff($open, array_keys($due)) as $key) AlertEngine::settle((string) $key);

        return count($due);
    }

    /**
     * الحقُّ للحساب، فتنبيهُه واحدٌ مهما كان فيه من مصادر، ولمن تملكه شركتُهم.
     *
     * @param  list<string>  $companies
     * @return array<string, array{company_id: string, title: string, body: string, subject: string, severity: string, link: string, reopen_after_min: int}>
     */
    private function rights(array $companies): array
    {
        $accounts = ConnectAccount::whereIn('company_id', $companies)->whereNotIn('state', [ConnectAccount::DRAFT, ...ConnectAccount::OVER])->orderBy('id')->get();
        $ends = [];
        foreach (ConnectSecret::query()->whereIn('connect_account_id', $accounts->modelKeys())->whereNull('ended_at')->where('key', '<>', ConnectSecret::SHORT)
            ->where('ends_at', '<=', now()->addDays(max(array_keys(self::BEFORE))))->orderBy('ends_at')->orderBy('id')->get(['id', 'connect_account_id', 'ends_at']) as $one) $ends[$one->connect_account_id] ??= $one->ends_at;
        $due = [];

        foreach ($accounts as $account) {
            // كلُّ حقٍّ جديدٍ يعطيه شخص، فنهايتُه خبرٌ جديدٌ ولو قرُبت من سابقتها
            $its = ['company_id' => (string) $account->company_id, 'subject' => $account->name, 'link' => route('connect.account', $account->id, false).'#right', 'reopen_after_min' => 0];
            if ($account->state === ConnectAccount::NEEDS_AUTHORITY) {
                // من سحبه بيده يعلم
                if ($account->state_why === 'taken_back') continue;
                $isWide = in_array($account->state_why, self::TOO_WIDE, true);
                $due["connect.right:{$account->id}:over"] = $its + [
                    'title' => $isWide ? "توقفت قراءة «{$account->name}» حتى تُراجع صلاحيته" : "انتهت صلاحية قراءة «{$account->name}»",
                    'body' => ($isWide ? Said::why($account->state_why) : 'لن يصل منه جديد حتى تُمنح الصلاحية من جديد.').' ما قُرئ من قبل يبقى.', 'severity' => 'high',
                ];

                continue;
            }
            $day = $ends[$account->id] ?? null;
            if ($day === null) continue;
            foreach (self::BEFORE as $days => $severity) {
                if ($day->greaterThan(now()->addDays($days))) continue;
                $due["connect.right:{$account->id}:{$days}"] = $its + [
                    'title' => "تنتهي صلاحية قراءة «{$account->name}» في ".$day->setTimezone(BusinessDate::tz())->format('Y-m-d'), 'body' => 'امنحه صلاحية جديدة قبل ذلك حتى لا يفوت شيء.', 'severity' => $severity,
                ];

                break;
            }
        }

        return $due;
    }

    /**
     * ما عُلِّم متأخّراً ({@see \App\Support\Connect\Runs\Due}) وما زال يجوز أن يُقرأ. وما دام لا يجوز أن يُسأل شيءٌ فليس
     * خبراً أنّه لا يأتي شيء.
     *
     * @param  list<string>  $companies
     * @return array<string, array{company_id: string, title: string, body: string, subject: string, severity: string, link: string}>
     */
    private function late(array $companies): array
    {
        $late = ConnectStream::whereIn('company_id', $companies)->where('is_on', true)->whereNotNull('late_since')->orderBy('dataset')->get()->groupBy('connect_source_id');
        if ($late->isEmpty()) return [];
        $sources = ConnectSource::whereKey($late->keys()->all())->where('state', ConnectSource::GIVEN)->orderBy('id')->get();
        $accounts = $this->its->accounts($sources);
        $halts = $this->its->halts(array_values(array_unique([...$companies, ...$sources->pluck('held_by')->map(strval(...))])));
        $told = [];
        foreach ($this->connected->of($companies) as $one) $told["{$one->account}|{$one->company}"] = $one;
        $due = [];

        foreach ($sources as $source) {
            if ($this->its->whyNot($source, $accounts[$source->connect_account_id], $halts) !== null) continue;
            $how = $told["{$source->connect_account_id}|{$source->company_id}"] ?? null;
            $kinds = $late[$source->id]->map(static fn (ConnectStream $one): string => Words::dataset($one->dataset));
            $more = $kinds->count() - 3;
            $due["connect.late:{$source->id}"] = [
                'company_id' => (string) $source->company_id, 'title' => "تأخرت قراءة «{$source->name}»", 'subject' => $source->name, 'severity' => 'medium', 'link' => route('connect.source', $source->id, false).'#streams',
                // السببُ والخطوةُ كما تقولهما صفحةُ الحساب
                'body' => implode(' ', array_filter([$kinds->take(3)->implode('، ').($more > 0 ? ' ومعها '.Counted::of($more, 'kind') : '').'.', Said::why($how->why ?? 'late'), Said::of('next', $how?->next)])),
            ];
        }

        return $due;
    }

    /**
     * سكت المزوّدُ ووقع عنده جديد: القراءةُ في موعدها تجده، فلا يضيع شيءٌ ولا يصل فوراً.
     *
     * @param  list<string>  $companies
     * @return array<string, array{company_id: string, title: string, body: string, subject: string, severity: string, link: string}>
     */
    private function quiet(array $companies): array
    {
        // نسخةٌ لم تُرحَّل قاعدتُها بعد
        if (! SchemaCache::hasTable('connect_hooks')) return [];
        $hooks = ConnectHook::whereIn('company_id', $companies)->where('state', ConnectHook::OPEN)->orderBy('id')->get();
        $due = [];

        foreach ($this->silence->among($hooks) as $id => $quiet) {
            $source = ConnectSource::query()->findOrFail($hooks->firstWhere('id', $id)?->connect_source_id);
            // طرق ورُدّ: عندنا السبب، لا عند المزوّد
            $refused = ConnectHookRefusal::query()->where('connect_hook_id', $id)->where('last_at', '>=', Moment::of($quiet['since']))->orderByDesc('last_at')->orderByDesc('id')->value('why');
            $due["connect.quiet:{$id}"] = [
                'company_id' => (string) $source->company_id, 'title' => "توقفت رسائل «{$source->name}»", 'subject' => $source->name, 'severity' => 'low', 'link' => route('connect.source', $source->id, false).'#messages',
                'body' => 'ظهر جديد في موعد القراءة ولم تصل عنه رسالة. '.($refused === null ? 'تأكد أن العنوان ما زال مضافاً عند المزود.' : 'وصلت رسائل ورُدّت: '.Said::why((string) $refused)).' القراءة مستمرة في مواعيدها.',
            ];
        }

        return $due;
    }

    /**
     * @param  list<string>  $companies
     * @return array<string, list<string>> من يدير موصلاتِ كلِّ شركة، بمعرّفها
     */
    private static function keepers(array $companies): array
    {
        $of = [];
        foreach (User::where('status', User::STATUS_ACTIVE)->with('role')->orderBy('id')->get() as $one) {
            foreach (Keepers::companies($one, $companies) as $company) $of[$company][] = (string) $one->id;
        }

        return $of;
    }
}
