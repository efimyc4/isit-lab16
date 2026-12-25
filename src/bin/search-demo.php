<?php
define('BASE_PATH',dirname(__DIR__));define('APP_PATH',BASE_PATH.'/app');
require APP_PATH.'/autoload.php';require APP_PATH.'/helpers.php';
use App\Core\Search;
$base=$argv[1]??'http://localhost:8000';
function send(string $method,string $path,?array $data=null,string $extra=''): array {
 global $base,$token;
 $headers="Accept: application/json\r\n".(!empty($token)?"Authorization: Bearer $token\r\n":'').$extra;
 if($data!==null)$headers.="Content-Type: application/json\r\n";
 $raw=file_get_contents($base.$path,false,stream_context_create(['http'=>['method'=>$method,'header'=>$headers,'content'=>$data===null?'':json_encode($data),'ignore_errors'=>true]]));
 return json_decode($raw,true)??[];
}
$token=send('POST','/api/auth/login',['email'=>'admin@example.com','password'=>'123456'])['token'];
function output(string $label,array $data):void {echo $label."\n".json_encode($data,JSON_UNESCAPED_UNICODE|JSON_PRETTY_PRINT)."\n";}
output('Поиск и подсветка',send('GET','/api/search?q='.rawurlencode('данные')));
send('PATCH','/api/lessons/1/attendance/1',['note'=>'Контрольная синхронизация']);
output('Воркер остановлен: индекс ещё не обновлён',send('GET','/api/search?q='.rawurlencode('Контрольная')));
passthru(escapeshellarg(PHP_BINARY).' '.escapeshellarg(BASE_PATH.'/bin/worker.php').' --until-empty');
output('После воркера',send('GET','/api/search?q='.rawurlencode('Контрольная')));
output('Принудительный запасной режим',send('GET','/api/search?q='.rawurlencode('Соколов'),null,"X-Search-Mode: postgres\r\n"));
foreach(explode(';',file_get_contents(BASE_PATH.'/sql/search-analytics.sql')) as $sql) if(trim($sql)!=='')
 output('Домашняя аналитика',App\Core\Database::connection()->query($sql)->fetchAll());
output('Mapping',Search::request('GET','/'.Search::alias().'/_mapping')['json']);
output('Анализатор russian',Search::request('POST','/'.Search::alias().'/_analyze',['analyzer'=>'russian','text'=>'форма формы форму'])['json']);
