<?php
declare(strict_types=1);
define('BASE_PATH', dirname(__DIR__));
define('APP_PATH', BASE_PATH . '/app');
require APP_PATH . '/autoload.php';
require APP_PATH . '/helpers.php';

$db = App\Core\Database::connection();
$n = filter_var($argv[1] ?? 500000, FILTER_VALIDATE_INT, ['options'=>['min_range'=>2,'max_range'=>1000000]]);
if (!$n || $n % 2 !== 0) throw new InvalidArgumentException('Нужно чётное число от 2 до 1000000');
if ($db->query("SELECT count(*) FROM lessons WHERE starts_at >= timestamp '2035-01-01'")->fetchColumn()) {
    throw new RuntimeException('Данные уже загружены');
}
$db->beginTransaction();
$db->exec("INSERT INTO lessons(group_id,discipline_id,teacher_id,starts_at,room)
    SELECT 1, 1, 1, timestamp '2035-01-01' + i * interval '1 hour', '301'
    FROM generate_series(1," . intdiv($n,2) . ") i");
$db->exec("INSERT INTO attendance(lesson_id,student_id,group_id,status,marked_at,note)
    SELECT id, student, 1, CASE WHEN id % 12001 = 0 THEN 'absent' ELSE 'present' END,
        starts_at, CASE WHEN id % 10000 = 0 THEN 'Marker16' END
    FROM lessons CROSS JOIN (VALUES (1),(2)) s(student) WHERE starts_at >= timestamp '2035-01-01'");
$db->commit();
$db->exec('ANALYZE lessons');
$db->exec('ANALYZE attendance');
App\Core\Cache::bump('attendance:version');
echo "Добавлено отметок: $n\n";
