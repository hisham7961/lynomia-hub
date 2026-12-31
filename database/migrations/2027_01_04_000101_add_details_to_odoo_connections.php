<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * تفاصيلُ اتصال أودو، وإذنُ الوجهة الخاصة لاتصالٍ بعينه.
 *
 * كلُّ عمودٍ يقبل الفراغ، والفراغُ هو ما كان قبله: الاتصالُ القائم يعمل بعد الهجرة كما كان بلا إعادة إدخال.
 * و`adopted_from` **آخرُ** ما يُضاف: وجودُه يقول إن ما قبله كلَّه موجود ({@see \App\Models\OdooConnection::extended()}).
 *
 * الأصل: premier-dash bcbd06372 backend/database/migrations (odoo_connections و odoo_private_destinations)
 */
return new class extends Migration
{
    private const COLUMNS = ['protocol', 'page_size', 'timeout_seconds', 'key_ends_on', 'health', 'failed_at', 'failed_kind', 'failed_why',
        'rights', 'rights_found', 'rights_at', 'purge_at', 'purged_at', 'purged_companies', 'adopted_from'];

    public function up(): void
    {
        if (! Schema::hasTable('odoo_private_routes')) {
            Schema::create('odoo_private_routes', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->string('connection_id', 36)->unique();      // معرّفُ الاتصال، أو default لاتصال الإعدادات
                $t->string('scheme', 5);
                $t->string('host', 253);
                $t->unsignedInteger('port');
                $t->string('addresses', 500);                   // ما أدّى إليه الاسمُ حين طُلب الإذن، بفواصل
                $t->text('certificate')->nullable();            // شهادةٌ عامّة لا سرَّ فيها
                $t->char('fingerprint', 64)->nullable();
                $t->string('reason', 300)->nullable();
                $t->uuid('allowed_by')->nullable();
                $t->timestamp('allowed_at')->nullable();        // فارغ = طُلب ولم يُؤذن
                $t->timestamps();
            });
        }

        $this->add('protocol', fn (Blueprint $t) => $t->string('protocol', 20)->nullable());                    // فارغ = json_rpc
        $this->add('page_size', fn (Blueprint $t) => $t->unsignedSmallInteger('page_size')->nullable());
        $this->add('timeout_seconds', fn (Blueprint $t) => $t->unsignedSmallInteger('timeout_seconds')->nullable());
        $this->add('key_ends_on', fn (Blueprint $t) => $t->date('key_ends_on')->nullable());
        $this->add('health', fn (Blueprint $t) => $t->string('health', 20)->nullable());                        // ok|failing
        $this->add('failed_at', fn (Blueprint $t) => $t->timestamp('failed_at')->nullable());
        $this->add('failed_kind', fn (Blueprint $t) => $t->string('failed_kind', 30)->nullable());
        $this->add('failed_why', fn (Blueprint $t) => $t->string('failed_why', 300)->nullable());
        $this->add('rights', fn (Blueprint $t) => $t->string('rights', 20)->nullable());                        // read_only|may_write|unanswered
        $this->add('rights_found', fn (Blueprint $t) => $t->text('rights_found')->nullable());
        $this->add('rights_at', fn (Blueprint $t) => $t->timestamp('rights_at')->nullable());
        $this->add('purge_at', fn (Blueprint $t) => $t->timestamp('purge_at')->nullable());                     // أُمر بمسح بياناته
        $this->add('purged_at', fn (Blueprint $t) => $t->timestamp('purged_at')->nullable());                   // اكتمل المسح
        $this->add('purged_companies', fn (Blueprint $t) => $t->text('purged_companies')->nullable());          // شركاتُ Hub التي كانت مربوطةً به
        $this->add('adopted_from', fn (Blueprint $t) => $t->string('adopted_from', 20)->nullable());            // settings = صفُّ اتصال الإعدادات
        if (! Schema::hasIndex('odoo_connections', 'odoo_connection_adopted')) {
            Schema::table('odoo_connections', fn (Blueprint $t) => $t->unique('adopted_from', 'odoo_connection_adopted'));
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('odoo_private_routes');
        if (Schema::hasIndex('odoo_connections', 'odoo_connection_adopted')) {
            Schema::table('odoo_connections', fn (Blueprint $t) => $t->dropUnique('odoo_connection_adopted'));
        }
        // صفُّ الإعدادات المُتبنّى يُعلَّم محذوفاً: بلا وسمه يصير خادماً ثانياً بلا مفتاح. وبياناتُه تبقى لمن يمسحها
        if (Schema::hasColumn('odoo_connections', 'adopted_from')) {
            DB::table('odoo_connections')->whereNotNull('adopted_from')->whereNull('deleted_at')->update(['deleted_at' => now(), 'active' => false]);
        }
        foreach (array_reverse(self::COLUMNS) as $c) {
            if (Schema::hasColumn('odoo_connections', $c)) Schema::table('odoo_connections', fn (Blueprint $t) => $t->dropColumn($c));
        }
    }

    private function add(string $col, callable $shape): void
    {
        if (! Schema::hasColumn('odoo_connections', $col)) Schema::table('odoo_connections', $shape);
    }
};
