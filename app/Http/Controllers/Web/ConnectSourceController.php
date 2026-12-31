<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Web\Concerns\AsksTheEngine;
use App\Models\Connect\ConnectRefused;
use App\Models\Connect\ConnectRun;
use App\Models\Connect\ConnectSource;
use App\Models\Connect\ConnectStream;
use App\Models\User;
use App\Support\Connect\Life\Keepers;
use App\Support\Connect\Life\SourceDesk;
use App\Support\Connect\Runs\Refusals;
use App\Support\Connect\Runs\RunDesk;
use App\Support\Connect\Runs\RunRefused;
use App\Support\Connect\Runs\StreamDesk;
use App\Support\Connect\Shown\SourcePage;
use App\Support\Fabric\Contracts\Span;
use App\Support\Fabric\Contracts\Taking;
use App\Support\Platform\Counted;
use Illuminate\Http\Request;

/** مصدرٌ في حساب: لمن هو، وما يُقرأ منه، وإلى أين بلغت قراءتُه، وما لم يُدخَل. المنطقُ في `App\Support\Connect\{Life,Runs}` */
class ConnectSourceController extends Controller
{
    use AsksTheEngine;

    public function show(Request $r, SourcePage $page, string $id)
    {
        $user = $this->reader($r);

        return view('connect.source', ['p' => $page->of(Keepers::source($user, $id, false), $user), 'keeps' => self::keeps($user), 'like' => $this->like($user)]);
    }

    /** لمن هو. ولا يُقرأ منه شيءٌ قبل ذلك */
    public function give(Request $r, SourceDesk $desk, string $id)
    {
        [$user, $source] = $this->open($r, $id);

        return $this->tell(function () use ($r, $desk, $source, $user) {
            $now = $desk->give($source, hub_str($r->input('company')), hub_str($r->input('zone')), strtoupper(trim(hub_str($r->input('currency')))) ?: null, $user, $r->boolean('is_another'), hub_str($r->input('goes_on_from')) ?: null);

            return redirect()->route('connect.source', $now->id)->with('ok', 'أُسند المصدر إلى شركته. اختر الآن ما يُقرأ منه.');
        });
    }

    public function takeBack(Request $r, SourceDesk $desk, string $id)
    {
        [$user, $source] = $this->open($r, $id);

        return $this->tell(function () use ($desk, $source, $user): string {
            $desk->takeBack($source, $user);

            return 'استُعيد المصدر. لا يُقرأ منه شيء بعد الآن، وما قُرئ يبقى للشركة التي كان لها.';
        }, route('connect.index'));
    }

    /** ما يُقرأ منه وكم مرّةً ومن أيِّ يوم: دفعةً واحدةً أوّلَ مرّة، ثمّ كلُّ نوعٍ وحدَه */
    public function choose(Request $r, StreamDesk $desk, string $id)
    {
        [$user, $source] = $this->open($r, $id);
        $from = self::day($r, 'from');
        $many = array_values(array_unique(array_map(hub_str(...), (array) $r->input('datasets', []))));

        return $this->tell(function () use ($r, $desk, $source, $from, $many, $user): string {
            if ($many !== []) {
                $desk->chooseThese($source, $many, $from, $user);

                return 'اختير ما يُقرأ: '.Counted::of(count($many), 'kind').'.';
            }
            $stream = $desk->choose($source, hub_str($r->input('dataset')), $r->boolean('is_on'), $r->integer('every') ?: null, $from, $user);

            return $stream->is_on ? 'حُفظ ما اخترت.' : 'لا يُقرأ هذا النوع بعد الآن. وما قُرئ منه يبقى.';
        });
    }

