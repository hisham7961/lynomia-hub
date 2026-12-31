<?php
use Illuminate\Support\Facades\DB; use Illuminate\Support\Str; use App\Support\Platform\CompanyFeatures;
$o=App\Models\User::where('email','owner@lynomia.com')->first(); $c=App\Models\Company::find('7d71f76e-9a7f-4449-8e11-2e7c573f9261');
foreach (['sources.odoo_mirror','sales.decline_watch'] as $f) CompanyFeatures::set($o,$f,$c->id,true,'عرض تجريبي');
$k=App\Models\OdooConnection::create(['name'=>'حساب تجريبي','url'=>'https://odoo.example.test','db'=>'x','username'=>'r@example.test']);
$s=App\Models\Mirror\OdooCompany::create(['connection_id'=>$k->id,'odoo_id'=>1,'name'=>'شركة الأفق','currency_code'=>'KWD','company_id'=>$c->id]);
foreach (['orders','order_lines','invoices','invoice_lines'] as $e) DB::table('odoo_sync_cursors')->insert(['id'=>(string)Str::uuid(),'connection_id'=>$k->id,'entity'=>$e,'complete_through_utc'=>now()->utc()->toDateTimeString(),'first_completed_at'=>now(),'updated_at'=>now(),'created_at'=>now()]);
$names=[11=>'كريم حماية الشمس ٥٠ مل',12=>'شامبو للشعر الجاف',13=>'فيتامين د ١٠٠٠ وحدة',14=>'معقّم يدين ٥٠٠ مل',15=>'مرطّب شفاه'];
foreach ($names as $i=>$n) DB::table('odoo_products')->insert(['id'=>(string)Str::uuid(),'connection_id'=>$k->id,'odoo_id'=>$i,'name'=>$n]);
mt_srand(7); $q=5000;
for ($d=100;$d>=1;$d--) { $day=now()->subDays($d)->toDateString(); $late=$d<=28;
  $wd=now()->subDays($d)->dayOfWeek; if ($wd===5) continue; for ($j=0;$j<($wd===4?6:3);$j++) { $id=(string)Str::uuid(); $n=$q++; $web=$j%2===0;
    DB::table('odoo_sales_orders')->insert(['id'=>$id,'connection_id'=>$k->id,'odoo_company_id'=>$s->id,'odoo_id'=>$n,'name'=>"SO$n",'state'=>'sale','order_day'=>$day,'currency_code'=>'KWD','partner_odoo_id'=>7,'website_odoo_id'=>$web?1:null,'website_name'=>$web?'المتجر الإلكتروني':null,'team_name'=>$web?null:'فريق المبيعات']);
    foreach ($names as $i=>$x) { if ($late && $i===12) continue; $amt=($late && $i===11? mt_rand(4,9) : mt_rand(12,24)).'.'.mt_rand(100,999);
      DB::table('odoo_sales_order_lines')->insert(['id'=>(string)Str::uuid(),'connection_id'=>$k->id,'odoo_company_id'=>$s->id,'odoo_id'=>$q++,'order_id'=>$id,'order_odoo_id'=>$n,'product_odoo_id'=>$i,'price_subtotal'=>$amt,'currency_code'=>'KWD']); } } }
echo $c->id;
