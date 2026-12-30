<?php

namespace App\Support\Fabric\Identity;

use App\Models\Fabric\FabricEntity;
use App\Models\Fabric\FabricEntityChange;
use App\Models\Fabric\FabricEntityLink;
use App\Models\User;
use App\Support\Fabric\Intake\Reads;
use App\Support\Fabric\Intake\Tables;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * يكتب الروابطَ والأسئلةَ والرفض، ولا يحكم. الرابطُ يُنهى ويُكتب غيرُه، ولا يُعدَّل مكانُه ولا يُمحى. ومن يناديه أخذ الدورَ
 * قبله، وكلُّ أمرٍ يحمل الشركة.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Fabric/Identity/Hands.php
 *
 * @internal
 */
final class Hands
{
    /** شيءٌ جديدٌ لا يقوم عليه شيءٌ بعد */
    public static function make(string $company, string $kind): int
    {
        return (int) DB::table('fabric_entities')->insertGetId(['company_id' => $company, 'kind' => $kind, 'state' => FabricEntity::STANDS, 'lock_version' => 1, 'made_at' => self::moment()]);
    }

    /** أشياءُ كثيرةٌ في أمرٍ واحد. الدورُ مأخوذٌ فلا أحدَ يصنع غيرَها من هذا النوع لهذه الشركة @return list<int> */
    public static function makeMany(string $company, string $kind, int $many): array
    {
        if ($many < 2) return $many === 1 ? [self::make($company, $kind)] : [];
        $its = static fn (): Builder => DB::table('fabric_entities')->where('company_id', $company)->where('kind', $kind);
        $last = (int) $its()->max('id');
        foreach (array_chunk(array_fill(0, $many, ['company_id' => $company, 'kind' => $kind, 'state' => FabricEntity::STANDS, 'lock_version' => 1, 'made_at' => self::moment()]), 500) as $some) DB::table('fabric_entities')->insert($some);

        return $its()->where('id', '>', $last)->orderBy('id')->pluck('id')->map(intval(...))->all();
    }

    /**
     * كلُّ ما لشيءٍ ينتقل إلى آخر.
     *
     * @param  array<string, mixed>  $how  لماذا هو له، لمفتاحٍ لم يكن له سببٌ غيرُ أنه ذُكر
     * @param  list<int>  $settled  أسئلةٌ أجاب عنها هذا
     */
    public static function join(string $company, string $kind, int $goes, int $stays, array $how, string $act, string $why, ?User $by, array $settled = []): FabricEntityChange
    {
        $rows = self::linked($company, $goes);
        $open = self::rows($company, static fn (Builder $q) => $q->where('fabric_entity_id', $goes)->where('state', FabricEntityLink::PROPOSED));
        self::end($company, [...self::ids($rows), ...self::ids($open), ...$settled]);
        $begun = self::begin(array_map(static fn (stdClass $row): array => ['fabric_entity_id' => $stays, ...($row->rule === 'first_told' ? $how : [])] + (array) $row, $rows), $by, $why);
        $begun = [...$begun, ...self::askAgain($company, array_map(static fn (stdClass $row): array => ['fabric_entity_id' => $stays] + (array) $row, $open))];
        $ended = [...self::ids($rows), ...self::ids($open), ...$settled, ...self::settle($company, $stays)];
        DB::table('fabric_entities')->where('company_id', $company)->where('joined_into_id', $goes)->update(['joined_into_id' => $stays]);
        DB::table('fabric_entities')->where('company_id', $company)->where('id', $goes)->update(['state' => FabricEntity::JOINED, 'joined_into_id' => $stays]);
        self::moved($company, [$goes, $stays]);

        return self::remember($company, $kind, $stays, $goes, $act, $ended, $begun, $why, $by);
    }

    /** @param list<int> $ids @param ?string $as حالُها إن لم تعد ما كانت */
    public static function end(string $company, array $ids, ?string $as = null, ?string $why = null): void
    {
        $now = self::moment();
        foreach (array_chunk($ids, 1000) as $some) {
            $set = ['valid_to' => $now, 'live_key' => null] + ($as === null ? [] : ['state' => $as]) + ($why === null ? [] : ['why' => $why]);
            DB::table('fabric_entity_links')->where('company_id', $company)->whereIn('id', $some)->whereNull('valid_to')->update($set);
        }
    }

    /**
     * ما يقوم من الآن: روابطُ أو أسئلةٌ أو رفض.
     *
     * @param  list<array<string, mixed>>  $rows  كما كانت، بما تغيّر منها
     * @return list<int>
     */
    public static function begin(array $rows, ?User $by = null, ?string $why = null): array
    {
        return array_map(static fn (array $row): int => (int) DB::table('fabric_entity_links')->insertGetId($row), self::asOfNow($rows, $by, $why));
    }

