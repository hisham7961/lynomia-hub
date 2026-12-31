<?php

namespace App\Support\Fabric\Keep;

use App\Models\Company;
use App\Models\User;
use App\Support\Fabric\CanonicalJson;
use App\Support\Fabric\Contracts\ForgetsAPerson;
use App\Support\Fabric\Datasets\Datasets;
use App\Support\Fabric\Datasets\Words;
use App\Support\Fabric\Intake\Persons;
use App\Support\Fabric\Intake\Tables;
use Illuminate\Support\Facades\DB;

/**
 * شخصٌ طلب أن تنساه الشركة. كلُّ ما يدلّ عليه، في الحقائق وفي كلِّ حالةٍ قيلت، يصير بصمةً صُنعت من لا شيء: فتبقى الطلباتُ
 * ومبالغُها ولا يُعرف بها أحد.
 *
 * والأثرُ يقول إنه فُعل ومن فعله وكم صفّاً مسّ، ولا يقول لمن. ولا قائمةَ للمنسيّين: طلبٌ لاحقٌ له عميلٌ جديد، والقديمُ يبقى
 * بلا صاحبٍ إن قُرئ مصدرُه ثانية.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Fabric/Keep/Forget.php
 */
final class Forget
{
    public const AUDIT_ACTION = 'نسيان شخص في حقائق المصادر';

    /** بمَ يُعرف */
    public const KINDS = ['email' => 'بريده', 'phone' => 'هاتفه', 'number' => 'رقمه في المتجر', 'account' => 'رقم حسابه'];

    /** @param iterable<ForgetsAPerson> $others */
    public function __construct(private readonly Persons $persons, private readonly Tables $tables, private readonly iterable $others = []) {}

    /**
     * للمالك وحده. ويعمل والقدرةُ مطفأة: ما دخل ما زال محفوظاً.
     *
     * @return int كم صفّاً ذكره، في الحقائق وحالاتها
     */
    public function person(string $company, string $kind, string $value, User $by): int
    {
        abort_unless((bool) $by->role?->is_owner, 403);
        abort_unless(isset(self::KINDS[$kind]) && Company::query()->whereKey($company)->exists(), 404);
        // شرطةٌ أو صفرٌ ليس أحداً، ولا يُؤخذ على كلِّ من لا يُعرف عنه غيرُها
        abort_unless(Persons::canBe($kind, $value), 422, Words::nobody());

        $sources = DB::table('connect_sources')->where('company_id', $company)->orderBy('id')->pluck('id')->map('strval')->all();
        $sets = array_filter(Datasets::all(), static fn ($set): bool => $set->person() !== null);
        foreach ($sets as $set) foreach ($sources as $source) $this->tables->readyTurns($source, $set->key);

        return DB::transaction(function () use ($company, $kind, $value, $sources, $sets): int {
            // لا أحدَ يُدخله ثانيةً ما دام هذا يجري
            foreach ($sets as $set) foreach ($sources as $source) $this->tables->takeTurns($source, $set->key);
            $digest = $this->persons->digest($company, $kind, $value) ?? abort(422, Words::nobody());
            // رقمٌ عند متجرٍ شخصٌ آخرُ في كلِّ متجر، وقد يُقصد أيٌّ منها
            $digests = $digest[0] === 'n' ? array_map(fn (string $source): string => $this->persons->ofSource($company, $source, $digest), $sources) : [$digest];
            $met = $this->digests($company, $digests, 'x' . bin2hex(random_bytes(32)));
            hub_audit(self::AUDIT_ACTION, 'companies', $company, null, ['after' => ['rows' => $met]]);

            return $met;
        }, 3);
    }

    /**
     * كلُّ ما يحمل هذه البصمات. في معاملة من يناديه: النسيانُ نفسُه، واستعادةُ نسخةٍ أُخذت قبله.
     *
     * @param  list<string>  $digests  كلُّ ما يدلّ على شخصٍ واحدٍ في هذه الشركة
     */
    public function digests(string $company, array $digests, string $instead): int
    {
        $met = 0;
        foreach (Datasets::all() as $set) {
            if (($field = $set->person()) === null) continue;
            // وما كتبه البنكُ بجانب حركته يذهب معه: فيه اسمُه
            $words = Tables::closedFields($set);
            $met += DB::table($set->table())->where('company_id', $company)->whereIn($field, $digests)->update([$field => $instead] + array_fill_keys($words, null));
            $met += $this->records($company, $set->key, $field, $words, $digests, $instead);
        }
        foreach ($this->others as $other) $met += $other->forget($company, $digests, $instead);

        return $met;
    }

    /**
     * @param  list<string>  $words  ما فيه من نصوصٍ مختومة
     * @param  list<string>  $digests
     */
    private function records(string $company, string $dataset, string $field, array $words, array $digests, string $instead): int
    {
        $met = 0;
        while (($records = DB::table('fabric_records')->where('company_id', $company)->where('dataset', $dataset)->whereIn('person', $digests)->orderBy('id')->limit(500)->get(['id', 'body', 'digest', 'is_gone'])->all()) !== []) {
            foreach ($records as $record) {
                $body = (array) json_decode($record->body, true, flags: JSON_THROW_ON_ERROR);
                if (isset($body[$field])) $body[$field] = $instead;
                $body = array_diff_key($body, array_flip($words));
                DB::table('fabric_records')->where('id', $record->id)->where('company_id', $company)
                    ->update(['person' => $instead, 'body' => Tables::json((object) $body), 'digest' => $record->is_gone ? $record->digest : CanonicalJson::digest($body)]);
                $met++;
            }
        }

        return $met;
    }
}
