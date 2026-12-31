<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\ColumnDefinition;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * **جدولٌ لكلِّ نوعِ حقيقةٍ وجدولٌ لكلِّ تابع** — ما يقوم الآن، وحالاتُه السابقةُ في `fabric_records`.
 *
 * الأعمدةُ مجمَّدةٌ هنا كما كانت يومَ كُتبت: الهجرةُ لا تقرأ التعريفَ الحيّ، و`EveryDatasetHasItsTableTest` يمسك
 * الجدولَ إلى `App\Support\Fabric\Datasets\Datasets` حقلاً حقلاً. حقلٌ جديدٌ = سطرٌ في التعريف وهجرةٌ تضيفه.
 *
 * الأصل: premier-dash bcbd06372 backend/database/migrations/2027_08_02_091000 إلى 096000، و2027_08_08_090000،
 * و2027_08_10_091000 إلى 095000، و2027_08_15_091000
 */
return new class extends Migration
{
    /** `الحقل:نوعُه`، و`!` لما لا بدّ منه */
    private const SETS = [
        'orders' => 'number:text placed_at:moment! state:word! said_state:code payment_state:word pay_way:word currency:currency! goods:money reduction:money '
            . 'shipping:money other_charges:money tax:money total:money! is_tax_inside:flag coupon:code channel:code country:country city:text customer:person '
            . 'is_first_order:flag came_source:code came_medium:code came_campaign:text is_test:flag confirmed_at:moment shipped_at:moment delivered_at:moment '
            . 'cancelled_at:moment cancel_reason:text refs:json',
        'returns' => 'order_key:key! kind:word! stage:word! reason:text currency:currency amount:money shipping_back:money fee:money is_restocked:flag made_at:moment! '
            . 'closed_at:moment',
        'listings' => 'product_key:key! variant_key:key sku:text barcode:code name:text brand:text category:text state:word! price:money was_price:money currency:currency '
            . 'is_tax_inside:flag stock:quantity weight_grams:integer has_picture:flag has_words:flag place:code',
        'promotions' => 'code:code name:text kind:word! value:decimal currency:currency starts_at:moment ends_at:moment least_spend:money used:integer limit:integer state:word '
            . 'is_platform_paid:flag',
        'charges' => 'state:word! said_state:code way:word scheme:code amount:money! captured:money refunded:money currency:currency! fee:money fee_tax:money net:money '
            . 'failure:code order_key:key order_number:text invoice_number:text customer:person made_at:moment! captured_at:moment expected_on:day payout_key:key '
            . 'paid_currency:currency paid_amount:money rate:rate is_test:flag',
        'refunds' => 'charge_key:key order_key:key amount:money! currency:currency! state:word! reason:text fee_back:money made_at:moment!',
        'disputes' => 'charge_key:key order_key:key amount:money! currency:currency! fee:money reason:text state:word! opened_at:moment! answer_by:moment closed_at:moment '
            . 'recovered:money',
        'payouts' => 'state:word! said_state:code made_on:day! expected_on:day arrived_on:day amount:money! currency:currency! gross:money fees:money refunds:money '
            . 'held_back:money released:money other:money covers_from:day covers_to:day reference:text account_hint:code',
        'balances' => 'at:moment! kind:word! amount:money! currency:currency!',
        'movements' => 'state:word! booked_on:day! value_on:day amount:money! currency:currency! kind:word! reference:text about:private other_side:person '
            . 'other_side_kind:word original_amount:money original_currency:currency rate:rate fee:money balance_after:money reverses_key:key',
        'ledger_balances' => 'on_day:day! account_code:key! account_name:text account_kind:word debit:money credit:money currency:currency!',
        'ledger_entries' => 'on_day:day! number:key about:private state:word! currency:currency',
        'parcels' => 'order_key:key order_number:text carrier:code service:code direction:word! state:word! said_state:code made_at:moment! picked_at:moment promised_on:day '
            . 'first_try_at:moment delivered_at:moment closed_at:moment tries:integer failure:text from_country:country from_city:text country:country city:text '
            . 'zone:code weight_grams:integer charged_grams:integer pieces:integer price:money currency:currency price_parts:json cod_amount:money '
            . 'cod_currency:currency cod_collected_at:moment cod_payout_key:key return_of:key',
        'stock' => 'on_day:day! place_key:key! place_name:text place_kind:word product_key:key sku:text barcode:code lot:text expires_on:day unit:code on_hand:quantity '
            . 'free:quantity reserved:quantity damaged:quantity coming:quantity unit_value:money currency:currency',
        'supplies' => 'number:text supplier_key:key supplier_name:text state:word! ordered_on:day! promised_on:day received_on:day currency:currency total:money '
            . 'terms_days:integer',
        'freights' => 'mode:word! carrier:text origin:text destination:text incoterm:code state:word! booked_on:day! expected_out:day left_on:day expected_in:day '
            . 'arrived_on:day cleared_on:day received_on:day weight_kg:quantity volume_m3:quantity declaration:code',
        'defects' => 'on_day:day! sku:text lot:text supplier_key:key kind:word! stage:word! quantity:quantity! amount:money currency:currency claim_state:word',
        'campaigns' => 'level:word! parent_key:key campaign_key:key name:text state:word! said_state:code purpose:code kind:word starts_on:day ends_on:day budget_day:money '
            . 'budget_all:money currency:currency bidding:code learning:word creative_key:key countries:json audience:word',
        'creatives' => 'campaign_key:key ad_key:key format:word! language:code seconds:integer headline:text landing_path:text',
        'ad_days' => 'on_day:day! campaign_key:key! set_key:key ad_key:key country:country placement:code device:code currency:currency! spend:money shown:integer '
            . 'clicks:integer link_clicks:integer reached:integer views:integer is_final:flag',
        'web_days' => 'on_day:day! source:code medium:code campaign:text channel:code country:country device:code visits:integer people:integer new_people:integer '
            . 'product_views:integer carts:integer checkouts:integer purchases:integer value:money currency:currency is_sampled:flag',
        'search_days' => 'on_day:day! page:text query:text country:country device:code shown:integer clicks:integer position:decimal',
        'subscriptions' => 'customer:person plan_key:key state:word! said_state:code started_at:moment! trial_ends_at:moment from_at:moment to_at:moment ends_at:moment '
            . 'ended_at:moment end_reason:text seats:integer price:money currency:currency every:word every_count:integer reduction:money reduction_ends_at:moment '
            . 'is_tax_inside:flag project_key:key',
        'plans' => 'name:text! project_key:key price:money currency:currency every:word every_count:integer state:word limits:json',
        'bills' => 'subscription_key:key customer:person number:text state:word! issued_at:moment! due_on:day paid_at:moment total:money! tax:money paid:money '
            . 'currency:currency! from_day:day to_day:day credit:money',
        'cost_lines' => 'on_day:day! to_day:day service:text! project_key:key resource_key:key category:word! region:code used:decimal unit:code amount:money! '
            . 'currency:currency! tags:json kind:word! is_estimate:flag bill:text',
        'usage_days' => 'on_day:day! measure:code! value:decimal! unit:code limit:decimal project_key:key resource_key:key plan_key:key model:code platform:code '
            . 'country:country',
        'service_checks' => 'on_day:day! service_key:key! name:text project_key:key watched_seconds:integer up_seconds:integer down_seconds:integer checks:integer failed:integer '
            . 'p50_ms:integer p95_ms:integer errors:integer calls:integer',
        'incidents' => 'service_key:key project_key:key kind:word! severity:word! state:word! opened_at:moment! closed_at:moment count:integer code:code',
        'resources' => 'kind:word! name:text! project_key:key region:code state:word cpu:decimal memory_mb:integer disk_gb:integer seats:integer seats_used:integer '
            . 'price_month:money currency:currency made_at:moment renews_on:day ends_on:day tags:json',
        'work_items' => 'project_key:key! kind:word! number:text title:text parent_key:key state:word! labels:json made_at:moment! due_on:day merged_at:moment closed_at:moment '
            . 'count:integer version:text is_prerelease:flag',
        'case_events' => 'process:code! case_key:key! activity:code! at:moment! zone:text team:code cost:money currency:currency outcome:code is_end:flag',
    ];

    private const PARTS = [
        'order_lines' => 'product_key:key variant_key:key sku:text barcode:code name:text quantity:quantity! unit_price:money reduction:money tax:money total:money cost:money '
            . 'returned_quantity:quantity is_gift:flag category:text',
        'return_lines' => 'line_key:key sku:text quantity:quantity amount:money condition:word',
        'payout_items' => 'kind:word! for_kind:word for_key:key order_number:text amount:money! fee:money net:money currency:currency! on_day:day',
        'ledger_lines' => 'account_code:key! account_name:text account_kind:word debit:money credit:money currency:currency',
        'parcel_events' => 'at:moment! state:word code:code country:country city:text',
        'supply_lines' => 'sku:text name:text quantity:quantity! received:quantity refused:quantity unit_price:money total:money',
        'freight_lines' => 'supply_key:key purchase_number:text sku:text quantity:quantity! received:quantity unit_price:money currency:currency weight_kg:quantity '
            . 'volume_m3:quantity',
        'freight_costs' => 'kind:word! amount:money! currency:currency! is_recoverable:flag is_in_stock_value:flag by:word',
        'ad_claims' => 'action:word! window:code model:code number:decimal value:money currency:currency is_counted:flag',
    ];

    /** ما يُبحث به داخل الشركة */
    private const FOUND_BY = [
        'orders' => ['number', 'customer', 'country'], 'returns' => ['order_key'], 'listings' => ['product_key', 'sku', 'barcode'],
        'charges' => ['order_key', 'order_number', 'invoice_number', 'customer', 'payout_key'], 'refunds' => ['charge_key', 'order_key'], 'disputes' => ['charge_key', 'order_key'],
        'payouts' => ['reference'], 'movements' => ['reference', 'other_side'], 'ledger_balances' => ['account_code'],
        'parcels' => ['key', 'order_key', 'order_number', 'cod_payout_key'], 'stock' => ['product_key', 'sku', 'barcode'], 'supplies' => ['number'], 'defects' => ['sku'],
        'campaigns' => ['campaign_key'], 'creatives' => ['campaign_key'], 'ad_days' => ['campaign_key'],
        'subscriptions' => ['customer', 'project_key'], 'plans' => ['project_key'], 'bills' => ['subscription_key', 'customer', 'number'],
        'cost_lines' => ['project_key'], 'usage_days' => ['project_key'], 'service_checks' => ['service_key', 'project_key'], 'incidents' => ['service_key', 'project_key'],
        'resources' => ['project_key'], 'work_items' => ['project_key', 'number'], 'case_events' => ['case_key'],
        'order_lines' => ['product_key', 'sku', 'barcode'], 'return_lines' => ['sku'], 'payout_items' => ['for_key', 'order_number'], 'ledger_lines' => ['account_code'],
        'supply_lines' => ['sku'], 'freight_lines' => ['supply_key', 'purchase_number', 'sku'], 'ad_claims' => ['number'],
    ];

    public function up(): void
    {
        foreach (self::SETS as $name => $told) if (! Schema::hasTable("fabric_{$name}")) Schema::create("fabric_{$name}", function (Blueprint $t) use ($name, $told) {
            $t->id();
            $t->uuid('company_id');                         // شركةُ المصدر لحظةَ دخولها، ولا تتغيّر
            $t->uuid('connect_source_id');
            $this->exact($t->string('key', 191));           // رقمُه عند المصدر
            $t->unsignedInteger('revision');
            $t->unsignedBigInteger('fabric_record_id');     // الحالةُ القائمة
            $t->dateTime('seen_at', 6);
            $t->dateTime('taken_at', 6);
            $t->dateTime('gone_at', 6)->nullable();
            if (! str_contains(" {$told}", ' on_day:')) $t->date('on_day');
            $this->fields($t, $told);
            $t->unique(['connect_source_id', 'key'], "fabric_{$name}_once");
            $t->index(['company_id', 'on_day']);
            $t->index(['connect_source_id', 'on_day']);
            // حركةٌ تعكس أخرى تُوجد برقمها داخل حسابها
            if ($name === 'movements') $t->index(['connect_source_id', 'reverses_key'], 'fabric_movements_reverses');
            $this->foundBy($t, $name);
        });

        foreach (self::PARTS as $name => $told) if (! Schema::hasTable("fabric_{$name}")) Schema::create("fabric_{$name}", function (Blueprint $t) use ($name, $told) {
            $t->id();
            $t->uuid('company_id');
            $t->uuid('connect_source_id');
            $t->unsignedBigInteger('parent_id');
            $this->exact($t->string('key', 191));
            $this->fields($t, $told);
            $t->unique(['parent_id', 'key'], "fabric_{$name}_once");
            $t->index('connect_source_id');
            $this->foundBy($t, $name);
        });
    }

    public function down(): void
    {
        foreach ([...array_keys(self::PARTS), ...array_keys(self::SETS)] as $name) Schema::dropIfExists("fabric_{$name}");
    }

    private function fields(Blueprint $t, string $told): void
    {
        foreach (explode(' ', $told) as $one) {
            [$name, $type] = explode(':', rtrim($one, '!'));
            $column = match ($type) {
                'text' => $t->string($name, 500),
                'code' => $t->string($name, 120),
                'key' => $this->exact($t->string($name, 191)),
                'country' => $t->char($name, 2),
                'currency' => $t->char($name, 3),
                'money' => $t->decimal($name, 20, 6),
                'rate' => $t->decimal($name, 24, 12),
                'quantity' => $t->decimal($name, 18, 4),
                'decimal' => $t->decimal($name, 24, 8),
                'integer' => $t->bigInteger($name),
                'flag' => $t->boolean($name),
                'moment' => $t->dateTime($name, 6),
                'day' => $t->date($name),
                'word' => $t->string($name, 24),
                'person' => $t->string($name, 72),
                'private' => $t->text($name),
                'json' => $t->json($name),
                default => throw new InvalidArgumentException("نوعُ عمودٍ غيرُ معروف: {$type}"),
            };
            $column->nullable(! str_ends_with($one, '!'));
        }
    }

    private function foundBy(Blueprint $t, string $name): void
    {
        foreach (self::FOUND_BY[$name] ?? [] as $field) $t->index(['company_id', $field], "fabric_{$name}_{$field}");
    }

    private function exact(ColumnDefinition $column): ColumnDefinition
    {
        return in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true) ? $column->collation('utf8mb4_bin') : $column;
    }
};
