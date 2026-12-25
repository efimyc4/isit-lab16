<?php
declare(strict_types=1);

namespace App\Controllers\Api;

use App\Ai\AiException;
use App\Ai\AiFeatures;
use App\Ai\AiGuard;
use App\Ai\AiService;
use App\Jobs\Jobs;
use App\Models\AiJobRepository;
use App\Models\AttendanceRepository;

final class AiApiController
{
    private AiJobRepository $jobs;

    public function __construct()
    {
        $this->jobs = new AiJobRepository();
    }

    // POST /api/attendance/5/ai/summary
    public function summary(string $id): void
    {
        $mark = $this->mark($this->id($id));
        $answer = $this->run('summary', AiFeatures::summaryPrompt($mark), ['entity_type' => 'attendance', 'entity_id' => $mark['id']]);
        json_response(['attendance_id' => $mark['id'], 'summary' => $answer['text'], 'cached' => $answer['cached'], 'model' => $answer['model']]);
    }

    // POST /api/ai/describe
    public function describe(): void
    {
        $title = json_input()['title'] ?? null;
        $title = is_string($title) ? trim($title) : '';
        if (mb_strlen($title) < 3 || mb_strlen($title) > 200) {
            json_error('Ошибка проверки данных', 422, ['title' => 'Название - от 3 до 200 символов']);
        }
        $answer = $this->run('describe', AiFeatures::describePrompt($title));
        json_response(['title' => AiGuard::safe($title), 'description' => $answer['text'], 'cached' => $answer['cached'], 'model' => $answer['model']]);
    }

    // POST /api/attendance/5/ai/classify: совет, а не изменение. Ответ модели проверяется (AiFeatures::parseClassification).
    public function classify(string $id): void
    {
        $mark = $this->mark($this->id($id));
        $answer = $this->run('classify', AiFeatures::classifyPrompt($mark), ['entity_type' => 'attendance', 'entity_id' => $mark['id']]);
        try {
            $advice = AiFeatures::parseClassification($answer['text']);
        } catch (AiException $e) {
            $this->fail($e);
        }
        json_response(['attendance_id' => $mark['id']] + $advice + ['cached' => $answer['cached'], 'model' => $answer['model']]);
    }

    // POST /api/ai/ask: найти отметки по вопросу и ответить по ним (RAG)
    public function ask(): void
    {
        $question = json_input()['question'] ?? null;
        $question = is_string($question) ? trim($question) : '';
        if (mb_strlen($question) < 3 || mb_strlen($question) > 300) {
            json_error('Ошибка проверки данных', 422, ['question' => 'Вопрос - от 3 до 300 символов']);
        }
        $user = require_auth();
        $scope = match ($user['role']) {
            'student'=>['student_id'=>$user['student_id']],
            'teacher'=>['teacher_id'=>$user['teacher_id']],
            default=>[],
        };
        $marks = AiFeatures::retrieve($question, $scope);
        $answer = $this->run('ask', AiFeatures::askPrompt($question, $marks));
        preg_match_all('/\[#(\d+)\]/', $answer['text'], $m);
        $cited = array_map('intval', $m[1]);                              // номера отметок, на которые сослалась модель
        json_response([
            'question' => AiGuard::safe($question),
            'answer'   => $answer['text'],
            'sources'  => array_map(fn(array $t): array => ['id' => $t['id'], 'title' => AiGuard::safe($t['discipline_name']), 'cited' => in_array($t['id'], $cited, true)], $marks),
            'cached'   => $answer['cached'],
            'model'    => $answer['model'],
        ]);
    }

