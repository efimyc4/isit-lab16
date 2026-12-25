<?php
define('BASE_PATH',dirname(__DIR__));define('APP_PATH',BASE_PATH.'/app');
require APP_PATH.'/autoload.php';require APP_PATH.'/helpers.php';
$n=max(1,min(1000000,(int)($argv[1]??100000)));$db=App\Core\Database::connection();
$db->beginTransaction();
$db->exec("INSERT INTO students(id,group_id,student_number,full_name)
 SELECT 1000+i,1,'SYN-'||i,CASE i%4 WHEN 0 THEN 'Андрей Соколов' WHEN 1 THEN 'Ирина Белова' WHEN 2 THEN 'Ефим Литвинцев' ELSE 'Павел Волков' END||' '||i
 FROM generate_series(1,$n) i ON CONFLICT DO NOTHING");
$count=$db->exec("INSERT INTO attendance(lesson_id,student_id,group_id,status,note)
 SELECT 1,id,1,CASE id%3 WHEN 0 THEN 'absent' ELSE 'present' END,
 CASE id%3 WHEN 0 THEN 'Есть справка' WHEN 1 THEN 'Заполнил форму заявления' ELSE 'Проверка посещаемости' END
 FROM students WHERE student_number LIKE 'SYN-%' ON CONFLICT(lesson_id,student_id) DO NOTHING");
$db->exec("SELECT setval(pg_get_serial_sequence('students','id'),(SELECT max(id) FROM students))");
$db->commit();App\Core\Cache::flushApp();echo "Добавлено $count учебных отметок. Для удаления выполните reset-db.php.\n";
