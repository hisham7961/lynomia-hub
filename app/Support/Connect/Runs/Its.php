<?php

namespace App\Support\Connect\Runs;

use App\Models\Connect\ConnectAccount;
use App\Models\Connect\ConnectSecret;
use App\Models\Connect\ConnectSource;
use App\Support\Connect\Contracts\Refused;
use App\Support\Connect\Contracts\SaysWhetherToRead;
use App\Support\Connect\Manifest\Manifests;
use App\Support\Connect\Manifest\Reads;
use Closure;
use Illuminate\Database\Eloquent\Collection;

/**
 * بماذا يُقرأ مصدر، ولماذا لا يُقرأ الآن. وقد يملك حسابَه غيرُ الشركة التي أُسند إليها.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Connect/Runs/Its.php
 */
final readonly class Its
{
    public function __construct(private Manifests $manifests, private SaysWhetherToRead $switch, private Stops $stops) {}

    public function account(ConnectSource $source): ConnectAccount
    {
        return ConnectAccount::query()->findOrFail($source->connect_account_id);
    }

    /**
     * @param  Collection<int, ConnectSource>  $sources
     * @return Collection<string, ConnectAccount> بمعرّفها، سؤالاً واحداً
     */
    public function accounts(Collection $sources): Collection
    {
        return ConnectAccount::query()->whereKey($sources->pluck('connect_account_id')->unique()->all())->get()->keyBy('id');
    }

    /** @throws Refused حيث لا يقرأ بيانُ الحساب هذا النوع */
    public function reads(ConnectAccount $account, string $dataset): Reads
    {
        $manifest = $this->manifests->of($account);
        $reads = $manifest->dataset($dataset);
        $told = $manifest->told['datasets'][$dataset];
        $back = isset($told['days']['without']) ? Reads::within($told, self::rights($account)) : null;

        return $back === null ? $reads : Reads::read($dataset, ['days' => ['back' => $back, 'is_cut' => true] + $told['days']] + $told);
    }

    /** @return list<string> ما قال المزوّدُ إنّ الحقَّ القائمَ يبلغه، آخرَ مرّةٍ قاله */
    private static function rights(ConnectAccount $account): array
    {
        return array_values((array) ConnectSecret::query()->where('connect_account_id', $account->id)->where('ended_at', null)->whereNotNull('scopes')->orderByDesc('id')->first()?->scopes);
    }

    /** @return list<string> ما يقرؤه بيانُه. وما تأتيه ملفّاتٌ لا يُقرأ منه شيء */
    public function datasets(ConnectAccount $account): array
    {
        return $account->origin === ConnectAccount::FILE ? [] : array_keys($this->manifests->of($account)->datasets);
    }

    /**
     * لماذا لا يُسأل حسابٌ لشركة، أيّاً كانت حالُه هو. يُقرأ مرّةً لها كلِّها.
     *
     * @param  list<string>  $companies  كلُّ شركةٍ يُسأل عنها، ومنها التي تملك الحسابات
     * @return Closure(ConnectAccount, string): ?string
     */
    public function halts(array $companies): Closure
    {
        $off = [];
        $holds = $this->stops->holding($companies);

        return function (ConnectAccount $account, string $company) use (&$off, $holds): ?string {
            foreach ([$company, (string) $account->company_id] as $one) {
                $off[$one] ??= [$this->switch->whyNot($one)];
                if ($off[$one][0] !== null) return $off[$one][0];
            }

            return $holds($account, $company) ? MayRead::STOPPED : null;
        };
    }

    /** هل الإيقافُ للتنصيب كلِّه، فلا ترفعه شركةٌ وحدَها */
    public function isStoppedForAll(ConnectAccount $account): bool
    {
        $all = $this->stops->everywhere();

        return $all->has(Stops::EVERYTHING) || $all->has($account->provider);
    }

    /**
     * رمزٌ من `why`، أو null حيث يجوز أن يُقرأ.
     *
     * @param  ?Closure(ConnectAccount, string): ?string  $halts  من `halts()` لمن يسأل عن كثيرين
     */
    public function whyNot(ConnectSource $source, ConnectAccount $account, ?Closure $halts = null): ?string
    {
        $company = (string) $source->company_id;

        return match (true) {
            $account->origin === ConnectAccount::FILE => 'brought_by_hand',
            $source->state !== ConnectSource::GIVEN => 'source_of_no_company',
            $source->held_back_at !== null => 'source_held_back',
            default => ($halts ?? $this->halts([$company, (string) $source->held_by]))($account, $company) ?? match (true) {
                $account->state === ConnectAccount::ACTIVE => null,
                // حالُ حسابِ شركةٍ أخرى لا تُقال لمن أُسند إليه مصدرٌ منه
                $company !== (string) $account->company_id => 'its_holder_does_not_read',
                default => 'state_'.$account->state,
            },
        };
    }
}