    // POST /api/lessons/3/ai/summary: резюме занятия в фоне (по образцу отчёта из лабораторной работы №11)
    public function createLessonSummary(string $id): void
    {
        $user = require_role('teacher','admin');
        $lesson = (new AttendanceRepository())->lesson($this->id($id));
        if ($lesson && $user['role']==='teacher' && $lesson['teacher_id']!==$user['teacher_id']) {
            json_error('Нет доступа к занятию', 403);
        }
        if ($lesson === null) {
            json_error('Занятие не найдено', 404);
        }

        $job = $this->jobs->create($user['id'], 'lesson_summary', (int) $lesson['id']);    // запись со статусом queued
        $queued = Jobs::dispatch('ai_summary', ['job_id' => $job['id']]);
        if ($queued === null) {                                          // очередь недоступна: честно говорим, что работа не принята
            $this->jobs->markFailed($job['id'], 'Очередь недоступна');
            json_error('Очередь недоступна, резюме не поставлено в обработку', 503);
        }
        header('X-Job-Id: ' . $queued);
        header('Location: /api/ai/jobs/' . $job['id']);                  // где смотреть состояние
        json_response($this->jobs->find($job['id']), 202);               // свежая запись (в режиме sync задача к этому моменту уже выполнена)
    }

    // GET /api/ai/jobs/5: состояние фоновой AI-задачи. Видеть её может автор или руководитель.
    public function showJob(string $id): void
    {
        $user = require_auth();
        $job = $this->jobs->find($this->id($id));
        if ($job === null) {
            json_error('AI-задача не найдена', 404);
        }
        if ($job['user_id'] !== $user['id'] && $user['role'] !== 'admin') {
            json_error('Недостаточно прав для этого действия', 403);
        }
        json_response($job);
    }

    // GET /api/ai/status: только руководитель. Ключ не показывается никогда: только факт, что он задан.
    public function status(): void
    {
        require_role('admin');
        $c = config('ai');
        $client = AiService::client();
        $key = match ($c['mode']) {
            'anthropic' => $c['anthropic']['key'],
            'openai'    => $c['openai']['key'],
            default     => '',
        };
        json_response([
            'mode'       => $c['mode'],
            'adapter'    => $client->name(),
            'model'      => $client->model(),
            'has_key'    => $key !== '',
            'rate_limit' => $c['rate_limit'] . ' запросов в ' . $c['rate_window'] . ' с на участника',
            'cache_ttl'  => $c['cache_ttl'],
        ]);
    }

    // ---------- Вспомогательные методы (ГОТОВО) ----------

    // Отметка по номеру или ответ 404
    private function id(string $value): int
    {
        $id = filter_var($value, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1,'max_range'=>2147483647]]);
        if ($id === false) json_error('Запись не найдена', 404);
        return $id;
    }

    private function mark(int $id): array
    {
        $user = require_auth();
        $mark = AiFeatures::mark($id);
        if (!$mark) json_error('Отметка не найдена', 404);
        if (($user['role']==='student' && $user['student_id']!==$mark['student_id'])
            || ($user['role']==='teacher' && $user['teacher_id']!==$mark['teacher_id'])) {
            json_error('Нет доступа к отметке', 403);
        }
        return $mark;
    }

    // Спрашивает модель через AiService и ставит заголовки; ошибки превращает в понятные ответы API
    private function run(string $feature, array $prompt, array $options = []): array
    {
        try {
            $answer = AiService::ask($feature, $prompt, $options);
        } catch (AiException $e) {
            $this->fail($e);
        }
        header('X-AI-Cache: ' . ($answer['cached'] ? 'HIT' : AiService::$lastCache));
        header('X-AI-Model: ' . $answer['model']);
        return $answer;
    }

    // Ошибка AI → ответ API. Клиент не должен видеть подробности (в них может быть кусок ключа), в режиме debug подробности показываются, но с замаскированными секретами.
    private function fail(AiException $e): never
    {
        if ($e->getCode() === 429) {
            header('Retry-After: ' . max(1, (int) ($e->retryAfter ?? 1)));
            json_error($e->getMessage(), 429);
        }
        if ($e->getCode() === 501) {
            json_error($e->getMessage(), 501);                           // учебная заглушка «не реализовано»: показываем как есть
        }
        $errors = [];
        if ($e->getCode() === 502) {
            json_error('AI вернул ответ в неожиданном формате', 502, $errors);
        }
        json_error('AI-сервис недоступен или отклонил запрос', 502, $errors);
    }
}
