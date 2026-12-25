<?php
use App\Controllers\Api\AttendanceController;
use App\Controllers\Api\AuthController;
use App\Controllers\HomeController;

$router->get('/', [HomeController::class, 'index']);
$router->post('/api/auth/login', [AuthController::class, 'login']);
$router->get('/api/auth/me', [AuthController::class, 'me']);
$router->post('/api/auth/logout', [AuthController::class, 'logout']);

$router->get('/api/lessons', [AttendanceController::class, 'lessons']);
$router->get('/api/lessons/{id}', [AttendanceController::class, 'lesson']);
$router->get('/api/lessons/{id}/attendance', [AttendanceController::class, 'roster']);
$router->post('/api/lessons/{id}/attendance', [AttendanceController::class, 'store']);
$router->get('/api/lessons/{id}/attendance/{student}', [AttendanceController::class, 'show']);
$router->put('/api/lessons/{id}/attendance/{student}', [AttendanceController::class, 'update']);
$router->patch('/api/lessons/{id}/attendance/{student}', [AttendanceController::class, 'update']);
$router->delete('/api/lessons/{id}/attendance/{student}', [AttendanceController::class, 'destroy']);
$router->get('/api/attendance', [AttendanceController::class, 'index']);
$router->get('/api/me/attendance', [AttendanceController::class, 'mine']);
$router->get('/api/reports/attendance', [AttendanceController::class, 'report']);

$router->post('/api/reports', [App\Controllers\Api\ReportApiController::class, 'create']);
$router->get('/api/reports/{id}', [App\Controllers\Api\ReportApiController::class, 'show']);
$router->get('/api/reports/{id}/download', [App\Controllers\Api\ReportApiController::class, 'download']);
$router->get('/api/notifications', [App\Controllers\Api\NotificationApiController::class, 'index']);
$router->get('/api/queue/stats', [App\Controllers\Api\QueueApiController::class, 'stats']);

$router->get('/api/events', [App\Controllers\Api\EventApiController::class, 'index']);

$router->get('/api/search',[App\Controllers\Api\SearchApiController::class,'index']);
$router->post('/api/attendance/{id}/ai/summary', [App\Controllers\Api\AiApiController::class, 'summary']);
$router->post('/api/attendance/{id}/ai/classify', [App\Controllers\Api\AiApiController::class, 'classify']);
$router->post('/api/ai/describe', [App\Controllers\Api\AiApiController::class, 'describe']);
$router->post('/api/ai/ask', [App\Controllers\Api\AiApiController::class, 'ask']);
$router->post('/api/lessons/{id}/ai/summary', [App\Controllers\Api\AiApiController::class, 'createLessonSummary']);
$router->get('/api/ai/jobs/{id}', [App\Controllers\Api\AiApiController::class, 'showJob']);
$router->get('/api/ai/status', [App\Controllers\Api\AiApiController::class, 'status']);
