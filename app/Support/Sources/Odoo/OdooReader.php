<?php

namespace App\Support\Sources\Odoo;

use App\Models\OdooConnection;
use App\Support\Ops\Odoo;
use Illuminate\Support\Facades\Cache;

/**
 * قارئُ حسابٍ واحد للاستيراد: فوق عميل `Ops\Odoo` نفسِه (حارسُ الوجهة والقراءة فقط والقاطع)،
 * ويزيد عليه الحقولَ المسموحة، و`allowed_company_ids` في كلِّ قراءة، والتقليبَ بالمعرّف.
 *
 * والترتيبُ بـ`id` لا بـ`write_date`: المعرّفُ لا يتبدّل، فتعديلُ سجلٍّ أثناء القراءة لا يزيح ما بعده
 * ولا يُفلته، والمؤشّرُ رقمٌ واحدٌ يُحفظ. (كان Premier يقلّب بـ`write_date` المقصوص إلى الثانية.)
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Odoo/Providers/LiveOdooProvider.php و CapabilityDiscovery.php
 */
final class OdooReader
{
    private Odoo $cli;

    /** @var list<int> */
    private array $companies = [];

    /** @var list<int> ما فوقها من شركات */
    private array $above = [];

    private ?string $lang = null;

    /** @var array<string, list<string>> */
    private array $fields = [];

    public function __construct(OdooConnection $connection, int $timeout = 30)
    {
        $this->cli = Odoo::for($connection)->patient($timeout);
    }

    /**
     * شركاتُ هذا الحساب كما يراها مستخدمُ القراءة.
     *
     * @return list<array<string, mixed>>
     */
    public function companies(): array
    {
        $only = [];
        try {
            // شركاتُ المستخدم المسموحة: إرسالُ غيرها في السياق يُرفض معه الطلبُ كلُّه
            $me = $this->cli->call('res.users', 'read', [[$this->cli->login()], ['company_ids', 'lang']]);
            $ids = is_array($me) ? array_values(array_filter((array) ($me[0]['company_ids'] ?? []), 'is_int')) : [];
            if ($ids) $only = [['id', 'in', $ids]];
            $this->lang = OdooValue::string($me[0]['lang'] ?? null, 10);
        } catch (OdooFailure $e) {
            if ($e->stopsTheConnection()) throw $e;
        }
        $rows = $this->rows($this->cli->call('res.company', 'search_read', [$only], ['fields' => ['id', 'name', 'currency_id', 'parent_id', 'write_date'], 'order' => 'id asc']));
        if ($rows === []) throw new OdooFailure(OdooFailure::PERMISSION, 'لا يرى مستخدمُ القراءة أيَّ شركةٍ في هذا الحساب');

        return $rows;
    }

    /**
     * الشركاتُ التي تُقرأ من هنا فصاعداً. وترتيبُها يهمّ أودو: الأولى هي التي يحسب لها رقمَ الحساب.
     *
     * @param  list<int>  $odooIds
     * @param  list<int>  $above  أصولُها إن كانت فروعاً
     */
    public function forCompanies(array $odooIds, array $above = []): void
    {
        $this->companies = $odooIds;
        $this->above = $above;
    }

    public function has(string $entity, string $field): bool
    {
        return in_array($field, $this->fields($entity), true);
    }

    /** @return list<array<string, mixed>> سجلاتٌ معرّفُها فوق `$after`، وعُدّلت منذ `$since` إن ذُكر */
    public function page(string $entity, int $after, ?string $since, int $limit): array
    {
        $rows = $this->search($entity, [['id', '>', $after], ...($since === null ? [] : ReadModels::since($entity, $this->fields($entity), $since))], $this->fields($entity), $limit);
        // خادمٌ يتجاهل المرشِّح يعيد الصفحةَ نفسَها إلى الأبد
        if ($rows !== [] && ($rows[0]['id'] ?? 0) <= $after) throw new OdooFailure(OdooFailure::NOT_ODOO, 'أودو لم يحترم موضعَ القراءة');

        return $rows;
    }

