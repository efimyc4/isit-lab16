<?php
declare(strict_types=1);
$args = array_values(array_filter(array_slice($argv, 1), fn(string $a): bool => !str_starts_with($a, '--')));
$skipSearch = in_array('--skip-search', $argv, true);
$skipAnalytics = in_array('--skip-analytics', $argv, true);
$base = rtrim($args[0] ?? 'http://localhost:8000', '/');
$root = dirname(__DIR__);

define('BASE_PATH', $root);
define('APP_PATH', $root . '/app');
require APP_PATH . '/autoload.php';
require APP_PATH . '/helpers.php';

use App\Core\ClickHouse;
use App\Core\Database;
use App\Core\Queue;

// ---------------------------------------------------------------------
// Инструменты теста (ГОТОВО)
// ---------------------------------------------------------------------

// Отправляет запрос. Возвращает ['status' => 200, 'headers' => [...], 'json' => [...], 'body' => '...'].
// Последний параметр - адрес другого сервера (для проверок «система без Redis»): по умолчанию запрос идёт на основной сервер.
function call(string $method, string $path, ?array $body = null, ?string $token = null, ?string $rawBody = null, array $extraHeaders = [], ?string $baseUrl = null): array
{
    global $base;
    $headers = ['Accept: application/json', ...$extraHeaders];
    if ($token !== null) {
        $headers[] = 'Authorization: Bearer ' . $token;
    }
    $content = $rawBody ?? ($body !== null ? json_encode($body, JSON_UNESCAPED_UNICODE) : null);
    if ($content !== null) {
        $headers[] = 'Content-Type: application/json';
    }
    $context = stream_context_create(['http' => [
        'method' => $method, 'header' => implode("\r\n", $headers), 'content' => $content ?? '', 'ignore_errors' => true, 'timeout' => 20,
    ]]);
    $url = ($baseUrl ?? $base) . $path;
    $text = @file_get_contents($url, false, $context);
    for ($attempt = 1; $text === false && $attempt <= 2; $attempt++) {      // встроенный сервер PHP изредка обрывает соединение: пробуем ещё раз
        usleep(300_000);
        $text = @file_get_contents($url, false, $context);
    }
    if ($text === false) {
        fwrite(STDERR, "Не удалось подключиться к $url. Запущен ли сервер (php -S localhost:8000 -t public)?\n");
        exit(2);
    }
    $status = 0;
    $responseHeaders = [];
    foreach ($http_response_header as $line) {
        if (preg_match('#^HTTP/\S+\s+(\d+)#', $line, $m)) {
            $status = (int) $m[1];
        } elseif (str_contains($line, ':')) {
            [$name, $value] = explode(':', $line, 2);
            $responseHeaders[strtolower(trim($name))] = trim($value);
        }
    }
    return ['status' => $status, 'headers' => $responseHeaders, 'json' => json_decode($text, true), 'body' => $text];
}

function login(string $email, string $password = '123456', ?string $baseUrl = null): string
{
    $r = call('POST', '/api/auth/login', ['email' => $email, 'password' => $password], null, null, [], $baseUrl);
    return $r['json']['token'] ?? '';
}

$passed = 0;
$failed = 0;

function check(string $name, bool $ok, string $details = ''): void
{
    global $passed, $failed;
    if ($ok) {
        $passed++;
        echo "  \033[32mPASS\033[0m  $name\n";
    } else {
        $failed++;
        echo "  \033[31mFAIL\033[0m  $name" . ($details !== '' ? "  ($details)" : '') . "\n";
    }
}

function expectStatus(string $name, int $expected, array $r): void
{
    check($name . ' → ' . $expected, $r['status'] === $expected, 'получен код ' . $r['status']);
}

function section(string $title): void
{
    echo "\n$title\n";
}

function rows(array $r): array
{
    return is_array($r['json']) && array_is_list($r['json']) ? $r['json'] : [];
}

