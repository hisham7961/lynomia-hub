<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Web\Concerns\AsksTheEngine;
use App\Models\Connect\ConnectAccount;
use App\Models\Connect\ConnectHost;
use App\Models\Connect\ConnectStop;
use App\Support\Connect\Life\HostDesk;
use App\Support\Connect\Life\Keepers;
use App\Support\Connect\Manifest\ManifestCheck;
use App\Support\Connect\Runs\Stops;
use Illuminate\Http\Request;

/** ما يُغلق ويُفتح لشركةٍ أو للتنصيب كلِّه: إيقافُ القراءة ورفعُه، وخادمٌ كُتب باليد ينتظر شخصاً ثانياً */
class ConnectStopController extends Controller
{
    use AsksTheEngine;

    public function __construct(private readonly Stops $stops, private readonly HostDesk $hosts) {}

    /** كلُّ ما في شركة، أو مجالٌ أو مزوّدٌ أو حسابٌ فيها */
    public function store(Request $r)
    {
        $user = $this->keeper($r);
        $company = hub_str($r->input('company'));
        abort_unless(Keepers::holds($user, $company), 404);
        [$kind, $its] = explode(':', hub_str($r->input('what')), 2) + [1 => ''];
        $until = self::day($r, 'until')?->endOfDay();

        [$what, $area] = match ($kind) {
            'company' => [null, null],
            'area' => [null, in_array($its, ManifestCheck::AREAS, true) ? $its : abort(422)],
            'provider' => [ConnectAccount::query()->where('company_id', $company)->where('provider', $its)->exists() ? $its : abort(422), null],
            'account' => [($account = Keepers::account($user, $its, true))->company_id === $company ? $account : abort(404), null],
            default => abort(422, 'اختر ما يُوقَف'),
        };

        return $this->tell(function () use ($r, $company, $what, $until, $user, $area): string {
            $this->stops->stop($company, $what, hub_str($r->input('why')), $until, $user, $area);

            return 'أُوقفت القراءة. ما يُقرأ الآن يقف عند صفحته، وما قُرئ يبقى.';
        });
    }

    /** للمالك: التنصيبُ كلُّه، أو مزوّدٌ في كلِّ الشركات */
    public function everywhere(Request $r)
    {
        abort_unless(hub_is_owner($user = $this->reader($r)), 403, 'إيقافُ كل الشركات للمالك');
        if ($stop = hub_require_stepup()) return $stop;
        $provider = hub_str($r->input('provider'));
        abort_unless($provider === '' || ConnectAccount::query()->where('provider', $provider)->exists(), 422);
        $until = self::day($r, 'until')?->endOfDay();

        return $this->tell(function () use ($r, $provider, $until, $user): string {
            $this->stops->stop(null, $provider ?: null, hub_str($r->input('why')), $until, $user);

            return 'أُوقفت القراءة لكل الشركات.';
        });
    }

    /** يُرفع بعد أن يُقال ما ينتظر خلفه. وما أُوقف للتنصيب كلِّه يرفعه مالكُه وحده */
    public function lift(Request $r, string $id)
    {
        $user = $this->keeper($r);
        $stop = ConnectStop::query()->findOrFail(self::number($id));
        if ($stop->company_id === null) {
            abort_unless(hub_is_owner($user), 403, 'رفعُ هذا الإيقاف للمالك');
            if ($ask = hub_require_stepup()) return $ask;
        } else {
            abort_unless(Keepers::holds($user, $stop->company_id), 404);
        }

        return $this->tell(function () use ($r, $stop, $user): string {
            $this->stops->lift($stop, hub_str($r->input('why')) ?: null, $user);

            return 'رُفع الإيقاف. تستمر القراءة خلال دقيقة من حيث وقفت.';
        });
    }

    /** خادمٌ يُطلب السماحُ به */
    public function askForAHost(Request $r)
    {
        $user = $this->keeper($r);
        $company = hub_str($r->input('company'));
        abort_unless(Keepers::holds($user, $company), 404);

        return $this->tell(function () use ($r, $company, $user): string {
            $this->hosts->ask($company, hub_str($r->input('host')), hub_str($r->input('why')), $user);

            return 'طُلب السماح بهذا الخادم، ويعتمده شخص غيرك.';
        });
    }

    /** خادمٌ مكتوبٌ باليد هو حيث يمكن أن يُساق إليه الحقّ: فتحُه يسأل عن الهويّة، ورفضُه لا يسأل */
    public function host(Request $r, string $id)
    {
        $user = $this->keeper($r);
        $host = ConnectHost::query()->findOrFail(self::number($id));
        abort_unless(Keepers::holds($user, $host->company_id), 404);
        $do = hub_str($r->input('do'));
        abort_unless(in_array($do, ['approve', 'refuse', 'take_back'], true), 422);
        if ($do !== 'refuse' && ($stop = hub_require_stepup())) return $stop;

        return $this->tell(function () use ($do, $host, $user): string {
            $do === 'take_back' ? $this->hosts->takeBack($host, $user) : $this->hosts->decide($host, $do === 'approve', $user);

            return ['approve' => 'سُمح بالخادم. يُسأل من الآن.', 'refuse' => 'رُفض الخادم. لا يُرسل إليه شيء.', 'take_back' => 'سُحب السماح. لا يُرسل إلى الخادم شيء بعد الآن.'][$do];
        });
    }
}