    /** وما لا يُسأل عن رقمه بعدها، في أوامرَ قليلة @param list<array<string, mixed>> $rows كلُّها بالحقول نفسِها */
    public static function beginAll(array $rows): void
    {
        foreach (array_chunk(self::asOfNow($rows, null, null), 250) as $some) DB::table('fabric_entity_links')->insert($some);
    }

    /** @param list<array<string, mixed>> $rows @return list<array<string, mixed>> */
    private static function asOfNow(array $rows, ?User $by, ?string $why): array
    {
        $now = self::moment();
        $who = $by === null ? [] : ['decided_by' => (string) $by->id, 'decided_at' => $now, 'why' => $why];

        return array_map(static function (array $row) use ($now, $who): array {
            $row = $who + $row;

            return ['valid_from' => $now, 'valid_to' => null, 'live_key' => $row['state'] === FabricEntityLink::LINKED ? $row['key'] : null] + array_diff_key($row, ['id' => 1]);
        }, $rows);
    }

    /**
     * أسئلةٌ تستمرّ، حيث لا يسأل أحدٌ السؤالَ نفسَه.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return list<int>
     */
    public static function askAgain(string $company, array $rows): array
    {
        return self::begin(array_values(array_filter($rows, static fn (array $row): bool => ! DB::table('fabric_entity_links')->where('company_id', $company)->where('kind', $row['kind'])
            ->where('origin', $row['origin'])->where('key', $row['key'])->where('fabric_entity_id', $row['fabric_entity_id'])->whereNull('valid_to')->exists())));
    }

    /** أسئلةٌ عن شيءٍ أجاب عنها ما يقوم عليه الآن @return list<int> */
    public static function settle(string $company, int $thing): array
    {
        $hangs = array_flip(array_map(self::ref(...), self::linked($company, $thing)));
        $answered = self::ids(array_values(array_filter(self::rows($company, static fn (Builder $q) => $q->where('fabric_entity_id', $thing)->where('state', FabricEntityLink::PROPOSED)), static fn (stdClass $row): bool => isset($hangs[self::ref($row)]))));
        self::end($company, $answered);

        return $answered;
    }

    /** من قرأه قبل الآن قرأ غيرَ ما هو @param list<int> $things */
    public static function moved(string $company, array $things): void
    {
        foreach (array_chunk(array_values(array_unique($things)), 1000) as $some) DB::table('fabric_entities')->where('company_id', $company)->whereIn('id', $some)->increment('lock_version');
    }

    /**
     * @param  list<int>  $ended
     * @param  list<int>  $begun
     */
    public static function remember(string $company, string $kind, int $thing, ?int $other, string $act, array $ended, array $begun, string $why, ?User $by): FabricEntityChange
    {
        $id = DB::table('fabric_entity_changes')->insertGetId([
            'company_id' => $company, 'kind' => $kind, 'fabric_entity_id' => $thing, 'other_entity_id' => $other, 'act' => $act, 'ended' => Tables::json(array_values(array_unique($ended))), 'begun' => Tables::json($begun),
            'why' => $why, 'made_by' => $by === null ? null : (string) $by->id, 'made_at' => self::moment(),
        ]);

        return FabricEntityChange::query()->where('company_id', $company)->findOrFail($id);
    }

    /**
     * الروابطُ كما في الجدول، بترتيب دخولها، وقوائمُها نصّ.
     *
     * @param  callable(Builder): mixed  $where
     * @return list<stdClass>
     */
    public static function rows(string $company, callable $where, bool $isStanding = true): array
    {
        $rows = DB::table('fabric_entity_links')->where('company_id', $company);
        $where($rows);

        return ($isStanding ? $rows->whereNull('valid_to') : $rows)->orderBy('id')->get()->all();
    }

    /** ما يقوم على شيء @return list<stdClass> */
    public static function linked(string $company, int $thing): array
    {
        return self::rows($company, static fn (Builder $q) => $q->where('fabric_entity_id', $thing)->where('state', FabricEntityLink::LINKED));
    }

    /** ما يقوله كلُّ مفتاحٍ عن نفسه، لقرارٍ يبقى ما بقي ذلك @param array<stdClass> $rows */
    public static function toldBy(array $rows): string
    {
        $told = [];
        foreach ($rows as $row) $told[self::ref($row)] = $row->mark;

        return Tables::json((object) $told);
    }

    /** @param array<stdClass> $rows @return list<int> */
    public static function ids(array $rows): array
    {
        return array_map(static fn (stdClass $row): int => (int) $row->id, array_values($rows));
    }

    public static function ref(stdClass $row): string
    {
        return "{$row->origin}|{$row->key}";
    }

    /** ما يحمله رابطٌ صنعه شخص @return array<string, mixed> */
    public static function byHand(): array
    {
        return ['way' => 'person', 'rule' => 'by_hand', 'rule_version' => Rules::VERSIONS['by_hand'], 'sureness' => Pair::CERTAIN, 'evidence' => '[]', 'against' => '[]'];
    }

    public static function moment(): string
    {
        return CarbonImmutable::now('UTC')->format(Reads::MOMENT);
    }
}
