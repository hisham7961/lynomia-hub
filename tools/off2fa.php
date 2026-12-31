<?php require '/tmp/w/t/platform5/vendor/autoload.php'; $app=require '/tmp/w/t/platform5/bootstrap/app.php'; $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
DB::table('users')->where('email','owner@lynomia.com')->update(['totp_enabled'=>false,'recovery_codes'=>null,'totp_secret_cipher'=>null]); Cache::flush(); echo "off\n";