    /** @param list<int> $ids @return list<array<string, mixed>> */
    public function byIds(string $entity, array $ids): array
    {
        return $ids === [] ? [] : $this->search($entity, [['id', 'in', $ids]], $this->fields($entity), count($ids));
    }

    /** @return array<int, string> المعرّفُ ⇒ وقتُ آخر تعديل، بلا بقيّة الحقول */
    public function index(string $entity, int $after, int $limit): array
    {
        return array_column($this->search($entity, [['id', '>', $after]], ['id', 'write_date'], $limit), 'write_date', 'id');
    }

    /** أرقامُ البنود الباقية لهذه المستندات @param list<int> $parents @return list<int> */
    public function linesOf(string $entity, array $parents, int $after, int $limit): array
    {
        return array_column($this->search($entity, [['id', '>', $after], [ReadModels::PARENT_FIELD[$entity], 'in', $parents]], ['id'], $limit), 'id');
    }

    /** بنودُ هذه المستندات بحقولها @param list<int> $parents @return list<array<string, mixed>> */
    public function children(string $entity, array $parents, int $after, int $limit): array
    {
        return $this->search($entity, [['id', '>', $after], [ReadModels::PARENT_FIELD[$entity], 'in', $parents]], $this->fields($entity), $limit);
    }

    /** @param list<array{0: string, 1: string, 2: mixed}> $where */
    public function count(string $entity, array $where = []): int
    {
        return $this->countAnywhere($entity, [...$where, ...$this->domain($entity)]);
    }

    /** بلا شرط الكيان: ما يراه مستخدمُ القراءة من النموذج كلِّه @param list<array{0: string, 1: string, 2: mixed}> $where */
    public function countAnywhere(string $entity, array $where): int
    {
        $n = $this->cli->call(ReadModels::spec($entity)['model'], 'search_count', [$where], ['context' => $this->context($entity)]);
        if (! is_int($n)) throw new OdooFailure(OdooFailure::NOT_ODOO, 'لم يصل عددٌ من أودو');

        return $n;
    }

    /**
     * معرّفاتُ السجلات وحقولٌ منها: `$fields` من حقول الكيان المسموحة.
     *
     * @param  list<array{0: string, 1: string, 2: mixed}>  $where
     * @param  list<string>  $fields
     * @return list<array<string, mixed>>
     */
    public function pick(string $entity, array $where, array $fields, int $after, int $limit): array
    {
        return $this->search($entity, [['id', '>', $after], ...$where], array_values(array_intersect(['id', ...$fields], $this->fields($entity))), $limit);
    }

    /**
     * عددُ السجلات ومجاميعُها لكلِّ مجموعة، يجمعها أودو ولا تُنقل سجلاتُها. و`read_group` لما قبل ٢٠، وبعدها
     * `formatted_read_group`: يُسأل بالأوّل فإن رفضه الخادمُ سُئل بالثاني.
     *
     * @param  list<array{0: string, 1: string, 2: mixed}>  $where
     * @param  non-empty-list<string>  $sums
     * @param  non-empty-list<string>  $by
     * @return list<array<string, mixed>> لكلِّ مجموعةٍ حقولُ `$by` و`$sums` و`__count`
     */
    public function totals(string $entity, array $where, array $sums, array $by): array
    {
        $model = ReadModels::spec($entity)['model'];
        $domain = [...$where, ...$this->domain($entity)];
        $asked = array_map(fn (string $f) => $f . ':sum', $sums);
        $ctx = $this->context($entity);
        try {
            $rows = $this->cli->call($model, 'read_group', [$domain, $asked, $by], ['lazy' => false, 'context' => $ctx]);
        } catch (OdooFailure $e) {
            if ($e->kind !== OdooFailure::REJECTED) throw $e;
            $rows = $this->cli->call($model, 'formatted_read_group', [$domain, $by, ['__count', ...$asked]], ['context' => $ctx]);
        }
        if (! is_array($rows) || ! array_is_list($rows)) throw new OdooFailure(OdooFailure::NOT_ODOO, 'لم تصل مجاميعُ من أودو');

        return array_map(function (mixed $r) use ($sums) {
            if (! is_array($r) || ! is_int($r['__count'] ?? null)) throw new OdooFailure(OdooFailure::NOT_ODOO, 'وصل مجموعٌ بلا عدد من أودو');
            foreach ($sums as $f) $r[$f] ??= $r[$f . ':sum'] ?? null;

            return $r;
        }, $rows);
    }

