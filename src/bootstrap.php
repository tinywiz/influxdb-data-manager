<?php
declare(strict_types=1);
date_default_timezone_set(getenv('APP_TIMEZONE') ?: 'Europe/Stockholm');
define('STORAGE', dirname(__DIR__) . '/storage');
if (!is_dir(STORAGE)) mkdir(STORAGE, 0770, true);
$configFile = STORAGE . '/config.json';
$GLOBALS['appConfig'] = file_exists($configFile) ? (json_decode((string)file_get_contents($configFile), true) ?: []) : [];
function app_config(): array {
    $c = $GLOBALS['appConfig'];
    foreach (['INFLUX_URL'=>'url','INFLUX_ORG'=>'org','INFLUX_TOKEN'=>'token'] as $env=>$key) {
        $v = getenv($env); if ($v !== false && $v !== '') $c[$key] = $v;
    }
    return $c;
}
function json_out(array $data, int $status=200): never {
    http_response_code($status); header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE|JSON_INVALID_UTF8_SUBSTITUTE); exit;
}
function body_json(): array {
    $v=json_decode((string)file_get_contents('php://input'),true);
    return is_array($v)?$v:[];
}
function ns_rfc3339(int $ns): string {
    $seconds = intdiv($ns, 1000000000);
    $nanos = $ns % 1000000000;
    if ($nanos < 0) { $nanos += 1000000000; $seconds--; }
    return gmdate('Y-m-d\\TH:i:s', $seconds) . '.' . str_pad((string)$nanos, 9, '0', STR_PAD_LEFT) . 'Z';
}
function influx(string $method,string $path,?string $payload=null,array $query=[]): array {
    $c=app_config(); $base=rtrim((string)($c['url']??''),'/');
    $token=(string)($c['token']??'');
    if ($base==='' || $token==='') throw new RuntimeException('InfluxDB URL eller API-token saknas. Öppna Inställningar.');
    $url=$base.$path.($query?'?'.http_build_query($query):'');
    $ch=curl_init($url);
    $headers=['Authorization: Token '.$token,'Accept: application/json'];
    if ($payload!==null) $headers[]='Content-Type: '.($path==='/api/v2/write'?'text/plain; charset=utf-8':($path==='/api/v2/query'?'application/vnd.flux':'application/json'));
    curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_CUSTOMREQUEST=>$method,CURLOPT_HTTPHEADER=>$headers,CURLOPT_TIMEOUT=>45,CURLOPT_POSTFIELDS=>$payload]);
    $body=curl_exec($ch); $err=curl_error($ch); $status=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE); curl_close($ch);
    if ($body===false) throw new RuntimeException('Nätverksfel mot InfluxDB: '.$err);
    if ($status<200 || $status>=300) throw new RuntimeException("InfluxDB svarade HTTP $status: ".substr((string)$body,0,1200));
    return ['status'=>$status,'body'=>(string)$body];
}
function flux_quote(string $s): string { return '"' . str_replace(["\\",'"'],["\\\\",'\\"'],$s) . '"'; }
function lp_escape(string $s,bool $tag=false): string {
    $s=str_replace('\\','\\\\',$s);
    return str_replace($tag? [',',' ','=']: [',',' '],$tag? ['\\,','\\ ','\\=']: ['\\,','\\ '],$s);
}
function lp_field(string $key,mixed $value,string $type): string {
    $k=lp_escape($key);
    return match($type) {
        'float' => $k.'='.((is_numeric($value) && is_finite((float)$value))?(string)(float)$value:throw new InvalidArgumentException('Ogiltigt float-värde')),
        'int' => $k.'='.(filter_var($value,FILTER_VALIDATE_INT)!==false?(string)$value.'i':throw new InvalidArgumentException('Ogiltigt integer-värde')),
        'uint' => $k.'='.(preg_match('/^\\d+$/',(string)$value)?(string)$value.'u':throw new InvalidArgumentException('Ogiltigt unsigned integer-värde')),
        'bool' => $k.'='.(in_array(strtolower((string)$value),['true','false','1','0'],true)?(in_array(strtolower((string)$value),['true','1'],true)?'true':'false'):throw new InvalidArgumentException('Boolean måste vara true/false')),
        'string' => $k.'="'.str_replace(['\\','"'],['\\\\','\\"'],(string)$value).'"',
        default => throw new InvalidArgumentException('Okänd datatyp')
    };
}
function write_point(string $bucket,string $measurement,array $tags,string $field,mixed $value,string $type,int $timestampNs): void {
    $tagPart='';
    ksort($tags);
    foreach($tags as $k=>$v) $tagPart.=','.lp_escape((string)$k,true).'='.lp_escape((string)$v,true);
    $line=lp_escape($measurement).$tagPart.' '.lp_field($field,$value,$type).' '.$timestampNs;
    $c=app_config();
    influx('POST','/api/v2/write',$line,['org'=>$c['org']??'','bucket'=>$bucket,'precision'=>'ns']);
}
function parse_annotated_csv(string $csv): array {
    $lines=preg_split('/\\r\\n|\\n|\\r/',trim($csv)); $headers=null; $out=[];
    foreach($lines as $line) {
        if ($line==='' || str_starts_with($line,'#')) continue;
        $row=str_getcsv($line);
        if ($headers===null) { $headers=$row; continue; }
        if (count($row)!==count($headers)) continue;
        $r=array_combine($headers,$row);
        if (isset($r['_time']) && isset($r['_value'])) $out[]=$r;
    }
    return $out;
}
