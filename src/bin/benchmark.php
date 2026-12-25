<?php
declare(strict_types=1);
$base = rtrim($argv[1] ?? 'http://localhost:8000', '/');
$context = stream_context_create(['http' => ['method' => 'POST', 'header' => 'Content-Type: application/json',
    'content' => json_encode(['email' => 'admin@example.com', 'password' => '123456'])]]);
$session = json_decode(file_get_contents($base . '/api/auth/login', false, $context), true);
$token = $session['token'] ?? throw new RuntimeException('Не удалось войти');
$scenarios = [
    'Занятия' => '/api/lessons',
    'Карточка отметки' => '/api/lessons/1/attendance/1',
    'Список отметок' => '/api/attendance?status=excused',
    'Поиск' => '/api/attendance?q=' . rawurlencode('Тестовый студент 10/1'),
    'Отчёт' => '/api/reports/attendance',
];
echo "| Запрос | BYPASS, мс | MISS, мс | HIT, мс | p95 HIT, мс | HIT, запросов/с |\n|---|---:|---:|---:|---:|---:|\n";
function sample(string $path, string $token, bool $off): array {
    global $base;
    $ctx = stream_context_create(['http' => ['timeout' => 60, 'ignore_errors' => true,
        'header' => "Authorization: Bearer $token\r\n" . ($off ? "X-Cache-Mode: off\r\n" : '')]]);
    $start = hrtime(true);
    $body = file_get_contents($base . $path, false, $ctx);
    $ms = (hrtime(true) - $start) / 1e6;
    if ($body === false || !str_contains($http_response_header[0], '200')) throw new RuntimeException('Ошибка запроса ' . $path);
    return [$ms, $body];
}
foreach ($scenarios as $name => $path) {
    sample($path, $token, true);
    $off = [];
    for ($i=0; $i<10; $i++) $off[] = sample($path, $token, true)[0];
    $cold = sample($path, $token, false)[0];
    $hit = [];
    for ($i=0; $i<10; $i++) $hit[] = sample($path, $token, false)[0];
    sort($hit);
    $avg = array_sum($hit)/count($hit);
    printf("| %s | %.2f | %.2f | %.2f | %.2f | %.1f |\n", $name,array_sum($off)/count($off),$cold,$avg,$hit[9],1000/$avg);
}
