<?php $d=new PDO('sqlite:/tmp/w/demo.sqlite');echo $d->query("select id from users where email='owner@lynomia.com'")->fetchColumn(),"\n";
foreach($d->query("pragma table_info(alert_instances)") as $r)echo $r['name'],$r['notnull']?'* ':' ',$r['type'],';';
