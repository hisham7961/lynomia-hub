<?php
// أعطالُ تطبيقٍ مصنوعة على قاعدة العرض: من باب الخادم نفسه
chdir('/tmp/w/t/small9'); require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
use App\Support\Ops\{AppFault, ErrorLog};
use App\Models\{User, ErrorEvent};
auth()->login(User::where('email', 'owner@lynomia.com')->first());
$far = function (array $in) { $f = AppFault::from($in); ErrorLog::capture('app', $f['message'], $f['file'], $f['line'], $f['trace'], ['far' => ['screen' => $f['screen'], 'release' => $f['release'], 'device' => $f['device']]]); };
$trace = ["#0      _InvoiceState.build (package:lynomia_hub_app/features/finance/invoice_screen.dart:214:37)", "#1      StatefulElement.build (package:flutter/src/widgets/framework.dart:5743:27)", "#2      ComponentElement.performRebuild (package:flutter/src/widgets/framework.dart:5631:15)"];
for ($i = 0; $i < 4; $i++) $far(['kind' => '_TypeError', 'message' => "type 'Null' is not a subtype of type 'String'", 'trace' => $trace, 'screen' => '/fin/9d3f1c2e-1111-4222-8333-444455556666', 'release' => $i < 3 ? '1.5.0' : '1.5.1', 'platform' => $i % 2 ? 'ios' : 'android', 'os' => $i % 2 ? '18.1' : '15']);
$far(['kind' => 'FormatException', 'message' => 'شركة النور: مبلغ 1500', 'trace' => ["#0      Amount.parse (package:lynomia_hub_app/core/money/amount.dart:41:7)"], 'screen' => '/clients', 'release' => '1.5.0', 'platform' => 'ios', 'os' => '18.1']);
foreach (ErrorEvent::where('kind', 'app')->orderBy('id')->get() as $e) echo $e->id, ' ', $e->message, ' ', $e->route, ' ', $e->release, "\n";