// Запускает воркер, который выполняет всё, что есть в очереди, и выходит. Паузы «отправки» и повторов сокращены до нуля.
// $extraEnv - свои переменные окружения воркера (например, CLICKHOUSE_PORT=1: «воркеру недоступен ClickHouse»). Возвращает журнал воркера.
function runWorker(array $extraEnv = []): string
{
    global $root;
    $command = [PHP_BINARY, $root . '/bin/worker.php', '--until-empty'];
    $env = array_merge(getenv(), ['NOTIFY_SECONDS' => '0', 'REPORT_SECONDS' => '0', 'QUEUE_BACKOFF' => '0'], $extraEnv);
    $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $root, $env);
    $log = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    proc_close($process);
    return $log;
}

// Запускает второй экземпляр приложения на свободном порту с особыми переменными окружения (ГОТОВО).
// Так проверяют, как система живёт, когда часть её компонентов недоступна: например, REDIS_PORT=1 - «Redis не отвечает» (на порту 1 никого нет).
// База данных остаётся той же, что у основного сервера. Возвращает ['process' => ..., 'base' => адрес] или null, если сервер не запустился.
function startServer(array $env): ?array
{
    global $root;
    $socket = stream_socket_server('tcp://127.0.0.1:0');                // просим систему выдать свободный порт
    $port = (int) substr((string) strrchr((string) stream_socket_get_name($socket, false), ':'), 1);
    fclose($socket);
    $devNull = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
    $process = proc_open([PHP_BINARY, '-S', "127.0.0.1:$port", '-t', $root . '/public'], [0 => ['pipe', 'r'], 1 => ['file', $devNull, 'w'], 2 => ['file', $devNull, 'w']], $pipes, $root, array_merge(getenv(), $env));
    for ($i = 0; $i < 50; $i++) {                                       // ждём до 5 секунд, пока сервер начнёт отвечать
        $connection = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.2);
        if ($connection !== false) {
            fclose($connection);
            return ['process' => $process, 'base' => "http://127.0.0.1:$port"];
        }
        usleep(100_000);
    }
    proc_terminate($process);
    return null;
}

function stopServer(?array $server): void
{
    if ($server !== null) {
        proc_terminate($server['process']);
        proc_close($server['process']);
    }
}

// Запускает PHP-скрипт приложения и возвращает [код завершения, вывод без цветовых кодов] (ГОТОВО).
function runScript(string $script, array $arguments = [], array $env = []): array
{
    global $root;
    $command = [PHP_BINARY, $root . '/' . $script, ...$arguments];
    $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $root, array_merge(getenv(), $env));
    $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    return [proc_close($process), (string) preg_replace('/\x1b\[[0-9;]*m/', '', $output)];
}

// Сколько задач данного типа ждёт в очереди.
function queued(string $type): int
{
    $count = 0;
    foreach (Queue::redis()->lRange('queue:default', 0, -1) as $raw) {
        if ((json_decode($raw, true)['type'] ?? '') === $type) {
            $count++;
        }
    }
    return $count;
}

// В режиме «без OpenSearch» и «без ClickHouse» запускаемые скрипты получают соответствующие переменные окружения (ГОТОВО)
$scriptEnv = ['SEARCH_ENABLED'=>$skipSearch?'0':'1', 'CLICKHOUSE_ENABLED'=>$skipAnalytics?'0':'1'];
section('33. Запуск');
[$code,$smoke] = runScript('bin/smoke.php',['--url='.$base],$scriptEnv);
check('Проверка служб',$code===0,$smoke);
$db = Database::connection();
$before = $db->query('SELECT count(*) FROM attendance')->fetchColumn();
[$code,$out] = runScript('bin/init-db.php');
check('Повторная инициализация сохраняет данные',$code===0 && str_contains($out,'данные не тронуты')
    && $db->query('SELECT count(*) FROM attendance')->fetchColumn()===$before);
