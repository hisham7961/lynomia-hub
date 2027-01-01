<?php

namespace App\Support\Connect\Build;

use App\Models\Connect\ConnectManifest;
use App\Models\User;
use App\Support\Connect\Life\Keepers;
use App\Support\Connect\Life\NotSo;
use App\Support\Connect\Life\Reason;
use App\Support\Platform\Approvals\ApprovalWords;
use App\Support\Platform\TwoPeople;
use Closure;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * نسخُ الموصل بعد أن سُلِّمت: يعتمدها من لم يكتب فيها، على ما رآه بعينه مقارناً بالقائمة؛ والرجوعُ إلى ما قبلها خطوةٌ واحدة، والإيقافُ
 * كذلك. والمالكُ ليس مستثنى: ما يُعتمد هنا يقول إلى أيِّ خادمٍ يذهب حقّ.
 *
 * ومن يناديه يسأل {@see Writers} أوّلاً، إلا الاعتماد: يسأل هنا ثانيةً بعد القفل.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Connect/Build/{Approving,Builder}.php
 */
final class VersionDesk
{
    public const AUDIT = 'نسخة موصل';

    /** ما تُقابَل به: القائمةُ ما دامت تنتظر، وبعدها ما اعتُمدت فوقه. وnull = لا شيءَ قبلها */
    public static function before(ConnectManifest $one): ?ConnectManifest
    {
        $own = ConnectManifest::query()->where('key', $one->key);
        if ($one->state !== ConnectManifest::WAITING) return $one->over === null ? null : $own->where('version', $one->over)->orderByDesc('version')->first();

        return $own->where('state', ConnectManifest::IN_FORCE)->orderByDesc('version')->first()
            ?? ConnectManifest::query()->where('key', $one->key)->where('version', '<', $one->version)->whereIn('state', [...ConnectManifest::USED, ConnectManifest::STOPPED])->orderByDesc('version')->first();
    }

    /** بصمةُ ما يُعرض على من يعتمد: هذه الكلماتُ، فوق تلك */
    public static function seen(ConnectManifest $one, ?ConnectManifest $before): string
    {
        return hash('sha256', implode('|', [$one->id, WrittenManifests::digestOf($one->told), $before->version ?? 0, $before === null ? '' : WrittenManifests::digestOf($before->told), $before->state ?? '']));
    }

    /** لماذا لا يعتمدها هذا الشخصُ، بجملته. null = يعتمدها */
    public static function unapprovable(User $by, ConnectManifest $one): ?string
    {
        $authors = array_values(array_unique([...$one->authors, $one->written_by]));

        return match (true) {
            $one->state !== ConnectManifest::WAITING => Words::problem('decided_already'),
            ! Writers::holds($by, $one->company_id) => Words::problem('not_permitted'),
            ! TwoPeople::isPerson($by) || in_array((string) $by->id, $authors, true) => Words::problem('you_prepared_it'),
            ($same = TwoPeople::samePerson($by, $authors)) !== null => ApprovalWords::of($same),
            ! WrittenManifests::isAsWritten($one) => Words::problem('not_as_written'),
            // قد يكون العقدُ صار أشدَّ ممّا كان حين كُتبت
            Steps::problems($one->told) !== [] => Words::problem('faults_now'),
            default => null,
        };
    }

    /** @param  string  $seen  من {@see self::seen()} كما عُرض عليه */
    public static function approve(ConnectManifest $version, string $seen, User $by): ConnectManifest
    {
        return self::among($version, static function (Collection $all, ConnectManifest $now) use ($seen, $by): ConnectManifest {
            $why = self::unapprovable($by, $now);
            if ($why !== null) throw NotBuilt::saying($why);
            $before = self::before($now);
            if (! hash_equals(self::seen($now, $before), $seen)) throw NotBuilt::because('changed_since_it_was_shown');
            foreach ($all->where('state', ConnectManifest::IN_FORCE) as $standing) $standing->update(['state' => ConnectManifest::REPLACED]);
            $now->update(['state' => ConnectManifest::IN_FORCE, 'over' => $before?->version, 'approved_digest' => $now->digest, 'decided_by' => (string) $by->id, 'decided_at' => now()]);
            self::written($now, $by, ['over' => $before?->version, 'digest' => $now->digest]);

            return $now;
        });
    }

