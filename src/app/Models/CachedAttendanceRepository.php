<?php
declare(strict_types=1);
namespace App\Models;

use App\Core\Cache;

final class CachedAttendanceRepository extends AttendanceRepository
{
    public function lessons(?int $teacherId): array
    {
        return Cache::remember('lessons:' . ($teacherId ?? 'all'), 300, fn() => parent::lessons($teacherId));
    }

    public function find(int $lesson, int $student): ?array
    {
        return Cache::remember("attendance:item:$lesson:$student", 60, fn() => parent::find($lesson, $student));
    }

    public function page(array $filters, string $sort, int $limit, int $offset): array
    {
        ksort($filters);
        $key = 'attendance:list:v' . Cache::version('attendance:version') . ':' . md5(json_encode([$filters, $sort, $limit, $offset]));
        return Cache::remember($key, 60, fn() => parent::page($filters, $sort, $limit, $offset));
    }

    public function report(): array
    {
        $key = 'report:v' . Cache::version('attendance:version');
        return Cache::remember($key, 120, fn() => parent::report());
    }

    public function add(int $lesson, int $student, int $group, string $status, ?string $note): array
    {
        $row = parent::add($lesson, $student, $group, $status, $note);
        $this->invalidate($lesson, $student);
        return $row;
    }

    public function update(int $lesson, int $student, array $changes): ?array
    {
        $row = parent::update($lesson, $student, $changes);
        if ($row !== null) $this->invalidate($lesson, $student);
        return $row;
    }

    public function delete(int $lesson, int $student): bool
    {
        $deleted = parent::delete($lesson, $student);
        if ($deleted) $this->invalidate($lesson, $student);
        return $deleted;
    }

    private function invalidate(int $lesson, int $student): void
    {
        Cache::bump('attendance:version');
        Cache::forget("attendance:item:$lesson:$student");
    }
}
