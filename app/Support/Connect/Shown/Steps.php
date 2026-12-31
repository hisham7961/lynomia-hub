<?php

namespace App\Support\Connect\Shown;

use App\Models\Connect\ConnectAccount;
use App\Models\Connect\ConnectHost;
use App\Models\Connect\ConnectSource;
use App\Models\Connect\ConnectStream;
use App\Support\Connect\Life\AccountDesk;
use App\Support\Connect\Life\HostDesk;
use App\Support\Connect\Manifest\Manifest;
use App\Support\Connect\Said;
use App\Support\Platform\Counted;

/**
 * الطريقُ من اسمٍ إلى حسابٍ يُقرأ كما هو الآن: ما أُنجز وما يُثبته، وما يأتي بعده. يُحسب كلَّ مرّةٍ ممّا وقع، فيُترك ويُستأنف
 * من حيث يفتحه أيُّ شخص.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Enterprise/Connecting/StepsOfConnecting.php
 */
final readonly class Steps
{
    public const DONE = 'done';

    /** أوّلُ ما لم يُنجز: هذا ما يفعله شخصٌ الآن */
    public const NOW = 'now';

    /** يلزم أن يقول غيرُه «نعم» أوّلاً */
    public const WAITS = 'waits';

    public const LATER = 'later';

    public function __construct(private AccountDesk $desk, private HostDesk $hosts) {}

    /** @return array<string, array{state: string, title: string, says: string}> بمفتاحها */
    public function of(ConnectAccount $account, ?Manifest $manifest): array
    {
        $sources = $this->desk->sourcesOf($account)->get(['id', 'company_id', 'state', 'held_back_at']);
        $given = $sources->where('state', ConnectSource::GIVEN);
        $free = $sources->where('state', ConnectSource::FOUND)->count();
        // ما يُقرأ من مصدرٍ تختاره شركتُه. ولغيرها يُقال إنّ ذلك هناك، لا كيف هو
        $here = $given->where('company_id', $account->company_id);
        $isElsewhere = $given->count() > $here->count();
        $chosen = $here->isEmpty() ? 0 : ConnectStream::query()->whereIn('connect_source_id', $here->modelKeys())->where('is_on', true)->count();
        $hasRight = ! in_array($account->state, [ConnectAccount::DRAFT, ConnectAccount::VALIDATED, ConnectAccount::NEEDS_AUTHORITY], true);
        // أيُّ خادمٍ هو يُعرف بعد أن تُملأ الحقول
        $server = $manifest === null || $account->state === ConnectAccount::DRAFT ? null : $this->hosts->standingOf($account, $manifest);

        // بمفتاحها: أأُنجزت، وما في جملتها من عدد، وأيُّ جملةٍ منها حيث لها أكثرُ من واحدة
        $steps = array_filter([
            'described' => [$account->state !== ConnectAccount::DRAFT, []],
            'server' => $server === null ? null : [$server === ConnectHost::APPROVED, []],
            'right' => [$hasRight, []],
            'looked' => [$hasRight && $sources->isNotEmpty(), [':count' => Counted::of($sources->count(), 'source')]],
            'whose' => [$given->contains(static fn (ConnectSource $one): bool => $one->held_back_at === null), [':count' => Counted::of($given->count(), 'source'), ':free' => Counted::of($free, 'source')], $free > 0 ? '_in_part' : ''],
            'tried' => [$hasRight && $account->proven_at !== null, []],
            'chosen' => [$chosen > 0 || ($here->isEmpty() && $isElsewhere), [':count' => Counted::of($chosen, 'kind')], match (true) {
                ! $isElsewhere => '',
                $here->isEmpty() => '_elsewhere',
                default => '_in_part',
            }],
            'on' => [in_array($account->state, [ConnectAccount::ACTIVE, ConnectAccount::PAUSED], true), []],
        ]);
        $isOpen = false;
        $told = [];

        foreach ($steps as $key => $step) {
            $state = match (true) {
                $step[0] => self::DONE,
                // الطريقُ يمضي بجانبه: يُكتب الحقُّ قبل أن يُسمح بالخادم، ولا يُستعمل
                $key === 'server' => $server === ConnectHost::ASKED ? self::WAITS : self::NOW,
                $isOpen => self::LATER,
                default => self::NOW,
            };
            $isOpen = $isOpen || $state === self::NOW;
            $told[$key] = ['state' => $state, 'title' => Said::of('steps', $key), 'says' => strtr(Said::of('steps', $key.($step[0] ? '_done'.($step[2] ?? '') : '_open')), $step[1])];
        }

        return $told;
    }

    /** @param  array<string, array{state: string, title: string, says: string}>  $steps */
    public static function now(array $steps): ?string
    {
        foreach ($steps as $key => $step) if ($step['state'] === self::NOW) return $key;

        return null;
    }
}