    /** لا تُعتمد. ومن كتب فيها يسحبها، وغيرُه يرفضها ويقول لماذا */
    public static function turnDown(ConnectManifest $version, string $why, User $by): ConnectManifest
    {
        try {
            $why = Reason::of($why);
        } catch (NotSo $not) {
            throw NotBuilt::account($not->problems);
        }

        return self::among($version, static function (Collection $all, ConnectManifest $now) use ($why, $by): ConnectManifest {
            if ($now->state !== ConnectManifest::WAITING) throw NotBuilt::because('decided_already');
            $now->update(['state' => in_array((string) $by->id, $now->authors, true) ? ConnectManifest::WITHDRAWN : ConnectManifest::REFUSED, 'decided_by' => (string) $by->id, 'decided_at' => now(), 'decided_why' => $why]);
            self::written($now, $by);

            return $now;
        });
    }

    /** أيُّ نسخةٍ يعود إليها من يرجع عن هذه، أو null. ما أُوقف لا يُعاد */
    public static function wouldGoBackTo(ConnectManifest $version): ?ConnectManifest
    {
        return $version->state !== ConnectManifest::IN_FORCE ? null
            : ConnectManifest::query()->where('key', $version->key)->where('version', '<', $version->version)->where('state', ConnectManifest::REPLACED)->orderByDesc('version')->first();
    }

    /** السابقةُ تقوم من جديد: اعتُمدت مرّةً وهي الكلماتُ نفسُها، فلا يُسأل أحدٌ ثانيةً. والحساباتُ على ما هي عليه */
    public static function goBack(ConnectManifest $version, User $by): ConnectManifest
    {
        return self::among($version, static function (Collection $all, ConnectManifest $now) use ($by): ConnectManifest {
            if ($now->state !== ConnectManifest::IN_FORCE) throw NotBuilt::because('not_in_force');
            $before = $all->first(static fn (ConnectManifest $one): bool => $one->version < $now->version && $one->state === ConnectManifest::REPLACED) ?? throw NotBuilt::because('nothing_before_it');
            if (! WrittenManifests::isAsApproved($before)) throw NotBuilt::because('not_as_approved');
            $now->update(['state' => ConnectManifest::LEFT]);
            $before->update(['state' => ConnectManifest::IN_FORCE]);
            self::written($before, $by, ['from' => $now->version]);

            return $before;
        });
    }

    /** لا يقرأ بها حسابٌ بعد الآن، في أيِّ شركة */
    public static function stop(ConnectManifest $version, User $by): ConnectManifest
    {
        return self::among($version, static function (Collection $all, ConnectManifest $now) use ($by): ConnectManifest {
            if (! in_array($now->state, ConnectManifest::USED, true)) throw NotBuilt::because('not_in_force');
            $now->update(['state' => ConnectManifest::STOPPED]);
            self::written($now, $by);

            return $now;
        });
    }

    /** أتقرأ بها شركاتٌ أخرى؟ يقوله المالكُ وحدَه */
    public static function share(ConnectManifest $version, bool $isShared, User $by): ConnectManifest
    {
        if (! hub_is_owner($by)) throw NotBuilt::because('not_shared');

        return self::among($version, static function (Collection $all, ConnectManifest $now) use ($isShared, $by): ConnectManifest {
            if (! in_array($now->state, ConnectManifest::USED, true)) throw NotBuilt::because('not_in_force');
            if (($now->shared_at !== null) === $isShared) return $now;
            $now->update($isShared ? ['shared_at' => now(), 'shared_by' => (string) $by->id] : ['shared_at' => null, 'shared_by' => null]);
            self::written($now, $by, ['shared' => $isShared]);

            return $now;
        });
    }

    /**
     * تُقفل نسخُ الموصل كلُّها ثمّ تُقرأ: ما يقوم واحدةٌ، ومن يقرّر اثنتين معاً ينتظر أحدُهما الآخر.
     *
     * @param  Closure(Collection<int, ConnectManifest>, ConnectManifest): ConnectManifest  $does
     */
    private static function among(ConnectManifest $version, Closure $does): ConnectManifest
    {
        return DB::transaction(static function () use ($version, $does): ConnectManifest {
            $q = ConnectManifest::query()->where('key', $version->key);
            $q->orderByDesc('version')->lockForUpdate();
            $all = $q->get();

            return $does($all, $all->firstWhere('id', $version->id) ?? abort(404))->refresh();
        });
    }

    /** @param  array<string, mixed>  $more */
    private static function written(ConnectManifest $one, User $by, array $more = []): void
    {
        hub_audit(self::AUDIT, Keepers::MODULE, null, $one->key, ['user_id' => (string) $by->id, 'company_id' => $one->company_id, 'after' => ['connector' => $one->key, 'version' => $one->version, 'state' => $one->state] + $more]);
    }
}
