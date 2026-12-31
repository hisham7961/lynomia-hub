<?php

namespace App\Support\Connect\Life;

use App\Models\Connect\ConnectAccount;
use App\Models\Connect\ConnectHost;
use App\Models\User;
use App\Support\Connect\Contracts\Refused;
use App\Support\Connect\Manifest\Manifest;
use App\Support\Connect\Manifest\ManifestCheck;
use App\Support\Connect\Way\Destinations;
use Closure;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

/**
 * خوادمُ كتبها شخص: يطلبها واحدٌ ويأذن بها آخر. وقبل ذلك لا يذهب إليها شيء.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Connect/Life/HostDesk.php
 */
final readonly class HostDesk
{
    public const AUDIT_ASKED = 'طلب خادم لمصدر';

    public const AUDIT_DECIDED = 'قرار خادم لمصدر';

    /** ما يقوم منها: ينتظر أو معتمد */
    private const STANDING = [ConnectHost::ASKED, ConnectHost::APPROVED];

    public function __construct(private Destinations $destinations) {}

    public function ask(string $company, string $host, string $why, User $by): ConnectHost
    {
        $host = strtolower(trim($host));
        if (! ManifestCheck::isAName($host)) throw NotSo::because('host_unfit');
        $why = Reason::of($why);

        return $this->asked($company, $host, $why, $by) ?? throw NotSo::because('host_twice');
    }

    /** ما يحتاج اعتماداً من خوادم حسابٍ جديدٍ يُطلب معه، فلا يلزم أن يعرف أحدٌ ذلك أوّلاً */
    public function askForThoseOf(ConnectAccount $account, Manifest $manifest, User $by): void
    {
        foreach ($this->typed($account, $manifest) as $host) {
            if (ManifestCheck::isAName($host)) $this->asked((string) $account->company_id, $host, $account->name, $by);
        }
    }

    /** يقرّر غيرُ من طلب: خادمٌ مكتوبٌ باليد هو حيث يمكن أن يُساق إليه الحقّ */
    public function decide(ConnectHost $host, bool $isApproved, User $by): ConnectHost
    {
        return $this->turned($host, [ConnectHost::ASKED], $isApproved ? ConnectHost::APPROVED : ConnectHost::REFUSED, $by, static function (ConnectHost $now) use ($isApproved, $by): void {
            if ($isApproved && (string) $now->asked_by === (string) $by->id) throw NotSo::because('not_your_own');
        });
    }

    public function takeBack(ConnectHost $host, User $by): ConnectHost
    {
        return $this->turned($host, self::STANDING, ConnectHost::TAKEN_BACK, $by);
    }

    /** حالُ ما كتبه شخصٌ لهذا الحساب، بأسوئها. وnull حيث يسمّي البيانُ خوادمَه بنفسه */
    public function standingOf(ConnectAccount $account, Manifest $manifest): ?string
    {
        $hosts = array_values(array_unique($this->typed($account, $manifest)));
        if ($hosts === []) return null;
        $states = ConnectHost::query()->where('company_id', $account->company_id)->whereIn('host', $hosts)->whereIn('state', self::STANDING)->pluck('state', 'host')->all();

        return match (true) {
            count($states) < count($hosts) => ConnectHost::REFUSED,
            Arr::every($states, static fn (string $one): bool => $one === ConnectHost::APPROVED) => ConnectHost::APPROVED,
            default => ConnectHost::ASKED,
        };
    }

    /** @return list<ConnectHost> ما كُتب لهذا الحساب وينتظر أو اعتُمد */
    public function of(ConnectAccount $account, Manifest $manifest): array
    {
        $hosts = array_values(array_unique($this->typed($account, $manifest)));

        return $hosts === [] ? [] : array_values(ConnectHost::where('company_id', $account->company_id)->whereIn('host', $hosts)->whereIn('state', self::STANDING)->oldest('id')->get()->all());
    }

    /** @return list<string> ما كُتب لهذا الحساب ورُفض أو سُحب، ولم يُطلب بعدها */
    public function notAsked(ConnectAccount $account, Manifest $manifest): array
    {
        $hosts = array_values(array_filter(array_unique($this->typed($account, $manifest)), ManifestCheck::isAName(...)));

        return $hosts === [] ? [] : array_values(array_diff($hosts, ConnectHost::query()->where('company_id', $account->company_id)->whereIn('host', $hosts)->whereIn('state', self::STANDING)->pluck('host')->all()));
    }

    /** @return array<string, string> ما كتبه شخصٌ منها، بحسب ما يكتبه البيان. وما لم تُملأ حقولُه لا خادمَ له بعد */
    private function typed(ConnectAccount $account, Manifest $manifest): array
    {
        try {
            $named = $manifest->hostsFor(Destinations::settings($account, $manifest));
        } catch (Refused) {
            return [];
        }

        return array_filter($named, fn (string $written): bool => $this->destinations->needsApproval($account, $written), ARRAY_FILTER_USE_KEY);
    }

    /** null = قائمٌ من قبل. واثنان في اللحظة نفسِها يفصل بينهما الفريدُ في القاعدة */
    private function asked(string $company, string $host, string $why, User $by): ?ConnectHost
    {
        $row = ConnectHost::query()->createOrFirst(['company_id' => $company, 'live_host' => $host], ['host' => $host, 'why' => hub_fit($why, 500), 'asked_by' => (string) $by->id, 'asked_at' => now()]);
        if (! $row->wasRecentlyCreated) return null;
        $this->told(self::AUDIT_ASKED, $row, $by);

        return $row;
    }

    /**
     * @param  list<string>  $from
     * @param  ?Closure(ConnectHost): void  $held
     */
    private function turned(ConnectHost $host, array $from, string $to, User $by, ?Closure $held = null): ConnectHost
    {
        return DB::transaction(function () use ($host, $from, $to, $by, $held): ConnectHost {
            $now = ConnectHost::query()->lockForUpdate()->findOrFail($host->id);
            if (! in_array($now->state, $from, true)) throw NotSo::because('already_decided');
            if ($held !== null) $held($now);
            $now->update(['state' => $to, 'decided_by' => (string) $by->id, 'decided_at' => now()]);
            $this->told(self::AUDIT_DECIDED, $now, $by);

            return $now;
        });
    }

    private function told(string $action, ConnectHost $host, User $by): void
    {
        hub_audit($action, Keepers::MODULE, null, $host->host, ['user_id' => (string) $by->id, 'company_id' => (string) $host->company_id, 'after' => ['host' => $host->host, 'state' => $host->state, 'why' => $host->why]]);
    }
}
