<?php

namespace App\Support\Connect\Files;

use App\Models\Company;
use App\Models\Connect\ConnectAccount;
use App\Models\Connect\ConnectSource;
use App\Models\User;
use App\Support\Connect\Files\Shapes\KnownCodes;
use App\Support\Connect\Life\Keepers;
use App\Support\Platform\SchemaCache;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * ما تُحضر إليه الملفّات: حسابُ بنك، أو شركةُ شحن، أو قائمةُ مورّد. وهو مصدرٌ كغيره، إلا أنّ أحداً لا يُسأل عنه عند مزوّد.
 * وكلُّ ما لشركةٍ منها يقف تحت حسابٍ واحدٍ لها بلا سرّ.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Connect/Files/FileSources.php
 */
final class FileSources
{
    public const PROVIDER = 'file';

    /** ما قد يكون عنه ملفّ. ومتجرٌ يُقرأ بنفسه يختلف عنه بحسابه لا بنوعه */
    public const KINDS = ConnectSource::KINDS;

    public const AUDIT = 'فتح مصدر للملفات';

    /** أأُنشئت جداولُ الملفّات؟ تُنشر الشيفرةُ أحياناً قبل ترحيل القاعدة */
    public static function areReady(): bool
    {
        return SchemaCache::hasTable('connect_import_rows');
    }

    /** @return Collection<int, ConnectSource> */
    public function of(string $company): Collection
    {
        return ConnectSource::query()->where('company_id', $company)->where('state', ConnectSource::GIVEN)
            ->whereIn('connect_account_id', ConnectAccount::query()->select('id')->where('origin', ConnectAccount::FILE))->orderBy('name')->orderBy('id')->get();
    }

    public function find(string $company, string $id): ?ConnectSource
    {
        return $this->of($company)->firstWhere('id', $id);
    }

    /** @throws ImportRefused */
    public function open(string $company, User $by, string $kind, string $name, ?string $currency, string $zone): ConnectSource
    {
        $name = Str::squish($name);
        $problems = array_filter([
            $name === '' ? 'source_without_a_name' : null,
            in_array($kind, self::KINDS, true) ? null : 'source_kind_unknown',
            $currency === null || KnownCodes::exists($currency) ? null : 'currency_unknown',
            in_array($zone, timezone_identifiers_list(), true) ? null : 'zone_unknown',
        ]);
        if ($problems !== []) throw new ImportRefused(...array_values($problems));

        return DB::transaction(function () use ($company, $by, $kind, $name, $currency, $zone): ConnectSource {
            // اثنان يفتحان الشيءَ نفسَه في اللحظة نفسِها يأخذان دورَيهما
            Company::query()->lockForUpdate()->findOrFail($company);
            if ($this->of($company)->contains(static fn (ConnectSource $one): bool => $one->kind === $kind && mb_strtolower($one->name) === mb_strtolower($name))) throw new ImportRefused('source_named_twice');

            $account = ConnectAccount::query()->where(['company_id' => $company, 'origin' => ConnectAccount::FILE, 'provider' => self::PROVIDER])->orderBy('created_at')->orderBy('id')->first()
                ?? ConnectAccount::query()->create([
                    'company_id' => $company, 'origin' => ConnectAccount::FILE, 'provider' => self::PROVIDER, 'name' => 'ملفات الشركة', 'manifest_version' => 1,
                    'state' => ConnectAccount::ACTIVE, 'created_by' => $by->id, 'state_by' => $by->id, 'state_at' => now(),
                ]);
            $key = strtolower((string) Str::ulid());
            $source = ConnectSource::query()->create([
                'company_id' => $company, 'connect_account_id' => $account->id, 'held_by' => $company, 'kind' => $kind, 'source_key' => $key, 'live_key' => $key, 'name' => mb_substr($name, 0, 160),
                'currency' => $currency, 'zone' => $zone, 'state' => ConnectSource::GIVEN, 'given_at' => now(), 'given_by' => $by->id,
            ]);
            hub_audit(self::AUDIT, Keepers::MODULE, null, $source->name, ['user_id' => (string) $by->id, 'company_id' => $company, 'after' => ['source' => (string) $source->id, 'kind' => $kind, 'currency' => $currency, 'zone' => $zone]]);

            return $source;
        }, 3);
    }
}
