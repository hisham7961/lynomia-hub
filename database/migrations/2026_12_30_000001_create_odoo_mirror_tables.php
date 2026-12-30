<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * **مرآةُ مصادر أودو** — وقائعُ مستوردةٌ للقراءة، معزولةٌ عن قيود Hub (`fin_documents`، `journal_entries`).
 *
 * - هويّةُ كلِّ صفّ: `(connection_id, odoo_id)` فريدة؛ فحسابان لهما المعرّفُ نفسُه لا يتصادمان.
 * - الشركةُ: الصفُّ يشير إلى `odoo_companies`، والربطُ بشركة Hub عليها وحدها — فتغييرُ الربط
 *   يسري فوراً ولا يترك صفوفاً بائتة. وغيرُ المربوط يُستورد ولا يدخل أيَّ رقم.
 * - المبالغُ بعملة المستند كما وردت؛ و`rate_to_company` من أودو إن وُجد، ولا يُفترض ١ أبداً (null = مجهول).
 * - الأوقاتُ المنتهية بـ`_utc` بتوقيتٍ عالميّ كما يكتبها أودو؛ و`*_day` يومُ العمل بتوقيت المنشأة.
 *
 * الأصل: premier-dash `bcbd06372` هجرتا `2026_01_01_000500` و`000600`، بلا ما يخصّ PostgreSQL.
 */
