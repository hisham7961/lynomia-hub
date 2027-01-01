<?php

namespace App\Support\Connect\Registry;

use App\Models\Connect\ConnectAccount;
use App\Models\Connect\ConnectEvidence;
use App\Support\Connect\Contracts\Refused;
use App\Support\Connect\Manifest\Manifest;
use App\Support\Connect\Manifest\Manifests;
use App\Support\Connect\Manifest\ShippedManifests;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * كلُّ مزوّدٍ يعرفه Hub، وإلى أين ثبت. تُحسب الدرجةُ كلَّ مرّةٍ ممّا يوجد: بيانٌ يجتاز فحصَه، ودليلٌ يسمّي هذا البيانَ
 * بعينه، وما قرأه حسابٌ وأكّده شخص. لا يكتبها أحد، ونسخةٌ أخرى تبدأ من جديد.
 *
 * ولا تقول شيئاً عن حال اتصال: قد يثبت موصلٌ ويفقد حسابٌ عليه حقَّه.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Connect/Registry/Connectors.php
 */
final readonly class Connectors
{
    public function __construct(private Manifests $manifests, private ShippedManifests $shipped) {}

    /**
     * @param  list<string>|null  $companies  شركاتُ من يسأل: دليلُ شركةٍ أخرى لا يُقال له. وnull = كلُّها
     * @return array<string, Connector> بالمفتاح؛ وما يُعرف فقط يأتي بعد ما بُني
     */
    public function all(?array $companies): array
    {
        $evidence = self::of(ConnectEvidence::query(), $companies)->oldest('id')->get(['provider', 'manifest_digest', 'kind', 'dataset', 'confirmed_at'])->groupBy('provider');
        $accounts = self::of(ConnectAccount::query(), $companies)->where('state', ConnectAccount::ACTIVE)->oldest('id')->get(['id', 'provider', 'answered_at', 'failing_since', 'failing_why'])->groupBy('provider');
        $all = [];

        foreach ($this->manifests->all($companies) as ['origin' => $origin, 'manifest' => $manifest]) {
            [$state, $why] = $this->stateOf($manifest, $evidence->get($manifest->key, collect()), $accounts->get($manifest->key, collect()));
            $retired = $manifest->told['retired'] ?? null;
            $all[$manifest->key] = new Connector($manifest->key, $manifest->names, $manifest->area, $origin, $state, $why, $manifest, is_array($retired) ? array_intersect_key($retired, ['en' => 1, 'ar' => 1]) : null);
        }

        foreach ($this->known() as $key => $one) {
            $all[$key] ??= new Connector($key, $one['names'], $one['area'], ConnectAccount::SHIPPED, isset($one['blocked']) ? Connector::BLOCKED : Connector::CATALOGUED, [], null, $one['blocked'] ?? $one['why'], $one['by_file'] ?? []);
        }

        return $all;
    }

    /**
     * @template T of ConnectEvidence|ConnectAccount
     *
     * @param  Builder<T>  $rows
     * @param  list<string>|null  $companies
     * @return Builder<T>
     */
    private static function of(Builder $rows, ?array $companies): Builder
    {
        return $companies === null ? $rows : $rows->whereIn('company_id', $companies);
    }

    /**
     * @param  Collection<int, ConnectEvidence>  $evidence
     * @param  Collection<int, ConnectAccount>  $accounts
     * @return array{0: string, 1: array<string, mixed>}
     */
    private function stateOf(Manifest $manifest, Collection $evidence, Collection $accounts): array
    {
        if ($manifest->whyRetired() !== null) {
            return [Connector::RETIRED, []];
        }

        $digest = $manifest->digest();
        $seen = $evidence->where('manifest_digest', $digest);
        $live = $seen->where('kind', ConnectEvidence::LIVE);
        $sandbox = $seen->where('kind', ConnectEvidence::SANDBOX);
        $proof = self::triedOn($manifest);
        // قرأ مرّة، والآن يلقى كلُّ حسابٍ عليه جواباً غيرَ ما يقوله البيان: المزوّدُ تغيّر.
        $broken = $accounts->filter(static fn (ConnectAccount $one): bool => $one->failing_since !== null && in_array($one->failing_why, [Refused::BAD_QUESTION, Refused::NOT_AN_ANSWER, Refused::ERROR_INSIDE], true));

        return match (true) {
            ($live->isNotEmpty() || $sandbox->isNotEmpty()) && $broken->isNotEmpty() && $broken->count() === $accounts->count() => [Connector::DEGRADED, ['accounts' => $broken->count(), 'since' => $broken->min('failing_since')?->toIso8601String()]],
            $live->isNotEmpty() => [Connector::LIVE_VERIFIED, self::told($live)],
            $sandbox->isNotEmpty() => [Connector::SANDBOX_VERIFIED, self::told($sandbox)],
            $proof !== null => [Connector::FIXTURE_TESTED, ['answers' => $proof['answers'] ?? null]],
            default => [Connector::IMPLEMENTED, []],
        };
    }

    /**
     * @param  Collection<int, ConnectEvidence>  $evidence
     * @return array<string, mixed>
     */
    private static function told(Collection $evidence): array
    {
        return ['datasets' => $evidence->pluck('dataset')->unique()->sort()->values()->all(), 'confirmed_at' => $evidence->max('confirmed_at')?->toIso8601String()];
    }

    /**
     * الدليلُ على أنّ هذا البيانَ بعينه قرأ الإجابات المصنوعة له، أو null.
     *
     * @return array{manifest: string, answers: int}|null
     */
    public static function triedOn(Manifest $manifest): ?array
    {
        // نسخةٌ أقدمُ ما زالت عليها حساباتٌ تحفظ دليلَها بجانبه.
        foreach ([self::proofOf($manifest->key), self::proofOf("{$manifest->key}.v{$manifest->version}")] as $at) {
            $proof = is_file($at) ? json_decode((string) file_get_contents($at), true) : null;

            if (is_array($proof) && ($proof['manifest'] ?? null) === $manifest->digest()) {
                return $proof;
            }
        }

        return null;
    }

    /** أين كُتب أنّ إجاباتٍ مصنوعةً لبيانٍ نجحت، يكتبه الاختبارُ الذي يشغّلها. */
    public static function proofOf(string $key): string
    {
        return resource_path("connect/proof/{$key}.json");
    }

    /**
     * ما يسمّيه الدليلُ ولم يبنه أحد.
     *
     * @return array<string, array{names: array{en: string, ar: string}, area: string, why?: array{en: string, ar: string}, blocked?: array{en: string, ar: string}, by_file?: list<string>}>
     */
    public function known(): array
    {
        $file = $this->shipped->folder.'/'.ShippedManifests::CATALOGUE.'.php';

        return is_file($file) ? require $file : [];
    }
}