    /** الجديدُ الآن، أو أيّامٌ بعينها، أو مقارنتُها بما عند المزوّد. والأخيران يعيدان ما قُرئ فيسألان عن الهويّة */
    public function read(Request $r, RunDesk $desk, string $id)
    {
        [$user, $source] = $this->open($r, $id);
        $do = hub_str($r->input('do'));
        abort_unless(in_array($do, ['news', 'days', 'compare'], true), 422);
        if ($do !== 'news' && ($stop = hub_require_stepup())) return $stop;
        [$from, $to] = $do === 'news' ? [null, null] : [self::day($r, 'from'), self::day($r, 'to')];
        $stream = ConnectStream::query()->where('connect_source_id', $source->id)->where('dataset', hub_str($r->input('dataset')))->firstOrFail();

        return $this->tell(function () use ($r, $desk, $do, $from, $to, $stream, $user): string {
            if ($from !== null && $to?->lessThan($from) === true) throw new RunRefused('days_turned_around');
            $days = $from === null || $to === null ? null : new Span($from, $to);
            $desk->ask($stream, ['news' => Taking::INCREMENTAL, 'days' => Taking::BACKFILL, 'compare' => Taking::RECONCILE][$do], $days, $user, $do === 'compare' && $r->boolean('is_believed'));

            return 'طُلبت القراءة، وتبدأ خلال دقيقة.';
        });
    }

    /** صفوفٌ لم تُدخَل: يُعاد طلبُها من المزوّد بأرقامها */
    public function again(Request $r, RunDesk $desk, string $id)
    {
        [$user, $source] = $this->open($r, $id);
        $those = $this->refusedOnes($r, $source);

        return $this->tell(function () use ($desk, $source, $those, $user): string {
            if ($those->contains(static fn (ConnectRefused $one): bool => $one->state !== ConnectRefused::OPEN)) throw new RunRefused('it_is_settled');
            if ($those->pluck('dataset')->unique()->count() !== 1) throw new RunRefused('of_one_kind');
            $keys = array_values(array_unique(array_filter($those->pluck('key')->all(), static fn (?string $one): bool => $one !== null && $one !== '')));
            if ($keys === []) throw new RunRefused('nothing_with_a_number');
            $stream = ConnectStream::query()->where('connect_source_id', $source->id)->where('dataset', $those->firstOrFail()->dataset)->firstOrFail();
            $desk->askForThese($stream, $keys, $user);

            return 'طُلبت من جديد: '.Counted::of(count($keys), 'row').'.';
        });
    }

    /** نظر شخصٌ وقال إنّها لا تلزم */
    public function giveUp(Request $r, Refusals $refusals, string $id)
    {
        [$user, $source] = $this->open($r, $id);
        $those = $this->refusedOnes($r, $source);

        return $this->tell(function () use ($r, $refusals, $those, $user): string {
            foreach ($those as $one) $refusals->giveUp($one, hub_str($r->input('why')), $user);

            return 'تُركت: '.Counted::of($those->count(), 'row').'. تبقى مكتوبة هنا مع سببك.';
        });
    }

    /** قراءةٌ جارية: تقف حيث هي، أو تستمرّ من حيث وقفت */
    public function run(Request $r, RunDesk $desk, string $id)
    {
        $user = $this->keeper($r);
        $run = ConnectRun::query()->findOrFail($id);
        Keepers::source($user, (string) $run->connect_source_id);

        return $this->tell(function () use ($r, $desk, $run, $user): string {
            [$_, $said] = match (hub_str($r->input('do'))) {
                'stop' => [$desk->stop($run, $user), 'أُوقفت القراءة حيث هي. وما جاء منها يبقى.'],
                'go_on' => [$desk->goOn($run, $user), 'تستمر القراءة من حيث وقفت.'],
                default => abort(422),
            };

            return $said;
        });
    }

    /** @return array{User, ConnectSource} */
    private function open(Request $r, string $id): array
    {
        $user = $this->keeper($r);

        return [$user, Keepers::source($user, $id)];
    }

    /** @return \Illuminate\Database\Eloquent\Collection<int, ConnectRefused> ما اختير من صفوف هذا المصدر، وكلُّه منه */
    private function refusedOnes(Request $r, ConnectSource $source)
    {
        $ids = array_values(array_unique(array_filter(array_map(intval(...), (array) $r->input('ids', [])))));
        abort_if($ids === [] || count($ids) > SourcePage::REFUSED, 422, 'اختر صفاً واحداً على الأقل');
        $those = ConnectRefused::query()->where('connect_source_id', $source->id)->whereKey($ids)->orderBy('id')->get();
        abort_unless($those->count() === count($ids), 404);

        return $those;
    }
}