[$code,$out] = runScript('bin/reset-db.php',[],$scriptEnv);
if ($code !== 0) throw new RuntimeException($out);
$admin = login('admin@example.com');
$teacher = login('teacher2@example.com');
$other = login('teacher1@example.com');
$student = login('student2@example.com');
check('Вход четырёх пользователей',$admin && $teacher && $other && $student);
section('34. От занятия до отчёта');
$baseMark = '/api/lessons/2/attendance';
$mark = $baseMark . '/2';
expectStatus('Чужому преподавателю нельзя ставить отметку',403,call('POST',$baseMark,['student_id'=>2,'status'=>'present'],$other));
$created = call('POST',$baseMark,['student_id'=>2,'status'=>'present'],$teacher);
expectStatus('Преподаватель создал отметку',201,$created);
$id = $created['json']['search_id'] ?? throw new RuntimeException($created['body']);
expectStatus('Дубликат отметки отклонён',409,call('POST',$baseMark,['student_id'=>2,'status'=>'present'],$teacher));
$r = call('PATCH',$mark,['status'=>'late','note'=>'Опоздал на 10 минут'],$teacher);
check('Статус изменился',$r['status']===200 && $r['json']['status']==='late');
check('Уведомление в очереди',isset($r['headers']['x-job-id']) && queued('notification')===1);
check('До воркера уведомления нет',rows(call('GET','/api/notifications',token:$admin))===[]);
$report = call('POST','/api/reports',[],$admin);
expectStatus('Отчёт принят',202,$report);
$reportPath = '/api/reports/'.$report['json']['id'];
check('Отчёт ждёт воркера',$report['json']['status']==='queued' && queued('report')===1);
$ai = call('POST','/api/lessons/2/ai/summary',[],$teacher);
expectStatus('Сводка занятия принята',202,$ai);
$aiPath = '/api/ai/jobs/'.$ai['json']['id'];
runWorker($scriptEnv);
check('В очереди нет ожидающих и ошибок',Queue::stats()['waiting']===0 && Queue::stats()['dead']===0);
$notice = rows(call('GET','/api/notifications',token:$admin));
check('Администратор получил уведомление',str_contains($notice[0]['message']??'','present') && str_contains($notice[0]['message']??'','late'));
$event = rows(call('GET','/api/events?type=attendance_updated',token:$admin))[0] ?? [];
check('Журнал: преподаватель, занятие, студент',($event['user_id']??0)===3 && ($event['entity_id']??0)===2 && ($event['details']['student_id']??0)===2);
check('Журнал: номер запроса',($event['request_id']??'')===($r['headers']['x-request-id']??null));
$query = '/api/search?q='.rawurlencode('Белова').'&status=late';
$found = call('GET',$query,token:$student);
check('Поиск нашёл изменённую отметку',in_array($id,array_column($found['json']['results']??[],'id'),true));
check('Движок поиска',$found['headers']['x-search-engine']===($skipSearch?'postgres':'opensearch'));
if (!$skipAnalytics && config('clickhouse')['enabled'] && ClickHouse::ping()) {
    Queue::push('events_export');
    runWorker($scriptEnv);
    $counts = ClickHouse::query("SELECT count() AS n FROM events WHERE entity_type='attendance' AND entity_id=2");
    check('Создание и изменение в ClickHouse',(int)$counts[0]['n']>=2);
    $types = ClickHouse::query('SELECT type, count() AS n FROM events GROUP BY type');
    check('Аналитика по типам',in_array('attendance_updated',array_column($types,'type'),true));
} else {
    echo "Проверки ClickHouse пропущены: аналитика отключена или недоступна.\n";
}
$summary = call('POST',"/api/attendance/$id/ai/summary",[],$student);
check('AI видит новый статус',str_contains($summary['json']['summary']??'','опоздал'));
$r = call('GET',$aiPath,token:$teacher);
check('Сводка занятия готова',$r['json']['status']==='done' && str_contains($r['json']['result']??'','опоздали 1'));
check('CSV готов',call('GET',$reportPath,token:$admin)['json']['status']==='done');
expectStatus('Скачивание CSV',200,call('GET',$reportPath.'/download',token:$admin));
section('35. Отказы');
$offline = startServer(['REDIS_PORT'=>'1','SEARCH_ENABLED'=>'0','CLICKHOUSE_ENABLED'=>'0']);
if (!$offline) throw new RuntimeException('Нет тестового сервера');
try {
    $url = $offline['base'];
    $token = login('admin@example.com','123456',$url);
    check('Без Redis вход работает',$token!=='');
    $r = call('GET','/api/attendance',token:$token,baseUrl:$url);
    check('Без Redis список читается из базы',$r['status']===200 && ($r['headers']['x-cache']??'')==='BYPASS');
    $r = call('PATCH',$mark,['status'=>'absent'],$token,baseUrl:$url);
    check('Без Redis отметка сохраняется, X-Job-Id отсутствует',$r['status']===200 && $r['json']['status']==='absent' && !isset($r['headers']['x-job-id']));
    expectStatus('Без Redis отчёт возвращает 503',503,call('POST','/api/reports',[],$token,baseUrl:$url));
} finally {stopServer($offline);}
$offline = startServer(['OPENSEARCH_PORT'=>'1','OPENSEARCH_URL'=>'http://127.0.0.1:1','CLICKHOUSE_PORT'=>'1',
    'CLICKHOUSE_URL'=>'http://127.0.0.1:1','SEARCH_ENABLED'=>'1','CLICKHOUSE_ENABLED'=>'1']);
