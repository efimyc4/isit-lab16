<?php
// app/Ai/MockClient.php - «ненастоящий» AI для обучения и тестов (ГОТОВО: менять не нужно).
//
// Не ходит в сеть и не требует ключа: по тексту запроса сочиняет предсказуемый ответ. Один и тот же запрос всегда даёт один и тот же ответ,
// поэтому на нём удобно писать автотесты. Какой ответ нужен, mock узнаёт из $options['feature'] (summary, describe, classify, ask, lesson_summary).
// Особые метки в тексте запроса включают «сбои»:
//   [[mock:fail]]     - имитирует недоступность сервиса (ошибка 503, которую имеет смысл повторить);
//   [[mock:badjson]]  - для classify: вместо JSON вернуть обычный текст (проверка защиты от неверного формата ответа).

declare(strict_types=1);

namespace App\Ai;

final class MockClient implements AiClient
{
    public function name(): string
    {
        return 'mock';
    }

    public function model(): string
    {
        return 'mock-1';
    }

    public function complete(string $system, string $user, array $options = []): array
    {
        if (str_contains($user, '[[mock:fail]]')) {
            throw new AiException('Имитация сбоя AI-сервиса (mock)', 503, true);
        }
        $text = match ($options['feature'] ?? '') {
            'summary'         => $this->summary($user, $system),
            'describe'        => $this->describe($user),
            'classify'        => str_contains($user, '[[mock:badjson]]') ? 'Приоритет высокий, теги: разное' : $this->classify($user),
            'ask'             => $this->ask($user),
            'lesson_summary' => $this->lessonSummary($user),
            default           => 'Ответ mock: ' . mb_substr(preg_replace('/\s+/u', ' ', $user), 0, 80),
        };
        return ['text' => $text, 'input_tokens' => intdiv(strlen($system) + strlen($user), 4), 'output_tokens' => intdiv(strlen($text), 4)];
    }

    // Значение строки «Ключ: значение» из блока данных
    private function field(string $user, string $name): string
    {
        return preg_match('/^' . preg_quote($name, '/') . ': (.*)$/mu', $user, $m) ? trim($m[1]) : '';
    }

    private function summary(string $user, string $system): string
    {
        $text = $this->field($user,'Дисциплина') . '. Статус: ' . $this->field($user,'Статус') . '.';
        if (!str_contains($system,'Кратко назови')) {
            $text .= ' Группа ' . $this->field($user,'Группа') . ', дата ' . $this->field($user,'Дата')
                . '. Комментарий: ' . $this->field($user,'Комментарий') . '.';
        }
        return $text;
    }

    private function describe(string $user): string
    {
        return 'На занятии «' . $this->field($user,'Название') . '» разберём основные понятия и решим задачи по теме.';
    }

    private function classify(string $user): string
    {
        $status = $this->field($user,'Статус');
        $priority = match ($status) {
            'отсутствовал'=>'high', 'опоздал'=>'medium', default=>'low',
        };
        return json_encode(['priority'=>$priority,'tags'=>[$status],
            'reason'=>'Приоритет зависит от статуса посещения'], JSON_UNESCAPED_UNICODE);
    }

    private function ask(string $user): string
    {
        preg_match_all('/^\[#(\d+)\] (.*)$/mu', $user, $matches, PREG_SET_ORDER);
        if (!$matches) return 'По найденным отметкам ответа нет.';
        $parts = array_map(fn($m)=>$m[2] . ' [#' . $m[1] . ']', $matches);
        return implode("\n", $parts);
    }

    private function lessonSummary(string $user): string
    {
        return $this->field($user,'Дисциплина') . ', ' . $this->field($user,'Группа') . ': '
            . $this->field($user,'Итого') . '.';
    }
}
