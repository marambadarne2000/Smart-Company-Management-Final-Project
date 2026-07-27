<?php
declare(strict_types=1);

/**
 * Admin -> Employee monthly attendance
 *
 * Official shifts:
 * Morning Shift: 07:00-15:00
 * Evening Shift: 15:00-23:00
 *
 * Overtime:
 * First two overtime hours per work day: 125%
 * Additional overtime hours on that day: 150%
 *
 * GET params:
 * user_id (int, required)
 * year    (int, optional)
 * month   (int, optional)
 */

$ROOT = realpath(__DIR__ . '/../../..');
if ($ROOT === false || !is_dir($ROOT)) {
  $ROOT = 'C:\\xampp\\htdocs\\backend';
}

function require_once_safe(string $path): void {
  if (!is_file($path)) {
    header('Content-Type: application/json; charset=utf-8');
    http_response_code(500);

    echo json_encode([
      'ok' => false,
      'error' => [
        'code' => 'BOOTSTRAP_MISSING',
        'message' => "Missing required file: $path",
      ]
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

    exit;
  }

  require_once $path;
}

if (!function_exists('cors_send_headers')) {
  function cors_send_headers(): void {
    $origin = $_SERVER['HTTP_ORIGIN'] ?? '';

    $allowed = [
      'http://localhost:4200',
      'http://127.0.0.1:4200',
    ];

    if ($origin && in_array($origin, $allowed, true)) {
      header("Access-Control-Allow-Origin: {$origin}");
      header('Vary: Origin');
      header('Access-Control-Allow-Credentials: true');
    } else {
      header('Access-Control-Allow-Origin: *');
    }

    header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
    header('Access-Control-Allow-Headers: Content-Type, Authorization, X-CSRF-Token');
  }
}

if (!function_exists('cors_send_preflight')) {
  function cors_send_preflight(): void {
    cors_send_headers();
    http_response_code(204);
    exit;
  }
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'OPTIONS') {
  cors_send_preflight();
}

cors_send_headers();

require_once_safe($ROOT . '/lib/utils.php');
require_once_safe($ROOT . '/lib/session.php');
require_once_safe($ROOT . '/lib/db.php');
require_once_safe($ROOT . '/lib/authz_db.php');

if (session_status() !== PHP_SESSION_ACTIVE) {
  @session_start();
}

if (!function_exists('current_user_id')) {
  function current_user_id(): ?int {
    if (isset($_SESSION['user_id'])) {
      return (int)$_SESSION['user_id'];
    }

    if (isset($_SESSION['user']['id'])) {
      return (int)$_SESSION['user']['id'];
    }

    return null;
  }
}

if (!function_exists('require_auth')) {
  function require_auth(): void {
    if (!current_user_id()) {
      json_err('UNAUTHORIZED', 'Not logged in', (object)[], 401);
    }
  }
}

if (!function_exists('require_permission')) {
  function require_permission(string $module, string $action): void {
    $uid = current_user_id();

    if (!$uid) {
      json_err('UNAUTHORIZED', 'Not logged in', (object)[], 401);
    }

    try {
      $pdo = db();

      $st = $pdo->prepare("
        SELECT r.slug
        FROM users u
        JOIN roles r ON r.id = u.role_id
        WHERE u.id = ?
        LIMIT 1
      ");

      $st->execute([$uid]);
      $slug = (string)$st->fetchColumn();

      if ($slug === 'admin') {
        return;
      }

      $st2 = $pdo->prepare("
        SELECT 1
        FROM users u
        JOIN role_permissions rp ON rp.role_id = u.role_id
        JOIN permissions p ON p.id = rp.permission_id
        WHERE u.id = ? AND p.module = ? AND p.action = ?
        LIMIT 1
      ");

      $st2->execute([$uid, strtolower($module), strtolower($action)]);

      if (!$st2->fetchColumn()) {
        json_err('FORBIDDEN', "Permission '{$module}:{$action}' denied", (object)[], 403);
      }
    } catch (Throwable $e) {
      error_log('AUTHZ_ERROR: ' . $e->getMessage());
      json_err('AUTHZ_ERROR', 'Authorization check failed', (object)[], 500);
    }
  }
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
  json_err('METHOD_NOT_ALLOWED', 'Only GET is allowed', null, 405);
}

require_auth();
require_permission('users', 'read');

$pdo = db();
$uid = current_user_id();

$roleStmt = $pdo->prepare("
  SELECT r.slug
  FROM users u
  JOIN roles r ON r.id = u.role_id
  WHERE u.id = ?
  LIMIT 1
");

$roleStmt->execute([$uid]);

if ((string)$roleStmt->fetchColumn() !== 'admin') {
  json_err('FORBIDDEN', 'Admins only', null, 403);
}

$userId = isset($_GET['user_id']) ? (int)$_GET['user_id'] : 0;
$year = isset($_GET['year']) ? max(1970, (int)$_GET['year']) : (int)date('Y');
$month = isset($_GET['month']) ? (int)$_GET['month'] : (int)date('n');

if ($month < 1 || $month > 12) {
  $month = (int)date('n');
}

if ($userId <= 0) {
  json_err('BAD_INPUT', 'user_id is required', null, 422);
}

$start = sprintf('%04d-%02d-01 00:00:00', $year, $month);
$end = date('Y-m-d H:i:s', strtotime("$start +1 month"));

$hasWorkSessions = false;

try {
  $pdo->query("SELECT 1 FROM work_sessions LIMIT 1");
  $hasWorkSessions = true;
} catch (Throwable $e) {
  $hasWorkSessions = false;
}

$hourlyRate = 0.0;

try {
  $stRate = $pdo->prepare("
    SELECT hourly_rate
    FROM users
    WHERE id = ?
    LIMIT 1
  ");

  $stRate->execute([$userId]);
  $hourlyRate = (float)($stRate->fetchColumn() ?: 0);
} catch (Throwable $e) {
  $hourlyRate = 0.0;
}

$rows = [];
$regularHours = 0.0;
$overtime125Hours = 0.0;
$overtime150Hours = 0.0;

if ($hasWorkSessions) {
  $sessionsSql = "
    SELECT started_at, ended_at
    FROM work_sessions
    WHERE user_id = :user_id
      AND started_at >= :month_start
      AND started_at < :month_end
    ORDER BY started_at ASC
  ";

  try {
    $sessionsStmt = $pdo->prepare($sessionsSql);

    $sessionsStmt->execute([
      ':user_id' => $userId,
      ':month_start' => $start,
      ':month_end' => $end,
    ]);

    $sessions = $sessionsStmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    $segments = [];

    $addSegment = static function (
      array &$segments,
      string $date,
      string $dayName,
      string $type,
      DateTimeImmutable $from,
      DateTimeImmutable $to
    ): void {
      if ($to <= $from) {
        return;
      }

      $segments[] = [
        'date' => $date,
        'day_name' => $dayName,
        'type' => $type,
        'first_start' => $from,
        'last_end' => $to,
      ];
    };

    foreach ($sessions as $session) {
      if (empty($session['started_at'])) {
        continue;
      }

      $login = new DateTimeImmutable((string)$session['started_at']);

      $logout = !empty($session['ended_at'])
        ? new DateTimeImmutable((string)$session['ended_at'])
        : new DateTimeImmutable('now');

      $workDate = $login->format('Y-m-d');
      $dayName = $login->format('l');

      $morningStart = new DateTimeImmutable($workDate . ' 07:00:00');
      $morningEnd = new DateTimeImmutable($workDate . ' 15:00:00');
      $eveningEnd = new DateTimeImmutable($workDate . ' 23:00:00');

      $midnight = new DateTimeImmutable(
        $login->modify('+1 day')->format('Y-m-d') . ' 00:00:00'
      );

      /*
       * A forgotten Logout cannot create attendance for later days.
       * The session is only counted until midnight of its original day.
       */
      $endTime = ($logout < $midnight) ? $logout : $midnight;

      if ($endTime <= $login) {
        continue;
      }

      /*
       * Any login before 15:00 belongs to Morning Shift.
       * Time after 15:00 is overtime.
       */
      if ($login < $morningEnd) {
        $regularStart = ($login > $morningStart) ? $login : $morningStart;
        $regularEnd = ($endTime < $morningEnd) ? $endTime : $morningEnd;

        $addSegment(
          $segments,
          $workDate,
          $dayName,
          'regular_morning',
          $regularStart,
          $regularEnd
        );

        if ($endTime > $morningEnd) {
          $addSegment(
            $segments,
            $workDate,
            $dayName,
            'overtime',
            $morningEnd,
            $endTime
          );
        }

        continue;
      }

      /*
       * Any login from 15:00 until 23:00 belongs to Evening Shift.
       * Time after 23:00 is overtime.
       */
      if ($login < $eveningEnd) {
        $regularEnd = ($endTime < $eveningEnd) ? $endTime : $eveningEnd;

        $addSegment(
          $segments,
          $workDate,
          $dayName,
          'regular_evening',
          $login,
          $regularEnd
        );

        if ($endTime > $eveningEnd) {
          $addSegment(
            $segments,
            $workDate,
            $dayName,
            'overtime',
            $eveningEnd,
            $endTime
          );
        }

        continue;
      }

      /*
       * Login after 23:00 is overtime only.
       */
      $addSegment(
        $segments,
        $workDate,
        $dayName,
        'overtime',
        $login,
        $endTime
      );
    }

    usort($segments, static function (array $a, array $b): int {
      return $a['first_start'] <=> $b['first_start'];
    });

    /*
     * First two overtime hours of each individual work day are 125%.
     * Any overtime after those two hours is 150%.
     */
    $dailyOvertimeSeconds = [];

    foreach ($segments as $segment) {
      /** @var DateTimeImmutable $from */
      $from = $segment['first_start'];

      /** @var DateTimeImmutable $to */
      $to = $segment['last_end'];

      $seconds = $to->getTimestamp() - $from->getTimestamp();

      if ($seconds <= 0) {
        continue;
      }

      if ($segment['type'] === 'regular_morning') {
        $hours = round($seconds / 3600, 2);
        $regularHours += $hours;

        $rows[] = [
          'date' => $segment['date'],
          'day_name' => $segment['day_name'],
          'shift' => 'Morning Shift',
          'first_start' => $from->format('Y-m-d H:i:s'),
          'last_end' => $to->format('Y-m-d H:i:s'),
          'hours' => $hours,
        ];

        continue;
      }

      if ($segment['type'] === 'regular_evening') {
        $hours = round($seconds / 3600, 2);
        $regularHours += $hours;

        $rows[] = [
          'date' => $segment['date'],
          'day_name' => $segment['day_name'],
          'shift' => 'Evening Shift',
          'first_start' => $from->format('Y-m-d H:i:s'),
          'last_end' => $to->format('Y-m-d H:i:s'),
          'hours' => $hours,
        ];

        continue;
      }

      $date = (string)$segment['date'];
      $alreadyUsed = $dailyOvertimeSeconds[$date] ?? 0;

      $secondsAt125 = max(0, min($seconds, 7200 - $alreadyUsed));

      if ($secondsAt125 > 0) {
        $partEnd = $from->modify('+' . $secondsAt125 . ' seconds');
        $hours = round($secondsAt125 / 3600, 2);

        $overtime125Hours += $hours;

        $rows[] = [
          'date' => $date,
          'day_name' => $segment['day_name'],
          'shift' => 'Overtime 125%',
          'first_start' => $from->format('Y-m-d H:i:s'),
          'last_end' => $partEnd->format('Y-m-d H:i:s'),
          'hours' => $hours,
        ];

        $from = $partEnd;
      }

      $secondsAt150 = $seconds - $secondsAt125;

      if ($secondsAt150 > 0) {
        $hours = round($secondsAt150 / 3600, 2);

        $overtime150Hours += $hours;

        $rows[] = [
          'date' => $date,
          'day_name' => $segment['day_name'],
          'shift' => 'Overtime 150%',
          'first_start' => $from->format('Y-m-d H:i:s'),
          'last_end' => $to->format('Y-m-d H:i:s'),
          'hours' => $hours,
        ];
      }

      $dailyOvertimeSeconds[$date] = $alreadyUsed + $seconds;
    }
  } catch (Throwable $e) {
    error_log('ATTENDANCE_QUERY_ERROR: ' . $e->getMessage());
    json_err('DB_QUERY_ERROR', 'Failed to load attendance', null, 500);
  }
}

$totalHours = round(
  $regularHours + $overtime125Hours + $overtime150Hours,
  2
);

$workedDates = [];

foreach ($rows as $row) {
  if ((float)$row['hours'] > 0) {
    $workedDates[(string)$row['date']] = true;
  }
}

$totalDays = count($workedDates);

$regularPay = round($regularHours * $hourlyRate, 2);
$overtime125Pay = round($overtime125Hours * $hourlyRate * 1.25, 2);
$overtime150Pay = round($overtime150Hours * $hourlyRate * 1.50, 2);

$estimatedPay = round(
  $regularPay + $overtime125Pay + $overtime150Pay,
  2
);

json_ok([
  'rows' => $rows,
  'summary' => [
    'total_days' => $totalDays,
    'total_hours' => $totalHours,
    'regular_hours' => round($regularHours, 2),
    'overtime_125_hours' => round($overtime125Hours, 2),
    'overtime_150_hours' => round($overtime150Hours, 2),
    'hourly_rate' => round($hourlyRate, 2),
    'regular_pay' => $regularPay,
    'overtime_125_pay' => $overtime125Pay,
    'overtime_150_pay' => $overtime150Pay,
    'estimated_pay' => $estimatedPay,
    'month' => $month,
    'year' => $year,
  ]
], [
  'has_work_sessions' => $hasWorkSessions,
]);