if (!$offline) throw new RuntimeException('Нет тестового сервера');
try {
    $r = call('GET','/api/search?q='.rawurlencode('Белова').'&status=absent',token:$student,baseUrl:$offline['base']);
    check('Без OpenSearch переход на PostgreSQL',$r['status']===200 && $r['json']['engine']==='postgres' && $r['json']['total']===1);
    $r = call('GET','/api/events',token:$admin,baseUrl:$offline['base']);
    check('Без ClickHouse журнал доступен',$r['status']===200 && count($r['json'])>0);
    [$code] = runScript('bin/export-events.php',['--all'],['CLICKHOUSE_ENABLED'=>'1','CLICKHOUSE_URL'=>'http://127.0.0.1:1']);
    check('Недоступная выгрузка завершается ошибкой',$code!==0);
} finally {stopServer($offline);}
section('36. Оптимизация');
$r = call('GET','/api/auth/me',token:$admin);
check('Токен проверяется одним SQL',($r['headers']['x-db-queries']??'')==='1');
check('Время ответа в заголовке',preg_match('/^\d+\.\d+ ms$/',$r['headers']['x-response-time']??'')===1);
$page = '/api/attendance?limit=1';
$first = call('GET',$page,token:$admin);
$second = call('GET',$page.'&offset=1',token:$admin);
check('Две разные страницы',count($first['json'])===1 && count($second['json'])===1 && $first['json']!==$second['json']);
check('Общий счётчик содержит 7 отметок',(int)$first['headers']['x-total-count']===7);
check('Кеш страницы',call('GET',$page,token:$admin)['headers']['x-cache']==='HIT');
expectStatus('Неверный лимит',422,call('GET','/api/attendance?limit=0',token:$admin));
expectStatus('Неверное смещение',422,call('GET',$page.'&offset=-1',token:$admin));
foreach (['attendance_time','attendance_status_time','attendance_student_time','attendance_group_time','lessons_teacher_time'] as $name) {
    $stmt = $db->prepare('SELECT to_regclass(:name)');
    $stmt->execute(compact('name'));
    check("Индекс $name",$stmt->fetchColumn()===$name);
}
[$code,$profile] = runScript('bin/profile.php',['--url='.$base,'--n=3','--explain']);
check('Профиль и планы',$code===0 && str_contains($profile,'p95') && str_contains($profile,'Execution Time'),$profile);
section('37. Свои сценарии');
$r = call('GET','/api/me/attendance?status=absent&limit=1',token:$student);
check('Студент видит свою исправленную отметку',(int)$r['headers']['x-total-count']===1 && $r['json'][0]['student_id']===2);
$r = call('POST',"/api/attendance/$id/ai/summary",[],$student);
check('После изменения AI возвращает свежий статус',str_contains($r['json']['summary']??'','отсутствовал'));
expectStatus('После защиты доступа чужой сводки нет',403,call('GET',$aiPath,token:$other));
expectStatus('Учитель удалил отметку',204,call('DELETE',$mark,token:$teacher));
check('Кеш списка обновился',(int)call('GET',$page,token:$admin)['headers']['x-total-count']===6);
expectStatus('Удалённая отметка недоступна AI',404,call('POST',"/api/attendance/$id/ai/summary",[],$student));
expectStatus('Выход',204,call('POST','/api/auth/logout',[],$student));
expectStatus('Отозванный токен не работает',401,call('GET','/api/me/attendance',token:$student));
echo "\nИтого: $passed прошло, $failed не прошло\n";
exit($failed===0?0:1);
