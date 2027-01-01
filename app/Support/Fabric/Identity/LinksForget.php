<?php

namespace App\Support\Fabric\Identity;

use App\Support\Fabric\Contracts\ForgetsAPerson;
use App\Support\Fabric\Intake\Tables;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * روابطُ العملاء تنسى شخصاً: تذهب بصمتُه منها، ويذهب معها رقمُه في أودو وإلا عُرف به. وما قُرّر عنه يذهب سببُه.
 *
 * وطلبُه يبقى مربوطاً بأمره في أودو: عميلُ الأمر هناك يخصّ أودو، ويُنسى فيه لا هنا.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Fabric/Identity/LinksForget.php
 */
final class LinksForget implements ForgetsAPerson
{
    public function __construct(private readonly Tables $tables) {}

    public function forget(string $company, array $digests, string $instead): int
    {
        // مطابقةٌ بدأت قبله تنتهي أوّلاً، والتاليةُ ترى ما بقي
        $this->tables->takeTurns($company, 'things.customer');
        $its = static fn (): Builder => DB::table('fabric_entity_links')->where('company_id', $company)->where('kind', 'customer');
        // قراءةٌ بقفل: رابطٌ كُتب والنسيانُ ينتظر دورَه لا تراه لقطةُ معاملته
        $things = $its()->whereIn('key', $digests)->lockForUpdate()->pluck('fabric_entity_id')->unique()->values()->all();
        $met = 0;
        if ($things !== []) {
            $met = $its()->where(static fn (Builder $w) => $w->whereIn('key', $digests)->orWhere(static fn (Builder $o) => $o->whereNull('connect_source_id')->whereIn('fabric_entity_id', $things)))
                ->update(['key' => $instead, 'mark' => md5($instead), 'told' => '{}', 'live_key' => null, 'why' => null]);
            // والسببُ المكتوبُ على ما رُبط به قد يذكره، ولو بقي الرابطُ لغيره
            $its()->whereIn('fabric_entity_id', $things)->whereNotNull('why')->update(['why' => null]);
            $its()->where('key', $instead)->whereNull('valid_to')->update(['valid_to' => Hands::moment()]);
            DB::table('fabric_entity_changes')->where('company_id', $company)->where('kind', 'customer')->where(static fn (Builder $w) => $w->whereIn('fabric_entity_id', $things)->orWhereIn('other_entity_id', $things))->update(['why' => '']);
        }

        // وحيث كُتب مع غيرهم: لا بصمتُه ولا رقمُه في أودو
        $names = static fn (string $ref): bool => in_array(Said::parts($ref)[1], $digests, true);
        $its()->where(static function (Builder $w) use ($digests, $things): void {
            $w->whereIn('fabric_entity_id', $things);
            foreach ($digests as $digest) $w->orWhere('told', 'like', "%{$digest}%");
        })->orderBy('id')->select(['id', 'fabric_entity_id', 'told'])->lazyById(500)->each(static function (stdClass $row) use ($company, $things, $names, &$met): void {
            $told = (array) json_decode($row->told, true);
            $left = array_filter($told, static fn (string $ref): bool => ! $names($ref) && ! (in_array($row->fabric_entity_id, $things) && Said::sourceOf($ref) === null), ARRAY_FILTER_USE_KEY);
            if (count($left) === count($told)) return;
            DB::table('fabric_entity_links')->where('company_id', $company)->where('id', $row->id)->update(['told' => Tables::json((object) $left)]);
            $met++;
        });

        return $met;
    }
}
