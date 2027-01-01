<?php

namespace App\Support\Connect\Build;

use App\Models\Connect\ConnectManifest;
use App\Models\Connect\ConnectProposal;
use App\Models\User;
use App\Support\Connect\Life\Keepers;
use App\Support\Connect\Life\NotSo;
use App\Support\Connect\Life\Reason;
use Closure;
use Illuminate\Support\Facades\DB;

/**
 * موصلٌ من أوّل اسمٍ له حتى يُسلَّم: خطوةً خطوة، ومن كتب فيه يُكتب اسمُه. ولا يُقرأ بشيءٍ منه حتى يُعتمد في {@see VersionDesk}.
 *
 * ومن يناديه يسأل {@see Writers} أوّلاً: لا يفحص هنا حقَّ الشخص.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Connect/Build/Builder.php
 */
final readonly class Builder
{
    public const AUDIT = 'كتابة موصل';

    private const MOST_OPEN = 40;

    public function __construct(private OwnContracts $contracts) {}

    /** الاسمُ الذي يُعرف به بين كلِّ الشركات: يحمل معرّفَ شركته، فلا تأخذ شركةٌ اسمَ غيرها */
    public static function keyOf(string $company, string $name): string
    {
        return 'own'.str_replace('-', '', $company).'_'.$name;
    }

    /**
     * من لا شيء، أو من عقدٍ لنظامٍ تملكه الشركة.
     *
     * @param  array<string, string>  $names
     */
    public function begin(string $company, string $name, array $names, User $by, ?string $contract = null): ConnectProposal
    {
        if (preg_match('/^[a-z0-9][a-z0-9_]{1,25}$/D', $name) !== 1) throw NotBuilt::because('name_unfit');
        $names = array_map(trim(...), array_intersect_key($names, ['ar' => 1, 'en' => 1]));
        if (($names['ar'] ?? '') === '' || ($names['en'] ?? '') === '') throw NotBuilt::because('names_missing');
        $from = $contract === null ? null : ($this->contracts->find($contract) ?? throw NotBuilt::because('no_such_contract'));
        $key = self::keyOf($company, $name);
        $told = ['key' => $key, 'version' => 1, 'names' => $names] + ($from ?? ['area' => 'own', 'api' => ['version' => '1', 'read_on' => now()->toDateString(), 'documents' => []], 'settings' => [], 'hosts' => [], 'datasets' => []]);

        return DB::transaction(function () use ($company, $key, $told, $from, $by): ConnectProposal {
            if (ConnectManifest::query()->where('key', $key)->exists()) throw NotBuilt::because('name_taken');

            return $this->opened($company, $key, $from === null ? ConnectProposal::BY_A_PERSON : ConnectProposal::FROM_A_CONTRACT, $told, null, $by);
        });
    }

    /** النسخةُ التالية، تبدأ كما هذه */
    public function goOnFrom(ConnectManifest $version, User $by): ConnectProposal
    {
        // ما لم يقل أحدٌ «نعم» لكلماته بعدُ، فمن كتبها كتب في التي بعدها
        $wrote = in_array($version->state, [ConnectManifest::WAITING, ConnectManifest::REFUSED, ConnectManifest::WITHDRAWN], true) ? $version->authors : [];

        return DB::transaction(fn (): ConnectProposal => $this->opened($version->company_id, $version->key, ConnectProposal::FROM_A_VERSION, $version->told, $version, $by, $wrote));
    }

    /** خطوةٌ كما صارت. قد يكون فيها خطأ: يُقال معها، والتسليمُ وحدَه لا يقبل خطأ @param array<array-key, mixed> $part */
    public function put(ConnectProposal $proposal, string $step, array $part, int $seen, User $by): ConnectProposal
    {
        return $this->moved($proposal, $seen, function (ConnectProposal $now) use ($step, $part, $by): void {
            $told = Steps::put($now->told, $step, $part);
            if (Steps::isSame($told, $now->told)) return;
            $now->told = $told;
            $now->lines = Lines::after((array) $now->lines, $told);
            self::wroteIn($now, $by);
            self::written($now, $by, ['step' => $step]);
        });
    }

    /**
     * التسليم: من هنا هو نسخةٌ لا تتغيّر، ويقرّر غيرُ من كتب. ما ينتظر شخصاً يُجاب قبله، ولا خطأ فيه، وفي الشركة من يعتمده.
     */
    public function handIn(ConnectProposal $proposal, string $because, int $seen, User $by): ConnectManifest
    {
        try {
            $because = Reason::of($because);
        } catch (NotSo $not) {
            throw NotBuilt::account($not->problems);
        }
        $made = null;
        $this->moved($proposal, $seen, function (ConnectProposal $now) use ($because, $by, &$made): void {
            if (Lines::waiting((array) $now->lines) !== []) throw NotBuilt::because('lines_wait');
            self::wroteIn($now, $by);
            $q = ConnectManifest::query()->where('key', $now->key);
            $q->orderByDesc('version')->lockForUpdate();
            $before = $q->get();
            if ($before->contains('state', ConnectManifest::WAITING)) throw NotBuilt::because('one_waits_already');
            $told = ['key' => $now->key, 'version' => (int) ($before->first()->version ?? 0) + 1] + $now->told;
            $problems = Steps::problems($told);
            if ($problems !== []) throw NotBuilt::because(...array_map(static fn (array $one): string => "fault:{$one['at']}:{$one['why']}", array_slice($problems, 0, 30)));
            Steps::hold($told);
            $standing = $before->firstWhere('state', ConnectManifest::IN_FORCE);
            if ($standing !== null && Steps::isSame(['version' => 1] + $standing->told, ['version' => 1] + $told)) throw NotBuilt::because('nothing_changed');
            if (! Writers::hasAnother($now->company_id, $now->authors)) throw NotBuilt::because('no_second_person');
            // ما جُرّب من كلماتٍ تبدّلت بعده لا يقول عنها شيئاً
            $proven = array_filter((array) $now->proven, static fn (array $one, string $dataset): bool => ($one['digest'] ?? null) === Steps::digestOf($told, $dataset), ARRAY_FILTER_USE_BOTH);
            $made = ConnectManifest::query()->create([
                'company_id' => $now->company_id, 'key' => $now->key, 'version' => $told['version'], 'told' => $told, 'digest' => WrittenManifests::digestOf($told), 'because' => $because,
                'authors' => $now->authors, 'proven' => $proven, 'written_by' => (string) $by->id, 'written_at' => now(),
            ]);
            [$now->state, $now->became_id] = [ConnectProposal::WRITTEN, $made->id];
            self::written($now, $by, ['handed_in' => $told['version']]);
        });

        return $made instanceof ConnectManifest ? $made->refresh() : throw NotBuilt::because('closed_already');
    }

    public function drop(ConnectProposal $proposal, User $by): ConnectProposal
    {
        return $this->moved($proposal, null, static function (ConnectProposal $now) use ($by): void {
            $now->state = ConnectProposal::DROPPED;
            self::written($now, $by, ['dropped' => true]);
        });
    }

    /** @param  array<string, mixed>  $told  @param  list<string>  $wrote  من هي كلماتُه من قبل */
    private function opened(string $company, string $key, string $from, array $told, ?ConnectManifest $follows, User $by, array $wrote = []): ConnectProposal
    {
        if (ConnectProposal::query()->where('open_key', $key)->exists()) throw NotBuilt::because('one_open_already');
        if (ConnectProposal::query()->where('company_id', $company)->where('state', ConnectProposal::OPEN)->count() >= self::MOST_OPEN) throw NotBuilt::because('too_many_open');
        Steps::hold($told);
        // اثنان في اللحظة نفسِها يفصل بينهما الفريدُ في القاعدة
        $row = ConnectProposal::query()->createOrFirst(['open_key' => $key], [
            'company_id' => $company, 'key' => $key, 'came_from' => $from, 'told' => $told, 'authors' => array_values(array_unique([...$wrote, (string) $by->id])), 'follows_id' => $follows?->id, 'created_by' => (string) $by->id,
        ]);
        if (! $row->wasRecentlyCreated) throw NotBuilt::because('one_open_already');
        self::written($row, $by, ['begun' => $from]);

        return $row->refresh();
    }

    /** يُقفل الصفُّ قبل أن يُقرأ، ومن غيّر ما لم يره يُردّ @param Closure(ConnectProposal): void $change */
    private function moved(ConnectProposal $proposal, ?int $seen, Closure $change): ConnectProposal
    {
        return DB::transaction(static function () use ($proposal, $seen, $change): ConnectProposal {
            $now = ConnectProposal::query()->lockForUpdate()->findOrFail($proposal->id);
            if (! $now->isOpen()) throw NotBuilt::because('closed_already');
            if ($seen !== null && $seen !== $now->lock_version) throw NotBuilt::because('changed_meanwhile');
            $change($now);
            if ($now->isDirty()) {
                $now->lock_version++;
                $now->save();
            }

            return $now;
        });
    }

    private static function wroteIn(ConnectProposal $now, User $by): void
    {
        if (! in_array((string) $by->id, $now->authors, true)) $now->authors = [...$now->authors, (string) $by->id];
    }

    /** الخطوةُ والأعدادُ لا ما كُتب فيها @param array<string, mixed> $what */
    private static function written(ConnectProposal $now, User $by, array $what): void
    {
        hub_audit(self::AUDIT, Keepers::MODULE, null, $now->key, ['user_id' => (string) $by->id, 'company_id' => $now->company_id, 'after' => ['connector' => $now->key] + $what]);
    }
}
