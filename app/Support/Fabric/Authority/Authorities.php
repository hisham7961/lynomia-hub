<?php

namespace App\Support\Fabric\Authority;

use App\Models\Connect\ConnectSource;
use App\Models\Fabric\FabricAuthority;
use App\Models\User;
use App\Support\Fabric\Contracts\Span;
use App\Support\Fabric\FactScope;
use App\Support\Fabric\Identity\DecisionRefused;
use App\Support\Fabric\Identity\Hands;
use App\Support\Fabric\Identity\Turn;
use App\Support\Fabric\Intake\Tables;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * **من يُعتمد قولُه** في نوعِ حقيقةٍ عند شركة، ومنذ متى. يضعه المالكُ بسببه، وكلُّ قرارٍ نسخةٌ لا تُعدَّل: يأخذ أيّامَه
 * ويترك غيرَها كما كانت.
 *
 * بلا قرارٍ لا يتكلم أحد، فلا يُجمع شيء. ومن انتهى مصدرُه لا يعود مَن قبله يتكلم مكانه: تبقى الأيّامُ بعده بلا متكلمٍ حتى
 * يُقرَّر.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Fabric/Authority/Authorities.php و`Enterprise/Trust/Approving.php`. والفرقُ:
 * يقرّره المالكُ مباشرةً لا اثنان، ولا «متكلمٌ معتاد» حيث لم يُقرَّر.
 */
final class Authorities
{
    public const AUDIT_ACTION = 'اعتماد متكلم لمصادر الشركة';

    public function __construct(private readonly Tables $tables) {}

    /**
     * كلُّ الأيّام بلا ثغرة، بترتيبها.
     *
     * @param  ?Speaks  $asIf  وقرارٌ فوقها لم يُكتب بعد
     * @return non-empty-list<Speaks>
     */
    public function over(string $company, string $fact, ?Speaks $asIf = null): array
    {
        $rows = FabricAuthority::query()->with(['voices', 'madeBy:id,name'])->where('company_id', $company)->where('fact', $fact)->tap(static fn ($q) => $q->orderBy('version'))->get();
        $all = $rows->map(static fn (FabricAuthority $row): Speaks => self::said($row))->all();
        if ($asIf !== null) $all[] = $asIf;
        $ended = self::ended($company);
        $decided = [];
        foreach ($all as $one) {
            $last = $one->isAnybody() ? self::lastDay($one->sources, $ended) : null;
            if ($last !== null) $decided[] = ['from' => $one->from, 'to' => $one->to, 'what' => $one->withNobodyLeft()];
            $to = WhichHolds::earlier($one->to, $last);
            if ($to === null || $one->from === null || $one->from <= $to) $decided[] = ['from' => $one->from, 'to' => $to, 'what' => $one];
        }

        return array_map(static fn (array $part): Speaks => ($part['what'] ?? new Speaks(null, null))->between($part['from'], $part['to']), WhichHolds::divided($decided));
    }

    /** ومنها ما في هذه الأيّام وحدها @return non-empty-list<Speaks> */
    public function within(string $company, string $fact, Span $days, ?Speaks $asIf = null): array
    {
        [$first, $last] = [$days->from->toDateString(), $days->to->toDateString()];
        $in = array_filter($this->over($company, $fact, $asIf), static fn (Speaks $one): bool => ($one->to === null || $one->to >= $first) && ($one->from === null || $one->from <= $last));

        return array_values(array_map(static fn (Speaks $one): Speaks => $one->between(WhichHolds::later($one->from, $first), WhichHolds::earlier($one->to, $last)), $in));
    }

    /**
     * مصادرُ الشركة التي قالت هذا النوعَ أو تقوله.
     *
     * @return array<string, array{id: string, name: string, provider: string, kind: string, since: ?string, until: ?string}>
     */
    public static function telling(string $company, string $fact): array
    {
        $rows = DB::table('connect_sources as s')->join('connect_accounts as a', 'a.id', '=', 's.connect_account_id')->where('s.company_id', $company)
            ->whereExists(static fn ($q) => $q->selectRaw('1')->from('fabric_turns as t')->whereColumn('t.connect_source_id', 's.id')->where('t.dataset', Facts::get($fact)['dataset']))
            ->orderBy('s.name')->orderBy('s.id')->get(['s.id', 's.name', 's.kind', 's.state', 's.given_at', 's.ended_at', 'a.provider']);
        $telling = [];
        foreach ($rows as $row) $telling[(string) $row->id] = ['id' => (string) $row->id, 'name' => (string) $row->name, 'provider' => (string) $row->provider, 'kind' => (string) $row->kind,
            'since' => self::day($row->given_at), 'until' => $row->state === ConnectSource::ENDED ? self::day($row->ended_at) : null];

        return $telling;
    }

    /** كلُّ ما قُرّر، الأحدثُ أوّلاً @return list<FabricAuthority> */
    public function history(string $company, string $fact): array
    {
        return FabricAuthority::query()->with(['voices', 'madeBy:id,name'])->where('company_id', $company)->where('fact', $fact)->orderByDesc('version')->get()->all();
    }

