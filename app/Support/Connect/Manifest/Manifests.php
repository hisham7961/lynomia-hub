<?php

namespace App\Support\Connect\Manifest;

use App\Models\Connect\ConnectAccount;
use App\Support\Connect\Build\WrittenManifests;
use App\Support\Connect\Contracts\GivesManifests;
use App\Support\Connect\Contracts\Refused;
use InvalidArgumentException;

/**
 * البيانُ الذي يعمل عليه حساب: النسخةُ التي أُعطيها بعينها، من أينما جاءت، ومفحوصةً قبل أن تعمل.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Connect/Manifest/Manifests.php
 */
final class Manifests
{
    public const TAG = 'connect.manifests';

    /** @var array<string, Manifest> */
    private array $read = [];

    /** @param  iterable<GivesManifests>  $from */
    public function __construct(private readonly iterable $from) {}

    public function of(ConnectAccount $account): Manifest
    {
        $key = "{$account->origin}:{$account->provider}:{$account->manifest_version}:{$account->company_id}";

        if ($account->manifest_version === null) {
            throw new Refused(Refused::NOT_ASKED, 'manifest_gone');
        }

        // ما كُتب هنا قد يُسحب في أيِّ لحظة، فيُبحث عنه كلَّ مرّة.
        return $account->origin === ConnectAccount::SHIPPED
            ? $this->read[$key] ??= $this->fresh($account->origin, $account->provider, $account->manifest_version, (string) $account->company_id)
            : $this->fresh($account->origin, $account->provider, $account->manifest_version, (string) $account->company_id);
    }

    /** النسخةُ القائمةُ لحسابٍ جديد، أو null حيث لا نسخة. */
    public function newest(string $origin, string $provider, string $company): ?Manifest
    {
        foreach ($this->from as $one) {
            $told = $one->origin() === $origin ? $one->find($provider, null, $company) : null;

            if ($told !== null) {
                return Manifest::of($told);
            }
        }

        return null;
    }

    /** ما يقول إنّ موصلَه لم يعد يُصان، أو null. تقوله النسخةُ الأخيرةُ لحسابات كلِّ النسخ. */
    public function retired(ConnectAccount $account): ?Manifest
    {
        $last = $this->newest($account->origin, $account->provider, (string) $account->company_id);

        return $last?->whyRetired() === null ? null : $last;
    }

    /** من أين يأتي موصلٌ بهذا الاسم: مع Hub، أو كُتب هنا لهذه الشركة. */
    public function originOf(string $provider, string $company): ?string
    {
        foreach ($this->from as $one) {
            if ($one->find($provider, null, $company) !== null) {
                return $one->origin();
            }
        }

        return null;
    }

    /**
     * @param  list<string>|string|null  $company  شركةٌ أو شركاتٌ تُسأل معاً. وnull = كلُّ ما هنا
     * @return list<array{origin: string, manifest: Manifest}>
     */
    public function all(array|string|null $company = null): array
    {
        $all = [];
        $one = is_string($company) ? $company : null;
        foreach ($this->from as $from) {
            foreach ($from instanceof WrittenManifests ? $from->ofAll($one === null ? $company : [$one]) : $from->all($one) as $told) {
                if (ManifestCheck::problems($told) === []) {
                    $all[] = ['origin' => $from->origin(), 'manifest' => Manifest::of($told)];
                }
            }
        }

        return $all;
    }

    private function fresh(string $origin, string $provider, int $version, string $company): Manifest
    {
        foreach ($this->from as $one) {
            $told = $one->origin() === $origin ? $one->find($provider, $version, $company) : null;

            if ($told === null) {
                continue;
            }

            try {
                $manifest = Manifest::of($told);
            } catch (InvalidArgumentException) {
                throw new Refused(Refused::NOT_ASKED, 'manifest_faulty');
            }

            if ($manifest->key === $provider) {
                return $manifest;
            }
        }

        throw new Refused(Refused::NOT_ASKED, 'manifest_gone');
    }
}
