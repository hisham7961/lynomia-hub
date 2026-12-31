cd /home/user/lynomia-hub
php artisan hub:openapi --out=docs/openapi.json | tail -1
php artisan hub:mobile-handoff --write | tail -1
php artisan tinker --execute='file_put_contents(base_path("docs/mobile-readiness/mobile-capabilities.json"), json_encode(App\Support\Mobile\MobileOpenApi::capabilities(), JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)."\n");'
php artisan hub:structure-snapshot --write | tail -2
