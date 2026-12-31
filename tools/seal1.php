<?php
require '/tmp/w/t/figures/vendor/autoload.php';
$app = require '/tmp/w/t/figures/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
use App\Support\Documents\Sealing\{SealedFile,SealedStream,SealBroken};
$d = sys_get_temp_dir().'/sealtry'; @mkdir($d);
foreach ([0,1,10,SealedFile::PART-1,SealedFile::PART,SealedFile::PART+1,3*SealedFile::PART+77] as $n) {
  $c = $n ? random_bytes($n) : '';
  $f = fopen("$d/a",'wb'); $r = SealedFile::seal(str_split($c, 8191) , $f); fclose($f);
  $s = new SealedFile("$d/a");
  $ok = implode('', iterator_to_array($s->content(), false)) === $c && $s->length === $n && $r['bytes']===$n && $r['sha256']===hash('sha256',$c);
  $u = SealedStream::of("$d/a"); clearstatcache();
  $ok2 = file_get_contents($u) === $c && filesize($u) === $n && is_file($u) && is_readable($u) && hash_file('sha256',$u)===hash('sha256',$c);
  $h = fopen($u,'r'); fseek($h, (int)($n/2)); $ok3 = stream_get_contents($h) === substr($c,(int)($n/2)); fseek($h,-min(5,$n),SEEK_END); $ok3 = $ok3 && stream_get_contents($h) === ($n? substr($c,-min(5,$n)):''); fclose($h);
  printf("%d: %s %s %s disk=%d mtime=%s\n",$n,$ok?'ok':'BAD',$ok2?'ok':'BAD',$ok3?'ok':'BAD', filesize("$d/a"), filemtime($u)===filemtime("$d/a")?'same':'diff');
}
// العبث
$c = random_bytes(3*SealedFile::PART+77); $f=fopen("$d/a",'wb'); SealedFile::seal([$c],$f); fclose($f); $raw=file_get_contents("$d/a");
$try=function($name,$bytes) use($d,$c){ file_put_contents("$d/b",$bytes); try { $x=implode('',iterator_to_array((new SealedFile("$d/b"))->content(),false)); echo "$name: ".($x===$c?'opened same':'OPENED DIFFERENT!')."\n"; } catch (SealBroken $e){ echo "$name: broken — {$e->getMessage()}\n"; } };
$P=SealedFile::PART+16; $H=40;
$try('as is',$raw); $try('cut inside',substr($raw,0,-30)); $try('cut at part',substr($raw,0,$H+3*$P)); $try('cut at 2',substr($raw,0,$H+2*$P)); $try('swapped',substr($raw,0,$H).substr($raw,$H+$P,$P).substr($raw,$H,$P).substr($raw,$H+2*$P));
$try('dropped mid',substr($raw,0,$H+$P).substr($raw,$H+2*$P)); $try('repeated',substr($raw,0,$H+$P).substr($raw,$H,$P).substr($raw,$H+$P)); $try('flip',substr_replace($raw,chr(ord($raw[5000])^1),5000,1)); $try('salt',substr_replace($raw,chr(ord($raw[20])^1),20,1)); $try('appended',$raw.'x'); $try('head only',substr($raw,0,40)); $try('empty',''); $try('head+5',substr($raw,0,45));
$u=SealedStream::of("$d/b"); file_put_contents("$d/b",substr_replace($raw,chr(ord($raw[$H+$P+9])^1),$H+$P+9,1));
try { $h=fopen($u,'r'); $n=0; while(!feof($h)) $n+=strlen(fread($h,8192)); echo "read to end $n\n"; } catch (\Throwable $e) { echo get_class($e),' after ',$n,"\n"; }
try { var_dump(@file_get_contents($u)===false); } catch (\Throwable $e) { echo 'fgc throws ',get_class($e),"\n"; }
var_dump(is_file(SealedStream::of("$d/none")), @fopen(SealedStream::of("$d/a"),'w'));
file_put_contents("$d/p.pdf","%PDF-1.4\n".str_repeat('x',300000)); $f=fopen("$d/a",'wb'); SealedFile::seal([file_get_contents("$d/p.pdf")],$f); fclose($f); var_dump(mime_content_type(SealedStream::of("$d/a")), SealedFile::is("$d/a"), SealedFile::is("$d/p.pdf"));
$t=microtime(true); $c=random_bytes(50<<20); $f=fopen("$d/a",'wb'); $t=microtime(true); SealedFile::seal(str_split($c,1<<20),$f); fclose($f); printf("seal 50MB %.3fs\n",microtime(true)-$t); $t=microtime(true); $h=fopen(SealedStream::of("$d/a"),'r'); $o=fopen('/dev/null','w'); stream_copy_to_stream($h,$o); printf("read 50MB %.3fs peak %dMB\n",microtime(true)-$t,memory_get_peak_usage()>>20);
array_map('unlink',glob("$d/*")); rmdir($d);
