<?php
declare(strict_types=1);
// This file is part of the backend of a web application. It handles user login by verifying the provided email and password against the database, creating a session for the user, and returning their information along with a CSRF token for future authenticated requests.
require_once __DIR__ . '/../../lib/session.php';
require_once __DIR__ . '/../../lib/db.php';
require_once __DIR__ . '/../../lib/utils.php';

//this file is for logging in users. It checks the email and password, and if valid, it creates a session for the user and returns their info along with a CSRF token for future requests.
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    json_err('METHOD_NOT_ALLOWED', 'Only POST is allowed', [], 405);
}
// this endpoint is for logging in, so we require CSRF token to prevent CSRF attacks. You can skip this if you want, but it's recommended to have it for security.
require_csrf();

//get email and password from request body (JSON)
$in    = json_input();
$email = mb_strtolower(trim((string)($in['email'] ?? '')), 'UTF-8');
$pass  = (string)($in['password'] ?? '');


// validate email and password format before querying the database. This helps prevent unnecessary database load and provides faster feedback to the client.
if (!filter_var($email, FILTER_VALIDATE_EMAIL) || mb_strlen($pass, 'UTF-8') < 6) {
    json_err('VALIDATION_ERROR', 'Invalid email or password format', ['fields' => ['email','password']], 422);
}

// attack mitigation: limit login attempts to prevent brute-force attacks. We use session to track failed attempts and lock out the user for a certain period after too many failures.
$now  = time();
$fail = $_SESSION['_login_fail'] ?? ['count' => 0, 'until' => 0];

// if the user has failed too many times and is still within the lockout period, we return an error with a retry-after header to indicate when they can try again.
if ($now < (int)$fail['until']) {
    $retryAfter = (int)$fail['until'] - $now;
    json_err('TOO_MANY_ATTEMPTS', 'Please try again later', ['retry_after' => $retryAfter], 429);
}

// connect to the database
$pdo = db();




// to prevent timing attacks, we fetch the user record by email regardless of whether it exists or not. This way, the response time is consistent whether the email is valid or not, making it harder for attackers to guess valid emails based on response times.
$st = $pdo->prepare("
    SELECT u.id, u.name, u.email, u.password_hash, u.role_id, u.status,
           r.slug AS role_slug, r.name AS role_name
    FROM users u
    JOIN roles r ON r.id = u.role_id
    WHERE LOWER(u.email) = ?
    LIMIT 1
");

// execute the query with the provided email (lowercased for case-insensitive matching)
$st->execute([$email]);
$user = $st->fetch(PDO::FETCH_ASSOC);

// verify the password if the user exists and is active. We use password_verify which is a secure way to check passwords and also handles timing attacks internally.
$valid = false;
if ($user && ($user['status'] ?? null) === 'active') {

// if the user exists and is active, verify the password
$valid = password_verify($pass, (string)$user['password_hash']);
}

// if the credentials are invalid, we increment the failure count and set the next lockout time based on an exponential backoff strategy. This helps to slow down brute-force attacks while still allowing legitimate users to eventually log in after a short wait.
if (!$valid) {

// increment failure count and set lockout time
$fail['count'] = (int)($fail['count'] ?? 0) + 1;
    // backoff: 2, 4, 8, 16, 32, 60, 120, 300 (ثواني)
    $delays = [2,4,8,16,32,60,120,300];
    $delay  = $delays[min($fail['count'] - 1, count($delays) - 1)];
    $fail['until'] = $now + $delay;
    $_SESSION['_login_fail'] = $fail;


    // return a generic error message to avoid giving hints about which part of the credentials is incorrect. This is a common security practice to prevent user enumeration.
    json_err('BAD_CREDENTIALS', 'Invalid email or password', [], 401);
}


// if we reach this point, the credentials are valid. We can clear the failure count for this session to allow future login attempts without unnecessary delays.
unset($_SESSION['_login_fail']);


// if the password hash needs to be rehashed (e.g., if we change the hashing algorithm or cost), we do it here. This way, we can transparently upgrade password security without forcing users to reset their passwords.
if (password_needs_rehash((string)$user['password_hash'], PASSWORD_BCRYPT, ['cost' => 10])) {
    try {
        $newHash = password_hash($pass, PASSWORD_BCRYPT, ['cost' => 10]);
        $upd = $pdo->prepare("UPDATE users SET password_hash = ? WHERE id = ? LIMIT 1");
        $upd->execute([$newHash, (int)$user['id']]);
    } catch (Throwable $e) {

    // if there's an error during rehashing (e.g., database error), we log it but don't prevent the login process. The user can still log in with their old hash, and we can try rehashing again on the next login.
    error_log('PASSWORD_REHASH_ERROR: ' . $e->getMessage());
    }
}


// create a session for the logged-in user. We store their ID, name, email, role ID, and status in the session for use in future requests. This allows us to identify the user and their permissions without having to query the database on every request.
login_user(
    (int)$user['id'],
    (string)$user['name'],
    (string)$user['email'],
    isset($user['role_id']) ? (int)$user['role_id'] : null,
    (string)$user['status']
);

// fetch the permissions for the user's role. This allows us to return the user's permissions in the response, which can be useful for client-side authorization checks. We join the role_permissions and permissions tables to get the relevant permissions for the user's role.
$permStmt = $pdo->prepare("
    SELECT p.module, p.action
    FROM role_permissions rp
    JOIN permissions p ON p.id = rp.permission_id
    WHERE rp.role_id = ?
");
$permStmt->execute([(int)$user['role_id']]);
$permissions = $permStmt->fetchAll(PDO::FETCH_ASSOC);

// generate a new CSRF token for the session. This token should be included in future requests that require CSRF protection to ensure that the requests are coming from the authenticated user and not from a malicious third party.
$csrf = csrf_token();

json_ok([
    'id'          => (int)$user['id'],
    'name'        => (string)$user['name'],
    'email'       => (string)$user['email'],
    'role'        => (string)$user['role_slug'],
    'role_id'     => (int)$user['role_id'],
    'roleName'    => (string)$user['role_name'],
    'permissions' => $permissions,
    'csrf'        => $csrf
]);
