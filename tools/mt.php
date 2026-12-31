<?php
$f='/tmp/w/mt.tmp'; file_put_contents($f,'x'); $ok=touch($f, time()-7200); clearstatcache(); echo date('c',time()),' ',date('c',filemtime($f)),' diff=',time()-filemtime($f),"\n"; touch($f); clearstatcache(); echo 'now diff=',time()-filemtime($f),"\n"; unlink($f);
