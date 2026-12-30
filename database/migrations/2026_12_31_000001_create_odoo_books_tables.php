<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * **مرآةُ دفاتر أودو ومخزونه ومشترياته** — وقائعُ للقراءة، معزولةٌ عن `journal_entries` و`fin_documents` و`stock`.
 *
 * - سطرُ الدفتر بعملةِ دفاتر الشركة (`debit`، `credit`)، وعملتُه الأصليّةُ بجانبه إن وُجدت.
 * - اسمُ الحساب ورقمُه لكلِّ شركة: أودو ١٨ يشارك الحسابَ بين شركاتٍ برقمٍ مختلف، فالهويّةُ فيها الشركة.
 * - التسويةُ بيومها: بها يُحسب المتبقّي **في تاريخٍ مضى** لا اليومَ وحده.
 * - رقمٌ لا يقوله المصدر null، ولا يُكتب صفراً.
 *
 * الأصل: premier-dash `bcbd06372` جداول الدفتر والتسوية والدفعات والمخزون والمشتريات، بلا ما يخصّ PostgreSQL.
 */
return new class extends Migration
{
    public function up(): void
    {
        $this->make('odoo_accounts', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('connection_id');
            $t->uuid('odoo_company_id');
            $t->unsignedBigInteger('odoo_id');
            $t->string('code', 64)->nullable();
            $t->string('name', 190);
            $t->string('kind', 40)->nullable();            // account_type كما يسمّيه أودو ١٦+ (asset_receivable، income…)
            $t->boolean('active')->default(true);
            $this->stamps($t);
            $t->unique(['connection_id', 'odoo_company_id', 'odoo_id'], 'odoo_account_company_unique');
        });

        $this->make('odoo_ledger_lines', function (Blueprint $t) {
            $this->identity($t);
            $t->uuid('odoo_company_id');
            $t->unsignedBigInteger('move_odoo_id');
            $t->string('move_name', 64)->nullable();
            $t->string('move_type', 24)->nullable();       // entry|out_invoice|in_invoice|…
            $t->string('state', 16);                       // posted وحده يدخل رقماً
            $t->unsignedBigInteger('account_odoo_id')->nullable();
            $t->unsignedBigInteger('journal_odoo_id')->nullable();
            $t->unsignedBigInteger('partner_odoo_id')->nullable();
            $t->date('entry_day')->nullable();
            $t->date('due_day')->nullable();
            $t->string('currency_code', 3);                // عملةُ دفاتر الشركة
            $t->decimal('debit', 20, 6)->default(0);
            $t->decimal('credit', 20, 6)->default(0);
            $t->string('document_currency', 3)->nullable();
            $t->decimal('document_amount', 20, 6)->nullable();
            $this->stamps($t);
            $t->index(['odoo_company_id', 'state', 'entry_day'], 'odoo_ledger_company_day');
            $t->index(['odoo_company_id', 'account_odoo_id', 'entry_day'], 'odoo_ledger_account_day');
            $t->index(['connection_id', 'move_odoo_id'], 'odoo_ledger_move');
        });

        $this->make('odoo_reconciles', function (Blueprint $t) {
            $this->identity($t);
            $t->uuid('odoo_company_id');
            $t->unsignedBigInteger('debit_line_odoo_id');
            $t->unsignedBigInteger('credit_line_odoo_id');
            $t->date('day')->nullable();                   // أحدثُ يومَي السطرين
            $t->decimal('amount', 20, 6);                  // بعملة الدفاتر
            $this->stamps($t);
            $t->index(['connection_id', 'debit_line_odoo_id'], 'odoo_rec_debit');
            $t->index(['connection_id', 'credit_line_odoo_id'], 'odoo_rec_credit');
        });

        $this->make('odoo_journals', function (Blueprint $t) {
            $this->identity($t);
            $t->uuid('odoo_company_id');
            $t->string('name', 190);
            $t->string('type', 24);                        // sale|purchase|cash|bank|general|credit
            $t->unsignedBigInteger('default_account_odoo_id')->nullable();
            $t->string('currency_code', 3)->nullable();
            $t->boolean('active')->default(true);
            $this->stamps($t);
        });

        $this->make('odoo_payments', function (Blueprint $t) {
            $this->identity($t);
            $t->uuid('odoo_company_id');
            $t->string('name', 64)->nullable();
            $t->string('direction', 12);                   // inbound|outbound
            $t->string('party', 12)->nullable();           // customer|supplier
            $t->unsignedBigInteger('partner_odoo_id')->nullable();
            $t->unsignedBigInteger('journal_odoo_id')->nullable();
            $t->unsignedBigInteger('move_odoo_id')->nullable();
            $t->string('state', 24);
            $t->boolean('internal_transfer')->nullable();  // null = لا يقوله هذا الإصدار
            $t->date('paid_day')->nullable();
            $t->string('currency_code', 3);
            $t->decimal('amount', 20, 6);
            $this->stamps($t);
            $t->index(['odoo_company_id', 'state', 'paid_day'], 'odoo_pay_company_day');
        });

        $this->make('odoo_stock_levels', function (Blueprint $t) {
            $this->identity($t);
            $t->uuid('odoo_company_id');
            $t->unsignedBigInteger('product_odoo_id');
            $t->unsignedBigInteger('location_odoo_id');
            $t->string('location_name', 190)->nullable();
            $t->decimal('quantity', 20, 6);
            $t->decimal('reserved', 20, 6)->nullable();
            $this->stamps($t);
            $t->index(['odoo_company_id', 'product_odoo_id'], 'odoo_stock_company_product');
        });

        $this->make('odoo_purchase_orders', function (Blueprint $t) {
            $this->identity($t);
            $t->uuid('odoo_company_id');
            $t->string('name', 64);
            $t->unsignedBigInteger('partner_odoo_id')->nullable();
            $t->string('state', 24);                       // draft|sent|to approve|purchase|done|cancel
            $t->date('order_day')->nullable();
            $t->date('planned_day')->nullable();
            $t->string('currency_code', 3);
            $t->decimal('amount_untaxed', 20, 6)->default(0);
            $t->decimal('amount_tax', 20, 6)->default(0);
            $t->decimal('amount_total', 20, 6)->default(0);
            $this->stamps($t);
            $t->index(['odoo_company_id', 'state', 'order_day'], 'odoo_po_company_state_day');
        });

        $this->make('odoo_purchase_order_lines', function (Blueprint $t) {
            $this->identity($t);
            $t->uuid('odoo_company_id');
            $t->uuid('purchase_id');
            $t->unsignedBigInteger('purchase_odoo_id');
            $t->unsignedBigInteger('product_odoo_id')->nullable();
            $t->string('name', 500)->nullable();
            $t->date('planned_day')->nullable();
            $t->decimal('quantity', 20, 6)->default(0);
            $t->decimal('received', 20, 6)->nullable();
            $t->decimal('price_subtotal', 20, 6)->default(0);
            $t->string('currency_code', 3);
            $this->stamps($t);
            $t->index('purchase_id');
            $t->index(['odoo_company_id', 'product_odoo_id'], 'odoo_pol_company_product');
        });

        // الاشتراكُ أمرُ بيعٍ منذ أودو ١٧: حقولُه على الأمر نفسِه، وnull حيث لا تطبيقَ اشتراكات
        $this->add('odoo_sales_orders', [
            'is_subscription' => fn (Blueprint $t) => $t->boolean('is_subscription')->nullable(),
            'subscription_state' => fn (Blueprint $t) => $t->string('subscription_state', 24)->nullable(),
            'recurring_monthly' => fn (Blueprint $t) => $t->decimal('recurring_monthly', 20, 6)->nullable(),
            'starts_day' => fn (Blueprint $t) => $t->date('starts_day')->nullable(),
            'ends_day' => fn (Blueprint $t) => $t->date('ends_day')->nullable(),
            'next_invoice_day' => fn (Blueprint $t) => $t->date('next_invoice_day')->nullable(),
        ]);
        // نوعُ الصنف: الخدمةُ لا مخزونَ لها
        $this->add('odoo_products', ['stockable' => fn (Blueprint $t) => $t->boolean('stockable')->nullable()]);
    }

    public function down(): void
    {
        foreach (['odoo_purchase_order_lines', 'odoo_purchase_orders', 'odoo_stock_levels', 'odoo_payments',
            'odoo_journals', 'odoo_reconciles', 'odoo_ledger_lines', 'odoo_accounts'] as $t) {
            Schema::dropIfExists($t);
        }
        foreach (['odoo_sales_orders' => ['is_subscription', 'subscription_state', 'recurring_monthly', 'starts_day', 'ends_day', 'next_invoice_day'],
            'odoo_products' => ['stockable']] as $table => $cols) {
            foreach ($cols as $c) if (Schema::hasColumn($table, $c)) Schema::table($table, fn (Blueprint $t) => $t->dropColumn($c));
        }
    }

    /** @param array<string, callable> $cols */
    private function add(string $table, array $cols): void
    {
        foreach ($cols as $c => $shape) if (! Schema::hasColumn($table, $c)) Schema::table($table, $shape);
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

    private function stamps(Blueprint $t): void
    {
        $t->dateTime('source_write_utc')->nullable();
        $t->dateTime('synced_at')->nullable();
        $t->dateTime('removed_at')->nullable();
        $t->unsignedSmallInteger('transform_version')->default(1);
        $t->timestamps();
    }
};
