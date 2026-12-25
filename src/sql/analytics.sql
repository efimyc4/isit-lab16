-- @query types
SELECT type,COUNT(*) AS total FROM events WHERE details->>'synthetic'='true' GROUP BY type ORDER BY total DESC;
-- @query users
SELECT u.name,COUNT(*) AS total FROM events e JOIN users u ON u.id=e.user_id WHERE e.details->>'synthetic'='true' GROUP BY u.id,u.name ORDER BY total DESC;
-- @query days
SELECT occurred_at::date AS day,COUNT(*) AS total,COUNT(*) FILTER(WHERE type='server_error') AS errors FROM events WHERE details->>'synthetic'='true' GROUP BY day ORDER BY day;
-- @query hours
SELECT EXTRACT(HOUR FROM occurred_at)::int AS hour,COUNT(*) AS total FROM events WHERE details->>'synthetic'='true' GROUP BY hour ORDER BY total DESC;
-- @query weekdays
SELECT CASE WHEN EXTRACT(ISODOW FROM occurred_at)<6 THEN 'weekday' ELSE 'weekend' END AS period,COUNT(*) AS total,COUNT(DISTINCT occurred_at::date) AS days,ROUND(COUNT(*)::numeric/COUNT(DISTINCT occurred_at::date),2) AS per_day FROM events WHERE details->>'synthetic'='true' GROUP BY period;
-- @query errors
SELECT COUNT(*) AS all_events,COUNT(*) FILTER(WHERE type='server_error') AS errors,ROUND(100.0*COUNT(*) FILTER(WHERE type='server_error')/NULLIF(COUNT(*),0),2) AS percent FROM events WHERE details->>'synthetic'='true';
-- @query changed_attendance
SELECT details->>'lesson_id' AS lesson_id,COUNT(*) AS changes FROM events WHERE type='attendance_updated' AND details->>'synthetic'='true' GROUP BY lesson_id ORDER BY changes DESC;
