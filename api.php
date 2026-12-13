<?php
/**
 * Daily Planner JSON API.
 *
 *   GET  api.php?action=list&date=YYYY-MM-DD
 *   GET  api.php?action=summary&from=YYYY-MM-DD&to=YYYY-MM-DD
 *   POST api.php?action=add        (title, task_date, task_time?)
 *   POST api.php?action=update     (id, title, task_time?, task_date?)
 *   POST api.php?action=toggle     (id)
 *   POST api.php?action=next_day   (id)  moves the task to the following day
 *   POST api.php?action=delete     (id)
 *
 * Errors: {"error": "..."} with HTTP 400 (bad input) or 500 (server problem).
 */
declare(strict_types=1);

require_once __DIR__ . '/db.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

/** Input problem that is safe to show to the user (HTTP 400 by default). */
final class ApiException extends RuntimeException
{
    private int $status;

    public function __construct(string $message, int $status = 400)
    {
        parent::__construct($message);
        $this->status = $status;
    }

    public function getStatus(): int
    {
        return $this->status;
    }
}

function respond(array $payload, int $status = 200): void
{
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function fail(string $message, int $status = 400): void
{
    respond(['error' => $message], $status);
}

/* ---------------------------------------------------------------
 * Input helpers
 * ------------------------------------------------------------- */

function input_str(array $src, string $key): string
{
    return isset($src[$key]) && is_string($src[$key]) ? trim($src[$key]) : '';
}

function parse_date(string $value, string $field): string
{
    $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
    if ($date === false || $date->format('Y-m-d') !== $value) {
        throw new ApiException("$field must be a valid date (YYYY-MM-DD).");
    }
    return $value;
}

/** Empty string means "no time" and becomes NULL. */
function parse_time(string $value): ?string
{
    if ($value === '') {
        return null;
    }
    if (!preg_match('/^([01]\d|2[0-3]):[0-5]\d(:[0-5]\d)?$/', $value)) {
        throw new ApiException('task_time must be HH:MM.');
    }
    return strlen($value) === 5 ? $value . ':00' : $value;
}

function parse_title(array $src): string
{
    $title = input_str($src, 'title');
    if ($title === '') {
        throw new ApiException('Title is required.');
    }
    if (mb_strlen($title, 'UTF-8') > 255) {
        throw new ApiException('Title must be 255 characters or fewer.');
    }
    return $title;
}

function parse_id(array $src): int
{
    $id = filter_var($src['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if ($id === false) {
        throw new ApiException('A valid task id is required.');
    }
    return $id;
}

/* ---------------------------------------------------------------
 * Data helpers
 * ------------------------------------------------------------- */

function fetch_task(mysqli $db, int $id): ?array
{
    $stmt = $db->prepare('SELECT id, title, task_date, task_time, is_done FROM tasks WHERE id = ?');
    $stmt->bind_param('i', $id);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    return $row ?: null;
}

function require_task(mysqli $db, int $id): array
{
    $row = fetch_task($db, $id);
    if ($row === null) {
        throw new ApiException('Task not found.');
    }
    return $row;
}

/** Converts a DB row into the JSON shape the front end expects. */
function format_task(array $row): array
{
    return [
        'id'        => (int) $row['id'],
        'title'     => $row['title'],
        'task_date' => $row['task_date'],
        'task_time' => $row['task_time'] !== null ? substr($row['task_time'], 0, 5) : null,
        'is_done'   => (bool) (int) $row['is_done'],
    ];
}

/* ---------------------------------------------------------------
 * Actions
 * ------------------------------------------------------------- */

function action_list(mysqli $db, array $get): void
{
    $date = parse_date(input_str($get, 'date'), 'date');

    // Timed tasks first (in time order), then untimed tasks by creation order.
    $stmt = $db->prepare(
        'SELECT id, title, task_date, task_time, is_done
           FROM tasks
          WHERE task_date = ?
          ORDER BY (task_time IS NULL), task_time, id'
    );
    $stmt->bind_param('s', $date);
    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();

    respond([
        'date'  => $date,
        'tasks' => array_map('format_task', $rows),
    ]);
}

function action_summary(mysqli $db, array $get): void
{
    $from = parse_date(input_str($get, 'from'), 'from');
    $to   = parse_date(input_str($get, 'to'), 'to');

    if ($from > $to) {
        throw new ApiException('"from" must be on or before "to".');
    }
    $span = (new DateTimeImmutable($from))->diff(new DateTimeImmutable($to))->days;
    if ($span === false || $span > 366) {
        throw new ApiException('The date range must not exceed 366 days.');
    }

    $stmt = $db->prepare(
        'SELECT task_date, COUNT(*) AS open_count
           FROM tasks
          WHERE is_done = 0 AND task_date BETWEEN ? AND ?
          GROUP BY task_date
          ORDER BY task_date'
    );
    $stmt->bind_param('ss', $from, $to);
    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();

    $days = array_map(
        static fn (array $r): array => ['date' => $r['task_date'], 'open' => (int) $r['open_count']],
        $rows
    );

    respond(['from' => $from, 'to' => $to, 'days' => $days]);
}

function action_add(mysqli $db, array $post): void
{
    $title = parse_title($post);
    $date  = parse_date(input_str($post, 'task_date'), 'task_date');
    $time  = parse_time(input_str($post, 'task_time'));

    $stmt = $db->prepare('INSERT INTO tasks (title, task_date, task_time, is_done) VALUES (?, ?, ?, 0)');
    $stmt->bind_param('sss', $title, $date, $time);
    $stmt->execute();
    $id = (int) $db->insert_id;
    $stmt->close();

    respond(['task' => format_task(require_task($db, $id))]);
}

function action_update(mysqli $db, array $post): void
{
    $id      = parse_id($post);
    $current = require_task($db, $id);

    $title   = parse_title($post);
    $dateIn  = input_str($post, 'task_date');
    $date    = $dateIn === '' ? $current['task_date'] : parse_date($dateIn, 'task_date');
    $time    = parse_time(input_str($post, 'task_time')); // empty clears the time

    $stmt = $db->prepare('UPDATE tasks SET title = ?, task_date = ?, task_time = ? WHERE id = ?');
    $stmt->bind_param('sssi', $title, $date, $time, $id);
    $stmt->execute();
    $stmt->close();

    respond(['task' => format_task(require_task($db, $id))]);
}

function action_toggle(mysqli $db, array $post): void
{
    $id = parse_id($post);
    require_task($db, $id);

    $stmt = $db->prepare('UPDATE tasks SET is_done = NOT is_done WHERE id = ?');
    $stmt->bind_param('i', $id);
    $stmt->execute();
    $stmt->close();

    respond(['task' => format_task(require_task($db, $id))]);
}

function action_next_day(mysqli $db, array $post): void
{
    $id = parse_id($post);
    require_task($db, $id);

    $stmt = $db->prepare('UPDATE tasks SET task_date = DATE_ADD(task_date, INTERVAL 1 DAY) WHERE id = ?');
    $stmt->bind_param('i', $id);
    $stmt->execute();
    $stmt->close();

    respond(['task' => format_task(require_task($db, $id))]);
}

function action_delete(mysqli $db, array $post): void
{
    $id = parse_id($post);
    require_task($db, $id);

    $stmt = $db->prepare('DELETE FROM tasks WHERE id = ?');
    $stmt->bind_param('i', $id);
    $stmt->execute();
    $stmt->close();

    respond(['ok' => true, 'id' => $id]);
}

/* ---------------------------------------------------------------
 * Dispatch
 * ------------------------------------------------------------- */

try {
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    $action = input_str($_GET, 'action');

    $readActions  = ['list', 'summary'];
    $writeActions = ['add', 'update', 'toggle', 'next_day', 'delete'];

    if (in_array($action, $readActions, true)) {
        if ($method !== 'GET') {
            throw new ApiException("Action '$action' requires GET.");
        }
        $src = $_GET;
    } elseif (in_array($action, $writeActions, true)) {
        if ($method !== 'POST') {
            throw new ApiException("Action '$action' requires POST.");
        }
        $src = $_POST;
    } else {
        throw new ApiException('Unknown or missing action.');
    }

    $db = db_connect();

    match ($action) {
        'list'     => action_list($db, $src),
        'summary'  => action_summary($db, $src),
        'add'      => action_add($db, $src),
        'update'   => action_update($db, $src),
        'toggle'   => action_toggle($db, $src),
        'next_day' => action_next_day($db, $src),
        'delete'   => action_delete($db, $src),
    };
} catch (ApiException $e) {
    fail($e->getMessage(), $e->getStatus());
} catch (Throwable $e) {
    error_log('[daily-planner] ' . $e->getMessage());
    fail('Server error. Please try again.', 500);
}
