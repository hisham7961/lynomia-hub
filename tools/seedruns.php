<?php // بياناتُ تشغيلٍ لقاعدة العرض المحلية وحدها
$f=App\Models\Flow::where('enabled',true)->get();
foreach($f as $i=>$x){ $n=[0,3,9,20][$i%4]; for($k=0;$k<$n;$k++){ $st=($i%5==1&&$k%6==2)?'failed':'ok'; $r=App\Models\FlowRun::create(['flow_id'=>$x->id,'module'=>$x->module,'record_id'=>'demo','event'=>$x->event,'status'=>$st,'steps'=>array_map(fn($a)=>['type'=>$a['type'],'ok'=>$st=='ok']+($st=='ok'?[]:['error'=>'Connection timed out: api.telegram.org']),$x->actions),'ms'=>rand(12,400)]); $r->created_at=now()->subHours(($n-$k)*17); $r->save(); } if($n) $x->forceFill(['runs'=>$n,'last_run_at'=>now()->subHours($i)])->saveQuietly(); }
echo App\Models\FlowRun::count();
