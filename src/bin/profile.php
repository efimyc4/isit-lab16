<?php
declare(strict_types=1);

define('BASE_PATH', dirname(__DIR__));
define('APP_PATH', BASE_PATH . '/app');
require APP_PATH . '/autoload.php';
require APP_PATH . '/helpers.php';

$options = getopt('', ['url::', 'n::', 'explain']);
$base = rtrim((string) ($options['url'] ?? 'http://localhost:8000'), '/');
$n = max(3, (int) ($options['n'] ?? 20));

// ---------------------------------------------------------------------
// Инструменты (ГОТОВО)
// ---------------------------------------------------------------------

// Один запрос. Возвращает ['ms' => время в миллисекундах, 'status' => код, 'headers' => [...], 'body' => тело ответа]
function request(string $method, string $url, ?string $token, ?array $body = null): array
{
    $headers = ['Accept: application/json', 'Content-Type: application/json'];
    if ($token !== null) {
        $headers[] = 'Authorization: Bearer ' . $token;
    }
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_CUSTOMREQUEST => $method, CURLOPT_HTTPHEADER => $headers, CURLOPT_TIMEOUT => 60,
        CURLOPT_POSTFIELDS => $body === null ? null : json_encode($body, JSON_UNESCAPED_UNICODE),
    ]);
    $start = hrtime(true);
    $response = curl_exec($ch);
    $ms = (hrtime(true) - $start) / 1e6;
    if ($response === false) {
        fwrite(STDERR, "Не удалось подключиться к $url. Запущен ли сервер?\n");
        exit(2);
    }
    $head = substr($response, 0, curl_getinfo($ch, CURLINFO_HEADER_SIZE));
    $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    $parsed = [];
    foreach (explode("\n", $head) as $line) {
        if (str_contains($line, ':')) {
            [$name, $value] = explode(':', $line, 2);
            $parsed[strtolower(trim($name))] = trim($value);
        }
    }
    return ['ms' => $ms, 'status' => $status, 'headers' => $parsed, 'body' => substr($response, strlen($head))];
}

// Статистика по списку времён (миллисекунды): ['avg' => среднее, 'p95' => значение, медленнее которого только 5% запросов, 'max' => самое долгое]
function stats(array $times): array
{
    sort($times);
    $n = count($times);
    return ['avg'=>array_sum($times)/$n,'p95'=>$times[min($n-1,(int)floor(0.95*$n))],'max'=>end($times)];
}

function fmt(float $ms): string
{
    return $ms >= 100 ? number_format($ms, 0, ',', '') : number_format($ms, 1, ',', '');
}

// Время ответа API
// ---------------------------------------------------------------------

$login = request('POST', $base . '/api/auth/login', null, ['email'=>'admin@example.com','password'=>'123456']);
$token = json_decode($login['body'], true)['token'] ?? throw new RuntimeException('Ошибка входа');
$db = App\Core\Database::connection();
echo "Отметок: " . $db->query('SELECT count(*) FROM attendance')->fetchColumn() . ", замеров: $n\n";
echo "Сценарий | среднее, мс | p95, мс | максимум, мс | SQL | байт\n";
foreach (['Токен'=>'/api/auth/me','Журнал'=>'/api/attendance'] as $label=>$path) {
    $times = [];
    for ($i=0; $i<=$n; $i++) {
        $r = request('GET',$base.$path,$token);
        if ($r['status']!==200 || !is_array(json_decode($r['body'],true))) throw new RuntimeException("Ошибка $path");
        if ($i>0) $times[] = $r['ms'];
    }
    $s = stats($times);
    echo implode(' | ', [$label,fmt($s['avg']),fmt($s['p95']),fmt($s['max']),
        $r['headers']['x-db-queries'] ?? '-', strlen($r['body'])]) . "\n";
}
if (isset($options['explain'])) {
    $queries = [
        'Время отметки'=>"SELECT search_id FROM attendance ORDER BY marked_at DESC,lesson_id DESC,student_id DESC LIMIT 20",
        'Статус и время'=>"SELECT search_id FROM attendance WHERE status='absent' ORDER BY marked_at DESC,lesson_id DESC,student_id DESC LIMIT 20",
        'Студент и время'=>"SELECT search_id FROM attendance WHERE student_id=1 ORDER BY marked_at DESC,lesson_id DESC,student_id DESC LIMIT 20",
        'Группа и время'=>"SELECT search_id FROM attendance WHERE group_id=1 ORDER BY marked_at DESC,lesson_id DESC,student_id DESC LIMIT 20",
        'Занятия преподавателя'=>"SELECT id FROM lessons WHERE teacher_id=1 ORDER BY starts_at DESC,id DESC LIMIT 20",
    ];
    foreach ($queries as $name=>$query) {
        echo "\n$name\n";
        $plan = $db->query("EXPLAIN (ANALYZE, BUFFERS) " . $query);
        echo implode("\n", $plan->fetchAll(PDO::FETCH_COLUMN)) . "\n";
    }
}
