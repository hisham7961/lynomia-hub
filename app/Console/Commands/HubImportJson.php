<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * استيراد النسخة الاحتياطية (JSON) — عكس hub:backup تماماً.
 * php artisan hub:import storage/app/backups/hub-....json
 */
class HubImportJson extends Command
{
    protected $signature = 'hub:import {file} {--truncate}';
    protected $description = 'استيراد بيانات Lynomia Hub من ملف JSON إلى قاعدة البيانات';

    public function handle(): int
    {
        $path = $this->argument('file');
        if (! file_exists($path)) { $this->error('الملف غير موجود'); return 1; }

        // **ملفٌ تالف لا يمرّ «بنجاح: 0 سجل»**: نسخةٌ مبتورة النقل كانت تعطي
        // null فتنزلق الحلقات على الفراغ ويُبلَّغ المشغّل أن الاستعادة تمّت —
        // ويكتشف الكارثة بعد فوات إمكانية الحصول على نسخة سليمة.
        // نسخةٌ مشفَّرة (.json.enc) تُفكّ بمفتاح التطبيق (v2.399) — مفتاحٌ مختلف = رسالةٌ لا «0 سجل»
        $db = \App\Console\Commands\HubBackup::readFile($path);
        if (! is_array($db)) {
            $this->error(str_ends_with($path, '.enc')
                ? 'تعذّر فكُّ تشفير النسخة أو قراءتها — APP_KEY مختلفٌ عن الذي أُخذت به، أو الملف معطوب'
                : 'ملف النسخة غير صالح (JSON معطوب)');
            return 1;
        }

        $modules = config('hub.modules');
        $total = 0;
        $rejected = [];   // إعداداتٌ خالفت قاعدةَ الكتالوج فلم تُستعَد — تُقال لا تُبتلع

        // **‎--truncate كان معلَناً ولا يُقرأ**: من يستعيد نسخةً ظنّاً أنها
        // تستبدل القاعدة كان يحصل على دمجٍ صامت — سجلاتٌ قديمة تبقى مختلطةً
        // بالمستعادة، فتتضاعف الفواتير ويعود عميلٌ حُذف عمداً.
        $truncate = (bool) $this->option('truncate');
        $back = new \App\Support\Ops\BackupReturn($db);

        $odoo = new \App\Support\Sources\Odoo\ConnectionRestore((array) ($db['_tables'] ?? []), (array) ($db['settings'] ?? []));
        $write = function () use ($db, $modules, &$total, $truncate, &$rejected, $back, $odoo) {
            if ($truncate) {
                foreach ($modules as $key => $def) {
                    if ($key === 'users') continue;
                    $t = (string) ($def['table'] ?? '');
                    // تُفرَّغ الجداول التي يحملها الملف وحدها — لا يُمسّ ما لا يُستعاد
                    if ($t !== '' && Schema::hasTable($t) && array_key_exists($key, (array) $db)) {
                        DB::table($t)->delete();
                    }
                }
                $this->warn('‎--truncate: أُفرغت جداول الوحدات الموجودة في الملف قبل الاستعادة');
            }

            // الأدوار والمستخدمون أولاً (مراجع) — تاريخ الإنشاء لا يُداس عند التحديث
            foreach ((array) ($db['roles'] ?? []) as $r) {
                $row = [
                    'name' => $r['name'], 'is_owner' => (bool) ($r['all'] ?? false),
                    'scope' => $r['scope'] ?? 'proj',
                    'flags' => json_encode(collect($r)->only(array_keys(\App\Http\Controllers\Web\RoleController::FLAGS))),
                    'matrix' => json_encode($r['m'] ?? []),
                    'field_rules' => json_encode($r['fieldRules'] ?? []),
                    'created_at' => $r['_ca'] ?? now(), 'updated_at' => now(),
                ];
                $back->role($row, DB::table('roles')->where('id', (string) $r['id'])->first());
                $this->upsertRow('roles', (string) $r['id'], $row);
            }

            $blank = $this->blank('users', $db, HubBackup::USER_COLUMNS);
            $known = array_flip(array_diff(Schema::getColumnListing('users'), HubBackup::USER_LEFT_OUT));
            foreach ((array) ($db['users'] ?? []) as $u) {
                /*
                 * نظيرُ HubBackup (F-14): ما صُدِّر يُستعاد. والغيابُ هنا يعني
                 * الحقلَ لم يكن في نسخةٍ قديمةٍ سبقت الإصلاح — فيُترَك على
                 * افتراضِه ولا يُدهَس بقيمةٍ مخترَعة.
                 */
                $row = [
                    'name' => $u['name'], 'email' => $u['email'] ?? Str::slug($u['name']) . '@example.com',
                    'phone' => $u['phone'] ?? null, 'job_title' => $u['title'] ?? null,
                    'role_id' => $u['roleId'] ?? null, 'status' => $u['status'] ?? 'نشط',
                    'notify_prefs' => json_encode($u['nprefs'] ?? []),
                    'companies' => json_encode($u['companies'] ?? []),
                    'allowed_ips' => $u['allowedIps'] ?? null,
                    'expires_at' => $u['expiresAt'] ?? null,
                    'created_at' => now(), 'updated_at' => now(),
                ];
                foreach ([
                    'pwd' => 'password', 'pwdAt' => 'password_changed_at',
                    'mustChange' => 'must_change_password',
                    'totpOn' => 'totp_enabled', 'totpCipher' => 'totp_secret_cipher',
                    'recovery' => 'recovery_codes', 'lockedUntil' => 'locked_until',
                    'companyId' => 'company_id', 'accountType' => 'account_type',
                ] as $key => $col) {
                    if (array_key_exists($key, $u)) $row[$col] = $u[$key];
                }
                if (array_key_exists('clients', $u)) $row['clients'] = json_encode($u['clients'] ?? []);
                $row = array_intersect_key((array) ($u['_x'] ?? []), $known) + $row + $blank;
                // نسخةٌ أقدمُ من عمود النطاق: ما كان يراه يومَها، فالفراغُ كان «كلَّ الشركات»
                if (isset($known['company_reach']) && ! array_key_exists('company_reach', $row)) {
                    $row = ['company_reach' => array_filter((array) ($u['companies'] ?? [])) === [] ? 'all' : 'listed'] + array_fill_keys(['company_reach_at', 'company_reach_by', 'company_reach_ok_at', 'company_reach_ok_by'], null) + $row;
                }

                $now = DB::table('users')->where('id', (string) $u['id'])->first();
                $row['email'] = $back->email((string) $u['id'], (string) $row['email'], $now?->email);
                $back->account($row, $now);
                $this->upsertRow('users', (string) $u['id'], $row);
            }

            foreach ($modules as $key => $def) {
                if ($key === 'users') continue;
                $rows = (array) ($db[$key] ?? []);
                if (! $rows) continue;

                $map = collect($def['fields'])->pluck('col', 'key')->all();
                $cols = array_flip(Schema::getColumnListing($def['table']));
                $blank = $this->blank($key, $db, array_diff(HubBackup::ROW_COLUMNS, ['custom']));
                $hasDel = Schema::hasColumn($def['table'], 'deleted_at');
                $chunk = [];
                foreach ($rows as $row) {
                    $rec = ['id' => $row['id'] ?? (string) Str::uuid(), 'version' => $row['_v'] ?? 1,
                            // التواريخ الحقيقية من النسخة — now() كانت تدوس تاريخ
                            // إنشاء كل سجل (حتى الموجود سلفاً) فتنكسر الفروز الزمنية
                            'created_at' => $row['_ca'] ?? now(), 'updated_at' => $row['_ua'] ?? now(),
                            'archived' => (bool) ($row['_arch'] ?? false)];
                    if (! empty($row['_cb'])) $rec['created_by'] = $row['_cb'];
                    // كل صفٍّ في النسخة كان حياً وقتها — الاستعادة تُحييه:
                    // «حذفٌ خاطئ ثم استرجاع نسخة الأمس» هو أشيع دوافع الاستعادة
                    if ($hasDel) $rec['deleted_at'] = null;
                    $custom = [];
                    foreach ($row as $k => $v) {
                        if (in_array($k, ['id', '_v', '_up', '_by', '_arch', '_ca', '_ua', '_cb', '_x'], true)) continue;
                        if (isset($map[$k])) {
                            $rec[$map[$k]] = is_array($v) ? json_encode($v, JSON_UNESCAPED_UNICODE) : $v;
                        } elseif (str_starts_with($k, 'cf_')) {
                            $custom[$k] = $v;
                        }
                    }
                    if ($custom) $rec['custom'] = json_encode($custom, JSON_UNESCAPED_UNICODE);
                    // وما ليس للجدول عمودُه يُترك: جدولٌ بلا `archived` كان يُسقط الاستعادةَ كلَّها
                    $chunk[] = array_intersect_key($rec + (array) ($row['_x'] ?? []) + $blank, $cols);
                }

                if ($key === 'budgets') {
                    [$chunk, $late] = \App\Support\Metrics\Planning\BudgetPlan::returning($chunk);
                    foreach ($late as $name) $this->warn("⚠️ «{$name}» عادت إلى المحذوفات: كُتبت بعد هذه النسخة موازنةٌ أخرى لمؤشّرها وسنتها، وتبقى هي النافذة");
                }

                $total += $this->upsertUniform($def['table'], $back->ready($def['table'], $chunk));
                $this->info("✓ {$def['label']}: " . count($chunk));
            }

            // الجداول التشغيلية الخام (قيود اليومية، المرفقات، سلسلة التواقيع...)
            foreach ($odoo->rows() as $t => $rows) {
                if (! Schema::hasTable($t) || ! $rows) continue;
                $cols = array_flip(Schema::getColumnListing($t));
                $clean = $back->ready($t, array_values(array_map(fn ($r) => array_intersect_key((array) $r, $cols), (array) $rows)));
                $total += $this->upsertUniform($t, $clean);
                $this->info("✓ {$t}: " . count($clean));
            }
            $back->settle($truncate);

            // **الإعدادات** (WP-9.2): كانت تُكتب هنا خاماً — بلا تحقّقٍ من
            // قواعد الكتالوج وبلا أثرِ تدقيقٍ إطلاقاً. فملفُّ نسخةٍ مُعدَّل كان
            // يقلب سياسةَ أمنٍ في الاستعادة و**لا يعرف أحدٌ أن شيئاً تغيّر**.
            // الآن على الكاتب الواحد: تحقّقٌ، وتشفيرٌ للحسّاس، وإبطالُ خبيئة،
            // وقيدُ تدقيقٍ واحد، وصفُّ تاريخٍ لكل مفتاح.
            $rejected = \App\Support\Platform\Settings::returning(array_filter((array) ($db['settings'] ?? []), fn ($v, $k) => $odoo->setting((string) $k) && $back->setting((string) $k, $v), ARRAY_FILTER_USE_BOTH));
            $odoo->finish();
        };
        if (! \App\Support\Sources\Odoo\ConnectionRestore::alone(fn () => DB::transaction($write), fn (string $name) => $this->warn("استيرادٌ جارٍ من أودو («{$name}»): يُنتظر انتهاؤه قبل الاستعادة"))) {
            $this->error('لم تبدأ الاستعادة ولم يُكتب شيء: لم ينتهِ الاستيرادُ الجاري من أودو. أعد الأمرَ بعد دقائق');

            return 1;
        }

        // ولا `Cache::forget('settings:all')` هنا: الكاتبُ الواحد يُبطلها عند كل كتابة

        $this->info("تم الاستيراد: $total سجل.");
        foreach ($rejected as $why) $this->warn('⚠️ إعدادٌ مرفوض ولم يُستعَد: ' . $why);
        foreach ($back->notes as $why) $this->warn('⚠️ ' . $why);
        foreach ($odoo->notes as $why) $this->warn('⚠️ أودو: ' . $why);
        $back->mark($path, $total);
        if (empty($db['_meta']['columns'])) $this->warn('⚠️ نسخةٌ أُخذت قبل v2.635.4 لا تحمل أعمدةً خارج النماذج (عمليّةُ طلب الموافقة، ومفتاحُ القيد المرحَّل، وأوقاتُ الحضور): بقي منها ما في القاعدة، وما لم يكن فيها عاد فارغاً');

        // الاستعادةُ تكتب الجداولَ مباشرةً فلا يمرّ بها حارسا الخطر والنصّ: يُسمّى ما خالفهما ولا يُغيَّر
        foreach (\App\Support\Insights\Duties\Written::drifted() as $t) $this->warn('⚠️ نصُّه غيرُ نسخته المعتمدة: ' . $t);
        foreach (\App\Support\Platform\CompanyFeatures::onlyEnabled(\App\Support\Insights\Duties\DutyBook::FEATURE) as $c) {
            if (($n = count(\App\Support\Insights\Duties\RiskBook::closedBare(null, $c))) > 0) $this->warn('⚠️ مخاطرُ مغلقةٌ بلا دليلٍ قائم: ' . $n . '، تُراجَع في شاشة الامتثال');
        }

        // **سلسلةُ التدقيق بعد الاستعادة**: سجلاتُ `audits` تُستعاد ببصماتها القديمة
        // (`hash`/`prev_hash` من القاعدة المصدر) بينما رأسُ السلسلة (`audit_chain`)
        // لا يُستعاد — فتلتقي لينتان لا تتّصلان، ويُبلّغ مركزُ الأمان «انقطاعاً» بلا
        // عبثٍ وقع. المخرجُ الصريح: إعادةُ الوصل في سلسلةٍ واحدة.
        if (! empty($db['_tables']['audits']) && ! $back->sameChain) {
            $this->warn('استُعيدت سجلاتُ التدقيق ببصماتها القديمة ورأسُ السلسلة لم يُستعَد — '
                . 'شغّل `php artisan hub:audit-verify --rebuild` لإعادة وصلها في سلسلةٍ واحدة.');
        }

        return 0;
    }

