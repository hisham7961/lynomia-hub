<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\ColumnDefinition;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * **ملفّاتٌ يحضرها شخص**: معنى أعمدة الجدول كما أكّده، وكلُّ ملفٍّ نُظر فيه وما صار إليه، وأيَّ صفوفٍ جاء بها.
 *
 * - الملفُّ نفسُه يقف مختوماً على القرص حتى يُدخَل أو يُترك، ثم يُمحى (`file_gone_at`). ولا يُكرَّر هنا شيءٌ ممّا فيه.
 * - `live` = شكلُ الجدول ما دامت نسختُه قائمة، و`taken_key` = المصدرُ والنوعُ وبصمةُ الملفّ ما دام داخلاً، و`met_key` = رقمُ
 *   الصفّ ما لم يُردّ: ثلاثةُ فهارسَ فريدةٍ بلا فهرسٍ جزئيّ (MySQL وSQLite يقبلان تكرارَ null).
 * - `turn` يزيد كلّما غُيّر الاستيرادُ أو أخذه عاملٌ، فمن انقطع وأُخذ مكانُه لا يكتب على ما بعده.
 *
 * الأصل: premier-dash bcbd06372 backend/database/migrations/{2027_08_10_090000,2027_08_10_092000}
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('connect_mappings')) Schema::create('connect_mappings', function (Blueprint $t) {
            $t->id();
            $t->uuid('company_id');
            $t->ulid('shape');                              // واحدٌ لنسخ الشكل كلِّها
            $t->ulid('live')->nullable();
            $t->unsignedInteger('version');
            $t->string('name', 160);
            $t->string('kind', 40);                         // نوعُ الجدول: مجهّزٌ أو نوعُ حقائق
            $t->string('dataset', 40);
            $t->char('headings_digest', 64);                // أسماءُ الأعمدة أيّاً كان ترتيبُها
            $t->json('body');
            $t->uuid('confirmed_by');
            $t->dateTime('confirmed_at');
            $t->uuid('ended_by')->nullable();
            $t->dateTime('ended_at')->nullable();
            $t->timestamps();
            $t->unique(['company_id', 'shape', 'version'], 'connect_mappings_version_once');
            $t->unique(['company_id', 'live'], 'connect_mappings_one_stands');
            $t->index(['company_id', 'headings_digest']);
        });

        if (! Schema::hasTable('connect_imports')) Schema::create('connect_imports', function (Blueprint $t) {
            $t->id();
            $t->uuid('company_id');
            $t->uuid('connect_source_id');
            $t->string('file_name', 255);
            $t->char('file_sha256', 64);
            $t->unsignedInteger('file_bytes');
            $t->string('format', 8);
            $t->string('letters', 16)->nullable();
            $t->string('file_path', 191)->nullable();       // null متى مُحي
            $t->dateTime('kept_until')->nullable();
            $t->dateTime('file_gone_at')->nullable();
            $t->string('kind', 40)->nullable();
            $t->string('dataset', 40)->nullable();
            $t->unsignedBigInteger('connect_mapping_id')->nullable();
            $t->json('told')->nullable();                   // ما قاله شخصٌ عن هذا الملفّ وحدَه
            $t->json('found')->nullable();                  // ما وُجد فيه: أعدادٌ وأيّامٌ وأرصدةٌ ورموز
            $t->char('looked_digest', 64)->nullable();      // بصمةُ ما عُرض. ولا يُدخَل إلا ما عُرض
            $t->char('taken_key', 64)->nullable();
            $t->string('state', 8);
            $t->string('state_why', 64)->nullable();
            $t->unsignedInteger('turn')->default(0);
            $t->unsignedTinyInteger('tries')->default(0);   // كم أُخذ ولم يتقدّم
            $t->dateTime('busy_until')->nullable();
            $t->json('done')->nullable();                   // كم سطراً دخل من كلِّ نوع، أو أين بلغ الاسترجاع: من حيث يُستأنف
            foreach (['rows_read', 'rows_fresh', 'rows_changed', 'rows_same', 'rows_older', 'rows_refused', 'rows_gone'] as $count) $t->unsignedInteger($count)->default(0);
            $t->date('covers_from')->nullable();
            $t->date('covers_to')->nullable();
            $t->char('account_digest', 64)->nullable();     // بصمةُ رقم الحساب بمفتاح الشركة، وآخرُ أربعةٍ منه
            $t->string('account_hint', 8)->nullable();
            $t->uuid('brought_by');
            $t->uuid('looked_by');
            $t->dateTime('looked_at');
            $t->uuid('taken_by')->nullable();
            $t->dateTime('taken_at')->nullable();
            $t->uuid('undone_by')->nullable();
            $t->dateTime('undone_at')->nullable();
            $t->string('undone_because', 500)->nullable();
            $t->string('undone_from', 8)->nullable();       // حالُه قبل طلب الاسترجاع: إليها يعود إن رُدّ الطلبُ قبل أن يبدأ
            $t->timestamps();
            $t->unique('taken_key', 'connect_imports_once');
            $t->index(['company_id', 'looked_at']);
            $t->index(['connect_source_id', 'state']);
            $t->index(['connect_source_id', 'file_sha256']);
            $t->index(['state', 'busy_until']);
            $t->index('kept_until');
            $t->index('connect_mapping_id');
        });

        if (! Schema::hasTable('connect_import_rows')) Schema::create('connect_import_rows', function (Blueprint $t) {
            $t->id();
            $t->uuid('company_id');
            $t->unsignedBigInteger('connect_import_id');
            $t->uuid('connect_source_id');
            $t->string('dataset', 40);
            $this->exact($t->string('key', 191)->nullable());       // رقمُ الشيء عند مصدره. وnull لسطرٍ لم يُقرأ إلى رقمه
            $this->exact($t->string('met_key', 191)->nullable());
            $t->unsignedInteger('line');
            $t->string('was', 8);                           // fresh|known|refused
            $t->string('why', 40)->nullable();
            $t->string('field', 80)->nullable();
            $t->unsignedInteger('revision')->nullable();    // حالتُه التي قالها هذا الملفّ، لتعود إن سُحب ما بعدها
            $t->dateTime('said_at', 6)->nullable();         // اللحظةُ التي قيل عنها
            $t->unique(['connect_import_id', 'dataset', 'met_key'], 'connect_import_rows_once');
            $t->index(['connect_source_id', 'dataset', 'key'], 'connect_import_rows_told');
            $t->index(['connect_import_id', 'was', 'line'], 'connect_import_rows_refused');
        });
    }

    public function down(): void
    {
        foreach (['connect_import_rows', 'connect_imports', 'connect_mappings'] as $table) Schema::dropIfExists($table);
    }

    private function exact(ColumnDefinition $column): void
    {
        if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) $column->collation('utf8mb4_bin');
    }
};
