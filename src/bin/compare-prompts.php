<?php
declare(strict_types=1);

define('BASE_PATH', dirname(__DIR__));
define('APP_PATH', BASE_PATH . '/app');
require APP_PATH . '/autoload.php';
require APP_PATH . '/helpers.php';

use App\Ai\AiFeatures;
use App\Ai\AiService;
foreach (range(1,5) as $id) {
    $mark = AiFeatures::mark($id) ?? throw new RuntimeException('Нет отметки №' . $id);
    echo "Отметка №$id\n";
    $brief = AiFeatures::summaryPrompt($mark, true);
    $detailed = AiFeatures::summaryPrompt($mark);
    if ($brief[1] !== $detailed[1]) throw new RuntimeException('Для сравнения нужны одинаковые данные');
    foreach ([$brief,$detailed] as $i=>$prompt) {
        $answer = AiService::ask('summary',$prompt,['entity_type'=>'attendance','entity_id'=>$id]);
        echo ($i === 0 ? 'Кратко' : 'Подробно') . ' (' . mb_strlen($answer['text']) . ' символов) '
            . $answer['text'] . "\n";
    }
    echo "\n";
}