return new class extends Migration
{
    public function up(): void
    {
        $this->make('odoo_companies', function (Blueprint $t) {
            $this->identity($t);
            $t->string('name', 190);
            $t->string('currency_code', 3)->nullable();
            $t->uuid('company_id')->nullable();          // شركةُ Hub — null = غيرُ مربوطة
            $t->uuid('mapped_by')->nullable();
            $t->dateTime('mapped_at')->nullable();
            $this->stamps($t);
            $t->index('company_id');
        });

        $this->make('odoo_partners', function (Blueprint $t) {
            $this->identity($t);
            $t->string('name', 190);
            $t->string('country_code', 2)->nullable();
            $t->unsignedBigInteger('commercial_odoo_id')->nullable();
            $this->stamps($t);
        });

        $this->make('odoo_products', function (Blueprint $t) {
            $this->identity($t);
            $t->string('name', 190);
            $t->string('default_code', 120)->nullable();
            $t->string('category_name', 190)->nullable();
            $t->boolean('active')->default(true);
            $this->stamps($t);
        });

        $this->make('odoo_sales_orders', function (Blueprint $t) {
            $this->identity($t);
            $t->uuid('odoo_company_id');
            $t->string('name', 64);
            $t->unsignedBigInteger('partner_odoo_id')->nullable();
            $t->string('state', 24);                      // draft|sent|sale|done|cancel
            $t->dateTime('ordered_at_utc')->nullable();
            $t->date('order_day')->nullable();
            $this->money($t);
            $t->unsignedBigInteger('team_odoo_id')->nullable();
            $t->string('team_name', 190)->nullable();
            $t->unsignedBigInteger('website_odoo_id')->nullable();
            $t->string('website_name', 190)->nullable();
            $this->stamps($t);
            $t->index(['odoo_company_id', 'state', 'order_day'], 'odoo_so_company_state_day');
        });

        $this->make('odoo_sales_order_lines', function (Blueprint $t) {
            $this->identity($t);
            $t->uuid('odoo_company_id');
            $t->uuid('order_id');
            $t->unsignedBigInteger('order_odoo_id');
            $t->unsignedBigInteger('product_odoo_id')->nullable();
            $t->string('name', 500)->nullable();
            $t->decimal('quantity', 20, 6)->default(0);
            $t->decimal('price_subtotal', 20, 6)->default(0);
            $t->decimal('price_tax', 20, 6)->default(0);
            $t->decimal('price_total', 20, 6)->default(0);
            $t->string('currency_code', 3);
            $t->string('display_type', 24)->nullable();   // قسمٌ أو ملاحظة: ليس بنداً
            $this->stamps($t);
            $t->index('order_id');
            $t->index(['odoo_company_id', 'product_odoo_id'], 'odoo_sol_company_product');
        });

        $this->make('odoo_invoices', function (Blueprint $t) {
            $this->identity($t);
            $t->uuid('odoo_company_id');
            $t->string('name', 64)->nullable();
            $t->string('move_type', 24);                  // out_invoice|out_refund|out_receipt|in_*
            $t->string('state', 16);                      // draft|posted|cancel
            $t->string('payment_state', 24)->nullable();
            $t->unsignedBigInteger('partner_odoo_id')->nullable();
            $t->date('invoice_day')->nullable();
            $t->date('due_day')->nullable();
            $this->money($t);
            $t->decimal('amount_residual', 20, 6)->default(0);
            $t->unsignedBigInteger('team_odoo_id')->nullable();
            $t->string('team_name', 190)->nullable();
            $t->unsignedBigInteger('reversed_odoo_id')->nullable();
            $this->stamps($t);
            $t->index(['odoo_company_id', 'move_type', 'state', 'invoice_day'], 'odoo_inv_company_type_day');
        });

        $this->make('odoo_invoice_lines', function (Blueprint $t) {
            $this->identity($t);
            $t->uuid('odoo_company_id');
            $t->uuid('invoice_id');
            $t->unsignedBigInteger('move_odoo_id');
            $t->unsignedBigInteger('product_odoo_id')->nullable();
            $t->string('name', 500)->nullable();
            $t->decimal('quantity', 20, 6)->default(0);
            $t->decimal('price_subtotal', 20, 6)->default(0);
            $t->decimal('price_total', 20, 6)->default(0);
            $t->string('currency_code', 3);
            $t->string('display_type', 24)->nullable();
            $this->stamps($t);
            $t->index('invoice_id');
            $t->index(['odoo_company_id', 'product_odoo_id'], 'odoo_inl_company_product');
        });

        // مؤشّرُ كلِّ حسابٍ وكيان: موضعُ الصفحة محفوظٌ، فالاستئنافُ من حيث انقطع
        $this->make('odoo_sync_cursors', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('connection_id');
            $t->string('entity', 40);
            $t->dateTime('cursor_write_utc')->nullable();
            $t->unsignedBigInteger('cursor_odoo_id')->nullable();
            $t->dateTime('window_from_utc')->nullable();
            $t->dateTime('complete_through_utc')->nullable();   // قُرئ كاملاً حتى هذه اللحظة — أساسُ الحداثة
            $t->dateTime('first_completed_at')->nullable();     // null = لم يكتمل أوّلُ استيراد (مجهولٌ لا صفر)
            $t->unsignedInteger('source_count')->nullable();
            $t->unsignedInteger('failures')->default(0);
            $t->string('last_error', 500)->nullable();
            $t->timestamps();
            $t->unique(['connection_id', 'entity'], 'odoo_cursor_unique');
        });

        $this->make('odoo_sync_runs', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('connection_id');
            $t->string('entity', 40)->nullable();
            $t->string('status', 20);                     // running|done|partial|failed
            $t->unsignedInteger('read_count')->default(0);
            $t->unsignedInteger('created_count')->default(0);
            $t->unsignedInteger('updated_count')->default(0);
            $t->unsignedInteger('skipped_count')->default(0);
            $t->string('error', 500)->nullable();
            $t->dateTime('started_at');
            $t->dateTime('finished_at')->nullable();
            $t->timestamps();
            $t->index(['connection_id', 'started_at'], 'odoo_run_connection_started');
        });

        // مفتاحُ قدرةٍ لكلِّ شركة: فوق السقف العامّ في hub_features، وغيابُ الصفّ = مغلق
        $this->make('company_features', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('company_id');
            $t->string('feature_key', 80);
            $t->boolean('enabled')->default(false);
            $t->string('reason', 300)->nullable();
            $t->uuid('decided_by')->nullable();
            $t->dateTime('decided_at')->nullable();
            $t->timestamps();
            $t->unique(['company_id', 'feature_key'], 'company_feature_unique');
        });
    }

    public function down(): void
    {
        foreach (['company_features', 'odoo_sync_runs', 'odoo_sync_cursors', 'odoo_invoice_lines', 'odoo_invoices',
            'odoo_sales_order_lines', 'odoo_sales_orders', 'odoo_products', 'odoo_partners', 'odoo_companies'] as $t) {
            Schema::dropIfExists($t);
        }
    }

    private function make(string $table, callable $shape): void
    {
        if (! Schema::hasTable($table)) Schema::create($table, $shape);
    }

    private function identity(Blueprint $t): void
    {
        $t->uuid('id')->primary();
        $t->uuid('connection_id');
        $t->unsignedBigInteger('odoo_id');
        $t->unique(['connection_id', 'odoo_id']);
    }

    private function money(Blueprint $t): void
    {
        $t->string('currency_code', 3);
        $t->decimal('amount_untaxed', 20, 6)->default(0);
        $t->decimal('amount_tax', 20, 6)->default(0);
        $t->decimal('amount_total', 20, 6)->default(0);
        $t->decimal('rate_to_company', 28, 12)->nullable();
    }

    private function stamps(Blueprint $t): void
    {
        $t->dateTime('source_write_utc')->nullable();     // write_date في المصدر
        $t->dateTime('synced_at')->nullable();
        $t->dateTime('removed_at')->nullable();           // غاب من المصدر: يبقى أثراً ويخرج من الأرقام
        $t->unsignedSmallInteger('transform_version')->default(1);
        $t->timestamps();
    }
};
