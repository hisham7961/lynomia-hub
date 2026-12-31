<?php

namespace App\Support\Connect\Runs;

use App\Casts\Moment;
use App\Models\Connect\ConnectAccount;
use App\Models\Connect\ConnectStop;
use App\Models\User;
use App\Support\Connect\Contracts\Refused;
use App\Support\Connect\Life\Keepers;
use App\Support\Connect\Life\NotSo;
use App\Support\Connect\Life\Reason;
use App\Support\Connect\Manifest\Manifests;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * إيقافُ القراءة: لحسابٍ، أو مزوّدٍ، أو مجالٍ، أو كلِّ شيء؛ في شركةٍ، أو في التنصيب كلِّه (بلا شركة).
 *
 * تسأل البوّابةُ قبل كلِّ سؤال، فلا يخرج شيءٌ متى قام إيقاف. والحقُّ المُعطى يبقى، والقراءةُ الجاريةُ تحفظ مكانَها، ولا
 * تمضي حتى يقول شخصٌ ذلك أو ينقضي الوقتُ الذي سمّاه.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Connect/Runs/Stops.php
 */
final readonly class Stops
{
    public const AUDIT_STOP = 'إيقاف قراءة المصادر';

    public const AUDIT_GO_ON = 'استئناف قراءة المصادر';

    /** كلُّ شيءٍ في التنصيب، في {@see self::everywhere()} */
    public const EVERYTHING = '*';

    public function __construct(private Manifests $manifests) {}

    /** هل لا يُسأل هذا الحسابُ شيئاً، لشركته أو لشركة مصدرٍ منه. */
    public function holds(ConnectAccount $account, ?string $company = null): bool
    {
        $company ??= (string) $account->company_id;

        return $this->holding([(string) $account->company_id, $company])($account, $company);
    }

    /**
     * السؤالُ نفسُه لمن يسأله عن حساباتٍ كثيرة: يُقرأ القائمُ مرّة.
     *
     * @param  list<string>  $companies  كلُّ شركةٍ يُسأل عنها، ومنها التي تملك الحسابات
     * @return Closure(ConnectAccount, string): bool
     */
    public function holding(array $companies): Closure
    {
        $standing = ConnectStop::standing()->where(static fn ($q) => $q->whereNull('company_id')->orWhereIn('company_id', array_unique($companies)))
            ->get(['company_id', 'scope', 'provider', 'connect_account_id', 'area']);
        [$everywhere, $its] = [$standing->whereNull('company_id'), $standing->whereNotNull('company_id')->groupBy('company_id')];

        return fn (ConnectAccount $account, string $company): bool => $this->isAmong($account, $everywhere)
            || Arr::some([(string) $account->company_id, $company], fn (string $one): bool => $this->isAmong($account, $its[$one] ?? new Collection));
    }

    /** هل يبلغ إيقافٌ من شركةٍ حساباً تملكه، أو إيقافُ التنصيب كلِّه أيَّ حساب */
    public function reaches(ConnectStop $stop, ConnectAccount $account): bool
    {
        return ($stop->company_id === null || $stop->company_id === (string) $account->company_id) && $this->isAmong($account, new Collection([$stop]));
    }

    /** @param  Collection<array-key, ConnectStop>  $stops */
    private function isAmong(ConnectAccount $account, Collection $stops): bool
    {
        return $stops->contains(fn (ConnectStop $stop): bool => match ($stop->scope) {
            ConnectStop::COMPANY => true,
            ConnectStop::PROVIDER => $stop->provider === $account->provider,
            ConnectStop::ACCOUNT => $stop->connect_account_id === (string) $account->id,
            ConnectStop::AREA => $this->isOf($account, (string) $stop->area),
            default => false,
        });
    }

    /** ما لا يُعرف موصلُه من كلِّ مجال: حيث لا وضوحَ لا يُسأل شيء. */
    private function isOf(ConnectAccount $account, string $area): bool
    {
        try {
            return $account->origin !== ConnectAccount::FILE && $this->manifests->of($account)->area === $area;
        } catch (Refused) {
            return true;
        }
    }

    /**
     * من هذه الشركات ما أُوقفت قراءتُها كلُّها.
     *
     * @param  list<string>  $companies
     * @return list<string>
     */
    public function among(array $companies): array
    {
        $stopped = ConnectStop::standing()->where('scope', ConnectStop::COMPANY)
            ->where(static fn ($q) => $q->whereNull('company_id')->orWhereIn('company_id', $companies))->orderBy('id')->pluck('company_id');

        return $stopped->contains(null) ? array_values($companies) : array_values(array_intersect($companies, $stopped->map(strval(...))->all()));
    }

    /** @return Collection<string, ConnectStop> ما أُوقف في التنصيب كلِّه، بالمزوّد أو تحت `*` */
    public function everywhere(): Collection
    {
        return ConnectStop::standing()->where('company_id', null)->oldest('id')->get()->keyBy(static fn (ConnectStop $stop): string => $stop->provider ?? self::EVERYTHING)->toBase();
    }

    /**
     * يوقف كلَّ ما في شركة، أو حساباً منها، أو مزوّداً، أو مجالاً فيها. والمطلوبُ مرّتين إيقافٌ واحدٌ بالكلمات الأخيرة.
     *
     * @param  ?string  $company  null للتنصيب كلِّه
     *
     * @throws NotSo
     */
    public function stop(?string $company, ConnectAccount|string|null $what, string $why, ?CarbonImmutable $until, User $by, ?string $area = null): ConnectStop
    {
        $why = Reason::of($why);
        if ($until?->isPast() === true) throw NotSo::because('until_is_past');
        $about = [
            'company_id' => $company,
            'scope' => match (true) {
                $area !== null => ConnectStop::AREA,
                $what === null => ConnectStop::COMPANY,
                is_string($what) => ConnectStop::PROVIDER,
                default => ConnectStop::ACCOUNT,
            },
            'connect_account_id' => $what instanceof ConnectAccount ? (string) $what->id : null,
            'provider' => is_string($what) ? $what : null,
            'area' => $area,
        ];
        $live = implode(':', [$company ?? self::EVERYTHING, $about['scope'], $about['connect_account_id'] ?? $about['provider'] ?? $area ?? '']);

        return DB::transaction(function () use ($about, $live, $why, $until, $by): ConnectStop {
            // الصفُّ يُكتب أوّلاً ثم يُقفل: اثنان معاً يجدان الواحدَ نفسَه
            $said = ['why' => hub_fit($why, 500), 'until' => $until === null ? null : Moment::of($until), 'stopped_by' => (string) $by->id, 'stopped_at' => now()];
            ConnectStop::query()->insertOrIgnore([$about + $said + ['live_key' => $live, 'created_at' => now(), 'updated_at' => now()]]);
            $stop = ConnectStop::where('live_key', $live)->lockForUpdate()->firstOrFail();
            $stop->update($said);
            $this->audit(self::AUDIT_STOP, $stop, $by);

            return $stop->refresh();
        });
    }

    /** تمضي. وما توقّف بها يُعاد إلى الصفّ حين يُنظر فيما حان. */
    public function lift(ConnectStop $stop, ?string $why, User $by): ConnectStop
    {
        return DB::transaction(function () use ($stop, $why, $by): ConnectStop {
            $now = ConnectStop::query()->lockForUpdate()->findOrFail($stop->id);

            if ($now->lifted_at === null) {
                $now->update(['live_key' => null, 'lifted_at' => now(), 'lifted_by' => (string) $by->id, 'lifted_why' => $why === null ? null : hub_fit($why, 500)]);
                $this->audit(self::AUDIT_GO_ON, $now, $by);
            }

            return $now;
        });
    }

    /** ما كتبه الشخصُ يقف مع الإيقاف نفسِه، والسجلُّ يقول ماذا أُوقف وإلى متى. */
    private function audit(string $action, ConnectStop $stop, User $by): void
    {
        hub_audit($action, Keepers::MODULE, null, $stop->provider ?? $stop->area, [
            'user_id' => (string) $by->id, 'company_id' => $stop->company_id,
            'after' => array_filter(['scope' => $stop->scope, 'account' => $stop->connect_account_id, 'provider' => $stop->provider, 'area' => $stop->area, 'until' => $stop->until?->toIso8601String(), 'everywhere' => $stop->company_id === null], static fn (mixed $one): bool => $one !== null),
        ]);
    }
}