    /**
     * ما كان فارغاً يومَ النسخة يعود فارغاً: النسخةُ لا تكتب الفارغ، فبلا هذا يبقى على السجلّ ما كُتب بعدها (طلبٌ
     * «معلّق» وله معتمِد). والعمودُ الذي أُضيف بعد النسخة يبقى كما هو، والنسخةُ القديمة لا تقول أعمدتَها فلا يُفرَّغ شيء.
     *
     * @param array<string, mixed> $db
     * @param array<int, string> $but
     * @return array<string, null>
     */
    private function blank(string $module, array $db, array $but): array
    {
        $then = array_diff((array) ($db['_meta']['columns'][$module] ?? []), $but);
        $can = array_column(array_filter(Schema::getColumns((string) config("hub.modules.{$module}.table")), fn ($c) => $c['nullable']), 'name');

        return array_fill_keys(array_intersect($then, $can), null);
    }

    /**
     * upsert على صفوفٍ **موحَّدة الأعمدة**: النسخة تُسقط الحقول الفارغة من كل
     * صفٍّ على حدة، وLaravel يبني قائمة أعمدة INSERT من أول صفٍّ وحده — فدفعةٌ
     * غير متجانسة كانت تنفجر «Column count doesn't match» أو تُنزلق قيماً بين
     * الأعمدة بصمت. التطبيع (تعبئة الغائب بـnull) يجعل كل دفعةٍ متجانسة،
     * وقائمة التحديث الصريحة تستثني created_at/created_by فلا يُداسان.
     */
    protected function upsertUniform(string $table, array $rows): int
    {
        if (! $rows) return 0;
        $keys = [];
        foreach ($rows as $r) $keys += array_flip(array_keys($r));
        $template = array_fill_keys(array_keys($keys), null);
        // نسخةٌ قديمة أسقطت النصَّ الفارغ من عمودٍ لا يقبل الفراغ: يعود فارغاً ولا تسقط الاستعادة
        foreach (Schema::getColumns($table) as $c) {
            if (! $c['nullable'] && array_key_exists($c['name'], $template) && preg_match('/char|text/i', (string) $c['type_name'])) $template[$c['name']] = '';
        }

        $update = array_values(array_diff(array_keys($keys), ['id', 'created_at', 'created_by']));
        foreach (array_chunk($rows, 500) as $part) {
            $part = array_map(fn ($r) => array_replace($template, $r), $part);
            DB::table($table)->upsert($part, ['id'], $update ?: null);
        }

        return count($rows);
    }

    /** إدراجٌ أو تحديث لصفٍّ واحد — التحديث لا يمسّ created_at القائم */
    protected function upsertRow(string $table, string $id, array $vals): void
    {
        if (DB::table($table)->where('id', $id)->exists()) {
            unset($vals['created_at']);
            DB::table($table)->where('id', $id)->update($vals);
        } else {
            DB::table($table)->insert(['id' => $id] + $vals);
        }
    }
}
