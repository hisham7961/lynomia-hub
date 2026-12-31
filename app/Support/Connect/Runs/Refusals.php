<?php

namespace App\Support\Connect\Runs;

use App\Models\Connect\ConnectRefused;
use App\Models\Connect\ConnectRun;
use App\Models\User;
use App\Support\Connect\Contracts\Page;
use App\Support\Connect\Contracts\Refused;
use App\Support\Connect\Life\Keepers;
use App\Support\Connect\Life\Reason;
use App\Support\Fabric\Contracts\Taken;
use App\Support\Fabric\Intake\Intake;
use Illuminate\Support\Facades\DB;

/**
 * ما لم يُدخَل يُوضع جانباً بسببه، حتى يدخل بعد ذلك أو يقول شخصٌ إنّه لا يلزم. والمردودُ للسبب نفسِه في كلِّ قراءةٍ شيءٌ
 * واحدٌ يُنظر فيه، ويُعدّ كم مرّة.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Connect/Runs/Refusals.php
 */
final readonly class Refusals
{
    public const AUDIT_GIVEN_UP = 'ترك صفٍّ لم يُدخَل من مصدر';

    /** أقدمُ ممّا تحفظه الشركة: قرارُها، فلا ينتظر أحداً لينظر فيه */
    public const PAST_KEEPING = 'past_keeping';

    /** بابُ الحقائق مغلقٌ لا الصفّ: يُقال لماذا، ولا يُعدّ عيباً في الموصل */
    private const SHUT = ['not_open' => MayRead::OFF, 'source_not_given' => 'source_of_no_company'];

    /** كذا مختلفاً يُحفظ من صفحة: صفحةٌ كلُّها خطأ تقول ذلك بهذه كما تقوله بها كلِّها */
    private const OF_A_PAGE = 200;

    /**
     * ما رُدّ من صفحة، منّا ومن باب الحقائق. ولا يُكتب إلا ما يصلح رقماً لشيء: عنوانُ شخصٍ أو هاتفُه ليس كذلك.
     *
     * @return list<array{key: ?string, why: string, field: ?string, given?: ?string}>
     *
     * @throws Refused حيث البابُ نفسُه مغلق
     */
    public static function of(Page $page, Taken $taken): array
    {
        foreach ($taken->refused as $one) if (isset(self::SHUT[$one['why']])) throw new Refused(Refused::NOT_ASKED, self::SHUT[$one['why']]);

        return array_map(static fn (array $one): array => ['key' => $one['key'] === null ? null : Intake::keyOf($one['key'])] + $one, [...$page->refused, ...$taken->refused]);
    }

    /**
     * في معاملة الصفحة التي جاءت بها.
     *
     * @param  list<array{key: ?string, why: string, field: ?string, given?: ?string}>  $refused
     * @return int كم منها لم يكن معروفاً
     */
    public function keep(ConnectRun $run, string $dataset, array $refused): int
    {
        $rows = [];
        foreach ($refused as $one) {
            [$why, $field] = [self::code($one['why']), $one['field'] === null ? null : self::code($one['field'])];
            $digest = hash('sha256', (string) json_encode([$run->connect_source_id, $dataset, $one['key'], $why, $field]));
            $rows[$digest] ??= [
                'company_id' => $run->company_id, 'connect_source_id' => $run->connect_source_id, 'connect_run_id' => $run->id, 'dataset' => $dataset, 'key' => $one['key'], 'why' => $why, 'field' => $field,
                'given' => isset($one['given']) ? mb_substr((string) $one['given'], 0, 32) : null, 'live_digest' => $digest, 'state' => ConnectRefused::OPEN, 'times' => 1, 'first_at' => now(), 'last_at' => now(),
            ];
            if (count($rows) === self::OF_A_PAGE) break;
        }
        if ($rows === []) return 0;

        $known = ConnectRefused::query()->whereIn('live_digest', array_keys($rows))->count();
        ConnectRefused::query()->upsert(array_values($rows), ['live_digest'], ['times' => DB::raw('connect_refused.times + 1'), 'last_at', 'connect_run_id', 'given']);

        return count($rows) - $known;
    }

    /**
     * دخلت هذه، فلا شيءَ منها ينتظر.
     *
     * @param  list<string>  $keys
     */
    public function cameIn(ConnectRun $run, string $dataset, array $keys): void
    {
        foreach (array_chunk($keys, 500) as $some) {
            ConnectRefused::query()->where('connect_source_id', $run->connect_source_id)->where('dataset', $dataset)->where('state', ConnectRefused::OPEN)->whereIn('key', $some)
                ->update(['state' => ConnectRefused::PLAYED, 'live_digest' => null, 'ended_at' => now(), 'connect_run_id' => $run->id]);
        }
    }

    /** نظر شخصٌ وقال إنّه لا يلزم أن يدخل. يبقى ليُقرأ، ومعه من قال ذلك ولماذا */
    public function giveUp(ConnectRefused $refused, string $why, User $by): ConnectRefused
    {
        $why = Reason::of($why);

        return DB::transaction(static function () use ($refused, $why, $by): ConnectRefused {
            $now = ConnectRefused::query()->lockForUpdate()->findOrFail($refused->id);
            if ($now->state !== ConnectRefused::OPEN) throw new RunRefused('it_is_settled');
            $now->update(['state' => ConnectRefused::GIVEN_UP, 'live_digest' => null, 'ended_at' => now(), 'ended_by' => (string) $by->id, 'ended_why' => $why]);
            hub_audit(self::AUDIT_GIVEN_UP, Keepers::MODULE, null, $now->key, [
                'user_id' => (string) $by->id, 'company_id' => $now->company_id,
                'after' => ['source' => $now->connect_source_id, 'dataset' => $now->dataset, 'refused' => $now->why, 'why' => $why],
            ]);

            return $now;
        });
    }

    /** رمزٌ كما تكتبه هذه المنصّة. وما جاء مكانَه غيرَ ذلك لا يُعاد */
    public static function code(string $given): string
    {
        return preg_match('/^[a-z0-9_.]{1,64}$/D', $given) === 1 ? $given : 'other';
    }
}
