<?php
declare(strict_types=1);

$token = trim((string)($_GET['token'] ?? ''));

if ($token === '') {
    http_response_code(400);
    die('Invalid reset link');
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>SmartCo - Reset Password</title>

    <style>
        body {
            margin: 0;
            min-height: 100vh;
            display: flex;
            align-items: center;
            justify-content: center;
            font-family: Arial, sans-serif;
            background: linear-gradient(135deg, #07111f, #10213a);
            color: #ffffff;
        }

        .card {
            width: min(420px, 90vw);
            padding: 32px;
            border: 1px solid rgba(56, 189, 248, 0.5);
            border-radius: 18px;
            background: rgba(16, 33, 58, 0.95);
            box-shadow: 0 16px 45px rgba(0, 0, 0, 0.35);
        }

        h2 {
            margin-top: 0;
            color: #67e8f9;
        }

        p {
            color: #cbd5e1;
            line-height: 1.6;
        }

        label {
            display: block;
            margin: 18px 0 8px;
            font-weight: bold;
        }

        input {
            width: 100%;
            box-sizing: border-box;
            padding: 12px;
            color: #ffffff;
            background: #07111f;
            border: 1px solid #475569;
            border-radius: 9px;
        }

        button {
            width: 100%;
            margin-top: 24px;
            padding: 13px;
            color: #ffffff;
            font-weight: bold;
            cursor: pointer;
            background: linear-gradient(135deg, #2563eb, #38bdf8);
            border: 0;
            border-radius: 9px;
        }
    </style>
</head>

<body>
    <div class="card">
        <h2>Create a New Password</h2>

        <p>Please enter and confirm your new password.</p>

        <form method="POST" action="update-password.php">
            <input
                type="hidden"
                name="token"
                value="<?php echo htmlspecialchars($token, ENT_QUOTES, 'UTF-8'); ?>"
            >

            <label for="password">New Password</label>
            <input
                id="password"
                type="password"
                name="password"
                minlength="8"
                required
            >

            <label for="confirm_password">Confirm New Password</label>
            <input
                id="confirm_password"
                type="password"
                name="confirm_password"
                minlength="8"
                required
            >

            <button type="submit">Save New Password</button>
        </form>
    </div>
</body>
</html>