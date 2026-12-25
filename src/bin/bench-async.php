<?php
declare(strict_types=1);
define('BASE_PATH', dirname(__DIR__));
define('APP_PATH', BASE_PATH . '/app');
require APP_PATH . '/autoload.php';
require APP_PATH . '/helpers.php';
use App\Core\Queue;

$url = $argv[1] ?? 'http://localhost:8000';
function request(string $method, string $path, array $data = [], string $token = '', bool $sync = false): array {
    global $url;
    $ctx=stream_context_create(['http'=>['method'=>$method,'timeout'=>20,'ignore_errors'=>true,
        'header'=>"Content-Type: application/json\r\nAuthorization: Bearer $token\r\n".($sync?"X-Queue-Mode: sync\r\n":''),
        'content'=>$method==='GET'?'':json_encode($data)]]);
    $t=hrtime(true);
    $raw=file_get_contents($url.$path,false,$ctx);
    if($raw===false || !preg_match('/ 2\d\d /',$http_response_header[0])) throw new RuntimeException('Неуспешный запрос '.$path);
    return ['ms'=>(hrtime(true)-$t)/1e6,'json'=>json_decode($raw,true),'headers'=>$http_response_header];
}
function worker(): string {
    $cmd=[PHP_BINARY,BASE_PATH.'/bin/worker.php','--until-empty'];
    $process=proc_open($cmd,[1=>['pipe','w'],2=>['pipe','w']],$pipes,BASE_PATH);
    $text=stream_get_contents($pipes[1]).stream_get_contents($pipes[2]);
    fclose($pipes[1]);fclose($pipes[2]);proc_close($process);
    return $text;
}
$admin=request('POST','/api/auth/login',['email'=>'admin@example.com','password'=>'123456'])['json']['token'];
$teacher=request('POST','/api/auth/login',['email'=>'teacher1@example.com','password'=>'123456'])['json']['token'];
Queue::flush();
echo "Ответ на смену статуса, мс. Искусственная работа 2 секунды. По 3 запроса.\n";
$times=[];
foreach([false,true] as $sync){
    $values=[];
    for($i=0;$i<3;$i++){
        $status=($i + ($sync ? 1 : 0))%2===0?'absent':'late';
        $r=request('PATCH','/api/lessons/1/attendance/1',['status'=>$status],$teacher,$sync);
        $values[]=$r['ms'];
    }
    $name=$sync?'sync':'async';
    $times[$name]=array_sum($values)/3;
    printf("%s: %.2f мс\n",$name,$times[$name]);
}
echo "Задачи при остановленном воркере: ".json_encode(Queue::stats())."\n";
echo worker();
$t=microtime(true);
$r=request('POST','/api/reports',[],$admin);
$id=$r['json']['id'];
printf("POST отчёта: %.2f мс, статус %s\n",$r['ms'],$r['json']['status']);
echo worker();
$report=request('GET',"/api/reports/$id",[],$admin)['json'];
printf("Отчёт %s, строк %d, полное ожидание %.2f с\n",$report['status'],$report['rows_count'],microtime(true)-$t);

Queue::push('no_such_type');
echo "\nПовторы и dead:\n";
echo worker();
echo json_encode(Queue::stats())."\n";

Queue::flush();
Queue::push('demo',['seconds'=>2]);
$log=BASE_PATH.'/storage/reports/kill-experiment.log';
$process=proc_open([PHP_BINARY,BASE_PATH.'/bin/worker.php','--once'],[1=>['file',$log,'w'],2=>['file',$log,'a']],$pipes,BASE_PATH);
$deadline=microtime(true)+5;
while(Queue::stats()['processing']!==1 && microtime(true)<$deadline)usleep(50000);
if(Queue::stats()['processing']!==1)throw new RuntimeException('Воркер не взял задачу');
proc_terminate($process,9);
proc_close($process);
echo "\nПосле принудительной остановки воркера: ".json_encode(Queue::stats())."\n";
echo worker();
echo "После восстановления: ".json_encode(Queue::stats())."\n";
