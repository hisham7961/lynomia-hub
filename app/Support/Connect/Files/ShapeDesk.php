<?php

namespace App\Support\Connect\Files;

use App\Models\Connect\ConnectImport;
use App\Models\Connect\ConnectMapping;
use App\Models\User;
use App\Support\Connect\Files\Shapes\Shape;
use App\Support\Connect\Life\Keepers;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * الأشكالُ التي أكّدتها شركة، نسخةً بعد نسخة: يُقرأ الملفُّ دائماً بالتي كانت قائمةً حين نُظر فيه، وما أدخلته نسخةٌ أقدمُ يبقى
 * كما هو.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Connect/Files/ShapeDesk.php
 */
final readonly class ShapeDesk
{
    public const AUDIT_CONFIRMED = 'تأكيد معنى أعمدة ملف';

    public const AUDIT_ENDED = 'إلغاء معنى أعمدة ملف';

    /** @return Collection<int, ConnectMapping> القائمُ منها */
    public function of(string $company): Collection
    {
        return ConnectMapping::query()->where('company_id', $company)->whereNull('ended_at')->orderBy('name')->orderBy('id')->get();
    }

    public function find(string $company, int $id): ?ConnectMapping
    {
        return ConnectMapping::query()->where('company_id', $company)->find($id);
    }

    /**
     * ما قُرئ به من قبلُ جدولٌ بهذه الأعمدة في هذا المصدر. فبنكٌ آخرُ قد يسمّي أعمدتَه بالأسماء نفسِها ويعني عملةً أخرى، أو
     * يكتب أيّامَه بالعكس.
     *
     * @param  list<string>  $headings
     */
    public function knownBy(ConnectImport $import, array $headings, ?string $kind): ?ConnectMapping
    {
        $read = ConnectImport::query()->where('connect_source_id', $import->connect_source_id)->whereKeyNot($import->id)->whereNotNull('connect_mapping_id')->distinct()->pluck('connect_mapping_id')->all();
        $here = ConnectMapping::query()->where('company_id', $import->company_id)->whereKey($read)->distinct()->pluck('shape')->all();

        return $this->like((string) $import->company_id, $headings, $kind, $here);
    }

    /**
     * ما قُرئ به جدولٌ بهذه الأعمدة، حيثما كان في الشركة.
     *
     * @param  list<string>  $headings
     * @param  ?list<string>  $among  من هذه الأشكال وحدَها
     */
    public function like(string $company, array $headings, ?string $kind, ?array $among = null): ?ConnectMapping
    {
        $all = $this->of($company)->where('headings_digest', Shape::digestOf($headings));
        if ($among !== null) $all = $all->whereIn('shape', $among);
        if ($kind !== null) $all = $all->where('kind', $kind);

        // آخرُ ما أُكّد. والرقمُ يحسم ما أُكّد في الثانية نفسِها
        return $all->sortBy('id')->last();
    }

    /** @throws ImportRefused */
    public function confirm(string $company, User $by, string $name, string $kind, Shape $shape, ?ConnectMapping $instead = null): ConnectMapping
    {
        $name = mb_substr(Str::squish($name), 0, 160);
        $problems = [...($name === '' || Unwelcome::without($name) !== $name ? ['shape_without_a_name'] : []), ...array_map(static fn (string $one): string => 'shape.' . $one, $shape->problems())];
        if ($problems !== []) throw new ImportRefused(...$problems);

        return DB::transaction(function () use ($company, $by, $name, $kind, $shape, $instead): ConnectMapping {
            // من يغيّر شكلاً ينتظر من يغيّره في اللحظة نفسِها
            $before = $instead === null ? null : ConnectMapping::where('company_id', $company)->lockForUpdate()->find($instead->id);
            if ($before !== null && $before->ended_at !== null) throw new ImportRefused('shape_changed_meanwhile');
            if ($before !== null && $before->kind === $kind && $before->name === $name && Shape::of($before->body)->isTheSameAs($shape)) return $before;

            $its = $before->shape ?? strtolower((string) Str::ulid());
            $before?->update(['live' => null, 'ended_at' => now(), 'ended_by' => $by->id]);
            $mapping = ConnectMapping::query()->create([
                'company_id' => $company, 'shape' => $its, 'live' => $its, 'version' => ($before->version ?? 0) + 1, 'name' => $name, 'kind' => $kind, 'dataset' => $shape->dataset,
                'headings_digest' => Shape::digestOf($shape->headings), 'body' => $shape->body(), 'confirmed_by' => $by->id, 'confirmed_at' => now(),
            ]);
            self::told(self::AUDIT_CONFIRMED, $mapping, $by);

            return $mapping;
        }, 3);
    }

    /** لا يُقرأ به ملفٌّ جديد. وما قُرئ به يبقى */
    public function end(string $company, int $id, User $by): void
    {
        DB::transaction(function () use ($company, $id, $by): void {
            $mapping = ConnectMapping::where('company_id', $company)->lockForUpdate()->find($id);
            if ($mapping === null || $mapping->ended_at !== null) return;

            $mapping->update(['live' => null, 'ended_at' => now(), 'ended_by' => $by->id]);
            self::told(self::AUDIT_ENDED, $mapping, $by);
        }, 3);
    }

    private static function told(string $action, ConnectMapping $mapping, User $by): void
    {
        hub_audit($action, Keepers::MODULE, null, $mapping->name, ['user_id' => (string) $by->id, 'company_id' => (string) $mapping->company_id, 'after' => ['mapping' => (int) $mapping->id, 'kind' => $mapping->kind, 'version' => $mapping->version]]);
    }
}
