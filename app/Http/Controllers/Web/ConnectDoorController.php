<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Web\Concerns\AsksTheEngine;
use App\Models\Connect\ConnectDelivery;
use App\Models\Connect\ConnectHook;
use App\Models\Connect\ConnectSource;
use App\Models\User;
use App\Support\Connect\Hooks\MessageWork;
use App\Support\Connect\Life\HookDesk;
use App\Support\Connect\Life\Keepers;
use App\Support\Connect\Life\NotSo;
use App\Support\Connect\Life\ShownOnce;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/** رسائلُ مصدر: عنوانُها وسرُّها وحالُهما، ورسالةٌ يُعاد العملُ بها. المنطقُ في `Life\HookDesk` و`Hooks\MessageWork` */
class ConnectDoorController extends Controller
{
    use AsksTheEngine;

    public function __construct(private readonly HookDesk $desk) {}

    /** العنوانُ والسرُّ في هذا الجواب وحدَه: لا يُكتبان في جلسةٍ ولا يُعادان */
    public function store(Request $r, string $id)
    {
        [$user, $source] = $this->open($r, $id);
        if ($stop = hub_require_stepup(self::itsPage($source))) return $stop;

        return $this->tell(fn (): Response => $this->once($this->desk->make($source, $user), $source), from: self::itsPage($source));
    }

    /** سرٌّ آخر: يُنشأ هنا، أو يُدخَل كما أعطاه المزوّد */
    public function secret(Request $r, string $id)
    {
        [$user, $source] = $this->open($r, $id);
        if ($stop = hub_require_stepup(self::itsPage($source))) return $stop;
        $given = $r->input('secrets.door');

        return $this->tell(function () use ($r, $source, $given, $user): Response|string {
            $made = $this->desk->changeSecret($this->hook($r, $source), is_string($given) ? $given : null, $r->boolean('is_known'), $r->integer('seen'), $user);

            return $made->secret === null ? 'حُفظ السر مشفراً ولن يُعرض مرة أخرى. تُقبل الآن الرسائل الموقّعة به.' : $this->once($made, $source);
        }, from: self::itsPage($source));
    }

    public function act(Request $r, string $id)
    {
        [$user, $source] = $this->open($r, $id);
        $do = hub_str($r->input('do'));
        abort_unless(in_array($do, ['pause', 'open', 'close'], true), 422);

        return $this->tell(function () use ($r, $source, $do, $user): string {
            $hook = $this->hook($r, $source);
            match ($do) {
                'pause' => $this->desk->pause($hook, $r->integer('seen'), $user),
                'open' => $this->desk->open($hook, $r->integer('seen'), $user),
                default => $this->desk->close($hook, $r->integer('seen'), $user),
            };

            return ['pause' => 'أُوقفت الرسائل. القراءة في مواعيدها مستمرة.', 'open' => 'عاد استقبال الرسائل.', 'close' => 'أُغلق العنوان نهائياً. احذفه عند المزود أيضاً حتى لا يستمر في الإرسال إليه.'][$do];
        }, from: self::itsPage($source));
    }

    /** رسالةٌ وُضعت جانباً، نظر شخصٌ وقال أن يُعمل بها */
    public function again(Request $r, MessageWork $work, string $id, string $message)
    {
        [$user, $source] = $this->open($r, $id);
        $one = ConnectDelivery::query()->where('connect_source_id', $source->id)->findOrFail(self::number($message));

        return $this->tell(function () use ($r, $work, $one, $user): string {
            $work->again($one, hub_str($r->input('why')), $user);

            return 'يُعمل بها خلال دقيقة.';
        }, from: self::itsPage($source));
    }

    private static function itsPage(ConnectSource $source): string
    {
        return route('connect.source', $source->id, false).'#messages';
    }

    /** العنوانُ الذي رآه الشخص: قد يُغلق بين رؤيته وفعله ويُنشأ غيرُه */
    private function hook(Request $r, ConnectSource $source): ConnectHook
    {
        return ConnectHook::whereKey($r->integer('door'))->firstWhere('live_source', $source->id) ?? throw NotSo::because('door_is_closed');
    }

    private function once(ShownOnce $made, ConnectSource $source): Response
    {
        return response()->view('connect.door', ['made' => $made, 'source' => $source, 'how' => $this->desk->messagesOf($source)?->how['ar']])->header('Cache-Control', 'no-store, private');
    }

    /** @return array{User, ConnectSource} */
    private function open(Request $r, string $id): array
    {
        $user = $this->keeper($r);

        return [$user, Keepers::source($user, $id)];
    }
}