    /** @return list<array{0: string, 1: string, 2: mixed}> */
    private function domain(string $entity): array
    {
        return ReadModels::domain($entity, $this->fields($entity), $this->companies, $this->above);
    }

    /** الحقولُ المتاحة ممّا نطلبه — تُسأل القاعدةُ مرّةً في اليوم، وعند تبدّل بيانات الاتصال @return list<string> */
    private function fields(string $entity): array
    {
        if (isset($this->fields[$entity])) return $this->fields[$entity];
        $spec = ReadModels::spec($entity);
        $has = Cache::remember($this->fieldsKey($entity), 86400, function () use ($spec) {
            $map = $this->cli->call($spec['model'], 'fields_get', [], ['attributes' => ['type']]);
            if (! is_array($map) || $map === [] || array_is_list($map)) throw new OdooFailure(OdooFailure::NOT_ODOO, 'لم تصل قائمةُ حقول ' . $spec['model']);

            return array_values(array_intersect([...$spec['required'], ...$spec['optional']], array_keys($map)));
        });
        if ($missing = array_diff($spec['required'], $has)) {
            Cache::forget($this->fieldsKey($entity));
            throw new OdooFailure(OdooFailure::INVALID_FIELD, 'حقولٌ مطلوبةٌ لا يراها مستخدمُ القراءة في ' . $spec['model'] . ': ' . implode('، ', $missing));
        }

        return $this->fields[$entity] = $has;
    }

    private function fieldsKey(string $entity): string
    {
        // ونسخةُ القراءة في المفتاح: حقلٌ جديدٌ يُطلب بعد النشر فوراً. وبقائمةِ أمس يُعاد الجلبُ بلا الحقل ولا يُعاد بعدها
        return $this->cli->cacheKey('fields:' . $entity . ':' . ReadModels::version($entity));
    }

    /** @param list<array{0: string, 1: string, 2: mixed}> $where @param list<string> $fields @return list<array<string, mixed>> */
    private function search(string $entity, array $where, array $fields, int $limit): array
    {
        try {
            return $this->rows($this->cli->call(ReadModels::spec($entity)['model'], 'search_read',
                [[...$where, ...$this->domain($entity)]],
                ['fields' => $fields, 'limit' => $limit, 'order' => 'id asc', 'context' => $this->context($entity)]));
        } catch (OdooFailure $e) {
            // ترقيةٌ أزالت حقلاً: يُسأل عن الحقول من جديد في التشغيلة التالية
            if ($e->kind === OdooFailure::INVALID_FIELD) Cache::forget($this->fieldsKey($entity));
            throw $e;
        }
    }

    private function context(string $entity): array
    {
        // المؤرشفُ يُقرأ أيضاً. والأطرافُ بلا لغةٍ كي يصل اسمُ البلد بالإنجليزية فيُعرف رمزُه، وكذلك أنواعُ حسابات أودو ١٥
        $plain = $entity === 'partners' || $entity === 'accounts' && $this->has($entity, 'user_type_id');

        return ['allowed_company_ids' => $this->companies, 'active_test' => false] + ($this->lang && ! $plain ? ['lang' => $this->lang] : []);
    }

    /** @return list<array<string, mixed>> */
    private function rows(mixed $reply): array
    {
        if (! is_array($reply) || ! array_is_list($reply)) throw new OdooFailure(OdooFailure::NOT_ODOO, 'لم تصل صفوفٌ من أودو — ولا يُعدّ ذلك «لا سجلات»');
        foreach ($reply as $r) {
            if (! is_array($r) || ! is_int($r['id'] ?? null)) throw new OdooFailure(OdooFailure::NOT_ODOO, 'وصل صفٌّ بلا معرّف من أودو');
        }

        return $reply;
    }
}
