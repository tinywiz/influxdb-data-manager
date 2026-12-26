<?php
declare(strict_types=1);
require __DIR__ . '/../src/bootstrap.php';
header('Cache-Control: no-store');
try {
$action=$_GET['action']??'';
if ($action==='settings' && $_SERVER['REQUEST_METHOD']==='GET') {
 $c=app_config(); json_out(['url'=>$c['url']??'','org'=>$c['org']??'','configured'=>!empty($c['token'])]);
}
if ($action==='settings' && $_SERVER['REQUEST_METHOD']==='POST') {
 $b=body_json(); $url=rtrim(trim((string)($b['url']??'')),'/');
 if (!filter_var($url,FILTER_VALIDATE_URL) || !in_array(parse_url($url,PHP_URL_SCHEME),['http','https'],true)) throw new InvalidArgumentException('Ogiltig URL.');
 $org=trim((string)($b['org']??'')); $token=trim((string)($b['token']??''));
 if ($org==='' || $token==='') throw new InvalidArgumentException('Organization och token krävs.');
 $f=STORAGE.'/config.json'; file_put_contents($f,json_encode(['url'=>$url,'org'=>$org,'token'=>$token],JSON_PRETTY_PRINT),LOCK_EX); @chmod($f,0600);
 $GLOBALS['appConfig']=['url'=>$url,'org'=>$org,'token'=>$token];
 $h=influx('GET','/health'); json_out(['ok'=>true,'health'=>$h['body']]);
}
if ($action==='health') { $r=influx('GET','/health'); json_out(['ok'=>true,'body'=>$r['body']]); }
if ($action==='buckets') {
 $r=influx('GET','/api/v2/buckets',null,['org'=>app_config()['org']??'','limit'=>1000]);
 $j=json_decode($r['body'],true)?:[]; json_out(['buckets'=>$j['buckets']??[]]);
}
if ($action==='measurements' || $action==='fields') {
 $b=(string)($_GET['bucket']??''); if($b==='') throw new InvalidArgumentException('Bucket saknas.');
 $fn=$action==='measurements'?'schema.measurements':'schema.fieldKeys';
 $q='import "influxdata/influxdb/schema" '.$fn.'(bucket: '.flux_quote($b).', start: -30d)';
 $c=app_config(); $r=influx('POST','/api/v2/query',$q,['org'=>$c['org']??'']);
 json_out(['items'=>parse_annotated_csv($r['body'])]);
}
if ($action==='data') {
 $b=(string)($_GET['bucket']??''); $m=(string)($_GET['measurement']??'');
 $start=(string)($_GET['start']??'-24h'); $stop=(string)($_GET['stop']??'now()');
 $limit=max(1,min(5000,(int)($_GET['limit']??500))); $field=(string)($_GET['field']??'');
 if($b===''||$m==='') throw new InvalidArgumentException('Bucket och measurement krävs.');
 $rangeStart=$start==='-24h'?' -24h':$start; $rangeStop=$stop==='now()'?' now()':$stop;
 $q='from(bucket: '.flux_quote($b).') |> range(start: '.$rangeStart.', stop: '.$rangeStop.') |> filter(fn: (r) => r._measurement == '.flux_quote($m).')';
 if($field!=='') $q.=' |> filter(fn: (r) => r._field == '.flux_quote($field).')';
 $q.=' |> sort(columns: ["_time"], desc: true) |> limit(n: '.$limit.')';
 $c=app_config(); $r=influx('POST','/api/v2/query',$q,['org'=>$c['org']??'']);
 json_out(['rows'=>parse_annotated_csv($r['body']),'query'=>$q]);
}
if ($action==='write' && $_SERVER['REQUEST_METHOD']==='POST') {
 $b=body_json(); $bucket=(string)($b['bucket']??''); $m=(string)($b['measurement']??''); $tags=$b['tags']??[];
 if(!is_array($tags)) throw new InvalidArgumentException('Tags måste vara JSON-objekt.');
 $time=(string)($b['time']??''); $ns=(int)$time;
 if($bucket===''||$m===''||$time===''||$ns<=0) throw new InvalidArgumentException('Bucket, measurement och giltig timestamp krävs.');
 write_point($bucket,$m,$tags,(string)$b['field'],$b['value']??'',(string)$b['type'],$ns);
 json_out(['ok'=>true,'message'=>'Datapunkten skrevs.']);
}
if ($action==='delete' && $_SERVER['REQUEST_METHOD']==='POST') {
 $b=body_json(); $bucket=(string)($b['bucket']??''); $m=(string)($b['measurement']??''); $tags=$b['tags']??[]; $ns=(int)($b['time']??0);
 if($bucket===''||$m===''||$ns<=0||!is_array($tags)) throw new InvalidArgumentException('Ogiltiga parametrar.');
 $pred='_measurement='.json_encode($m,JSON_UNESCAPED_UNICODE);
 foreach($tags as $k=>$v) $pred.=' AND '.(string)$k.'='.json_encode((string)$v,JSON_UNESCAPED_UNICODE);
 $c=app_config();
 influx('POST','/api/v2/delete',json_encode(['start'=>ns_rfc3339($ns),'stop'=>ns_rfc3339($ns+1),'predicate'=>$pred]),['org'=>$c['org']??'','bucket'=>$bucket]);
 json_out(['ok'=>true,'message'=>'Delete-anrop skickat. Alla fields på matchande punkt påverkas.']);
}
json_out(['error'=>'Okänd åtgärd.'],404);
} catch(Throwable $e) { json_out(['error'=>$e->getMessage()],400); }
