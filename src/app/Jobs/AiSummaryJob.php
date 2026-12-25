<?php
declare(strict_types=1);

namespace App\Jobs;

use App\Ai\AiException;
use App\Ai\AiFeatures;
use App\Ai\AiService;
use App\Models\AiJobRepository;
use App\Models\AttendanceRepository;

final class AiSummaryJob
{
    public function handle(array $payload, string $jobId, int $attempt): void
    {
        $id = (int) $payload['job_id'];
        $jobs = new AiJobRepository();
        $job = $jobs->find($id);
        if ($job === null || in_array($job['status'], ['done', 'failed'], true)) {
            return;                                                      // запись удалили (например, вместе с участником): делать нечего
        }

        $jobs->markProcessing($id);                                      // статус processing: клиент видит, что работа началась
        try {
            $lesson = (new AttendanceRepository())->lesson((int) $job['entity_id']);
            if ($lesson === null) {
                throw new \RuntimeException('Занятие не найдено');
            }
            $roster = (new AttendanceRepository())->roster((int) $lesson['id']);
            $answer = AiService::ask('lesson_summary', AiFeatures::lessonSummaryPrompt($lesson, $roster), [
                'user_id' => $job['user_id'], 'entity_type' => 'lesson', 'entity_id' => (int) $lesson['id'],
            ]);
            $jobs->markDone($id, $answer['text']);                       // статус done: ответ модели лежит в result
        } catch (AiException $e) {
            // AiService уже сделал все повторы. Повторять задачу в очереди ещё раз не нужно: сообщаем причину и заканчиваем.
            $jobs->markFailed($id, 'Не удалось получить резюме от сервиса');
        } catch (\Throwable $e) {
            $jobs->markFailed($id, 'Ошибка обработки занятия');
            throw $e;                                                    // непредвиденная ошибка: пусть воркер решит, повторять ли
        }
    }
}