    /**
     * القرارُ كما سيكون، بعد فحصه. لا يكتب شيئاً.
     *
     * @param  list<string>  $sources  الأسبقُ أوّلاً. فارغةً: لا يتكلم أحدٌ في هذه الأيّام
     */
    public function asked(User $by, string $company, string $fact, string $from, ?string $to, array $sources): Speaks
    {
        if (! hub_is_owner($by) || ! FactScope::isOn($company)) throw new DecisionRefused('not_the_owner', 403);
        if (! isset(Facts::ALL[$fact])) throw new DecisionRefused('is_unknown', 404);
        if (! self::isADay($from) || ($to !== null && ! self::isADay($to)) || ($to !== null && $to < $from)) throw new DecisionRefused('days_turned_round');
        $sources = array_values(array_unique($sources));
        if (array_diff($sources, array_keys(self::telling($company, $fact))) !== []) throw new DecisionRefused('no_such_source');
        $asked = new Speaks($from, $to, $sources, $this->last($company, $fact) + 1);
        if (Speaks::areAlike($this->over($company, $fact), $this->over($company, $fact, $asked))) throw new DecisionRefused('nothing_changes');

        return $asked;
    }

    /** بصمةُ ما عُرض على من يقرّر: القرارُ، وما قبله، ومن كان يُختار منهم */
    public function seen(string $company, string $fact, Speaks $asked): string
    {
        return substr(hash('sha256', (string) json_encode([$company, $fact, $asked->version, $asked->from, $asked->to, $asked->sources, array_values(self::telling($company, $fact))], JSON_THROW_ON_ERROR)), 0, 32);
    }

    /**
     * @param  list<string>  $sources
     * @param  ?array<string, mixed>  $compared  الأرقامُ قبله وبعده كما عُرضت
     */
    public function decide(User $by, string $company, string $fact, string $from, ?string $to, array $sources, string $why, string $seen, ?array $compared = null): FabricAuthority
    {
        $why = mb_substr(trim($why), 0, 500);
        $asked = $this->asked($by, $company, $fact, $from, $to, $sources);
        if ($why === '') throw new DecisionRefused('without_a_reason');
        if (! hash_equals($this->seen($company, $fact, $asked), $seen)) throw new DecisionRefused('changed_meanwhile', 409);

        return Turn::take($this->tables, $company, 'speaks', function () use ($by, $company, $fact, $asked, $why, $compared): FabricAuthority {
            // قرّر غيرُه وهو يقرأ
            if ($this->last($company, $fact) + 1 !== $asked->version) throw new DecisionRefused('changed_meanwhile', 409);
            $id = (int) DB::table('fabric_authorities')->insertGetId(['company_id' => $company, 'fact' => $fact, 'version' => $asked->version, 'from_day' => $asked->from, 'to_day' => $asked->to, 'because' => $why,
                'compared' => $compared === null ? null : Tables::json($compared), 'made_by' => (string) $by->id, 'made_at' => Hands::moment()]);
            foreach ($asked->sources as $place => $source) DB::table('fabric_authority_voices')->insert(['company_id' => $company, 'fabric_authority_id' => $id, 'connect_source_id' => $source, 'place' => $place]);
            hub_audit(self::AUDIT_ACTION, 'companies', $company, Facts::get($fact)['label'], ['after' => ['fact' => $fact, 'version' => $asked->version, 'from' => $asked->from, 'to' => $asked->to, 'sources' => $asked->sources, 'why' => $why]]);

            return FabricAuthority::query()->where('company_id', $company)->findOrFail($id);
        });
    }

    private function last(string $company, string $fact): int
    {
        return (int) DB::table('fabric_authorities')->where('company_id', $company)->where('fact', $fact)->max('version');
    }

    private static function said(FabricAuthority $row): Speaks
    {
        return new Speaks(self::day($row->from_day), self::day($row->to_day), $row->voices->map(static fn ($voice): string => (string) $voice->connect_source_id)->values()->all(), $row->version, $row->because, $row->madeBy->name ?? 'حساب محذوف',
            CarbonImmutable::parse($row->made_at, 'UTC')->setTimezone((string) config('app.timezone'))->format('Y-m-d H:i'));
    }

    /** @return array<string, string> ما انتهى من مصادر الشركة، بآخر يومٍ له */
    private static function ended(string $company): array
    {
        return DB::table('connect_sources')->where('company_id', $company)->where('state', ConnectSource::ENDED)->whereNotNull('ended_at')->orderBy('id')->pluck('ended_at', 'id')->map(static fn (string $at): string => (string) self::day($at))->all();
    }

    /** @param list<string> $sources @param array<string, string> $ended @return ?string null ما بقي منها واحد */
    private static function lastDay(array $sources, array $ended): ?string
    {
        $days = array_intersect_key($ended, array_flip($sources));

        return count($days) < count($sources) ? null : max($days);
    }

    private static function day(?string $at): ?string
    {
        return $at === null ? null : substr($at, 0, 10);
    }

    private static function isADay(string $day): bool
    {
        return preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $day, $of) === 1 && checkdate((int) $of[2], (int) $of[3], (int) $of[1]);
    }
}
