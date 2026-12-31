$g=fn($t,$c='id')=>\Schema::hasTable($t)?\DB::table($t)->orderByDesc($c)->value('id'):null;
$f=fn($s)=>strtok($s,"\n");
foreach(['emp'=>['users'],'conv'=>['conversations'],'err'=>['error_events'],'boards'=>['boards'],'crm'=>['whiteboards'],'esdoc'=>['sign_requests'],'cust'=>['custody_assets','assets','custody'],'ov'=>['oversight_reports'],'aud'=>['audits']] as $k=>$ts) foreach($ts as $t) if($v=$g($t)) echo "$k=$v\n";
echo 'ip=',\DB::table('user_ips')->value('ip'),"\n"; echo 'rid=',\DB::table('audits')->whereNotNull('request_id')->value('request_id'),"\n";
echo 'staff=',\DB::table('users')->whereNotNull('role_id')->orderBy('created_at')->value('id'),"\n";echo 'inv=',\DB::table('users')->where('email','owner@lynomia.com')->value('id'),"\n";
echo 'pp=',$g('purchases'),"\n",'q=',$g('quotes'),"\n",'prod=',$g('products'),"\n",'vis=',\Schema::hasTable('visits')?$g('visits'):'',"\n";
