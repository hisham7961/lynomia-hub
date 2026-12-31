<?php
require $argv[1].'/vendor/autoload.php';
$app = require $argv[1].'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$raw=(new ReflectionClassConstant(App\Console\Commands\HubBackup::class,'RAW_TABLES'))->getValue();
$std=['id','version','archived','created_at','updated_at','created_by','deleted_at','custom'];
foreach (hub_modules() as $k=>$d) { if ($k==='users') continue;
  $cols=Illuminate\Support\Facades\Schema::getColumnListing($d['table']);
  $known=array_merge($std, collect($d['fields'])->pluck('col')->all(), array_keys(method_exists(App\Console\Commands\HubBackup::class,'unlisted')?App\Console\Commands\HubBackup::unlisted($k,$d['table']):[]));
  $lost=array_values(array_diff($cols,$known));
  if ($lost && !in_array($d['table'],$raw,true)) echo $k,' (',$d['table'],'): ',implode(', ',$lost),"\n"; }
echo "\nusers lost: "; $u=['id','name','email','phone','job_title','role_id','status','notify_prefs','password','password_changed_at','must_change_password','totp_enabled','totp_secret_cipher','recovery_codes','locked_until','companies','company_id','clients','account_type','allowed_ips','expires_at','created_at','updated_at','deleted_at'];
echo implode(', ',array_diff(Illuminate\Support\Facades\Schema::getColumnListing('users'),$u)),"\n";
echo "roles: ",implode(', ',Illuminate\Support\Facades\Schema::getColumnListing('roles')),"\n";
