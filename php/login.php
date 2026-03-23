<?php
declare(strict_types=1);
require_once __DIR__ . '/config.php';

start_session();

$action = (string)param('action', '');

try {
  if (method() === 'POST') {
    require_csrf();
  }

  if ($action === 'logout') {
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
      $p = session_get_cookie_params();
      setcookie(session_name(), '', time() - 42000, $p['path'], $p['domain'], (bool)$p['secure'], (bool)$p['httponly']);
    }
    session_destroy();
    json_out(['ok' => true]);
  }

  if ($action === 'login') {
    require_post();
    $email = normalize_email((string)param('email', ''));
    $pass = (string)param('password', '');
    if (!$email || !filter_var($email, FILTER_VALIDATE_EMAIL)) json_out(['ok' => false, 'error' => 'Please enter a valid email.'], 422);
    if (strlen($pass) < 6) json_out(['ok' => false, 'error' => 'Password is too short.'], 422);

    $st = pdo()->prepare('SELECT id, full_name, email, password_hash, user_type, email_verified FROM users WHERE email = ? LIMIT 1');
    $st->execute([$email]);
    $u = $st->fetch();
    if (!$u || !password_verify($pass, (string)$u['password_hash'])) {
      json_out(['ok' => false, 'error' => 'Invalid email or password.'], 401);
    }

    session_regenerate_id(true);
    $_SESSION['uid'] = (int)$u['id'];
    $_SESSION['full_name'] = (string)$u['full_name'];
    $_SESSION['email'] = (string)$u['email'];
    $_SESSION['user_type'] = (string)$u['user_type'];

    $redirect = 'search.html';
    if ($_SESSION['user_type'] === 'landlord') $redirect = 'dashboard.html';
    if ($_SESSION['user_type'] === 'admin') $redirect = 'admin.html';

    json_out(['ok' => true, 'me' => auth_user(), 'redirect' => $redirect]);
  }

  if ($action === 'forgot') {
    require_post();
    $email = normalize_email((string)param('email', ''));
    if (!$email || !filter_var($email, FILTER_VALIDATE_EMAIL)) json_out(['ok' => false, 'error' => 'Please enter a valid email.'], 422);

    $st = pdo()->prepare('SELECT id FROM users WHERE email = ? LIMIT 1');
    $st->execute([$email]);
    $u = $st->fetch();
    if ($u) {
      $token = random_token(16);
      $expires = (new DateTimeImmutable('now'))->modify('+30 minutes')->format('Y-m-d H:i:s');
      $up = pdo()->prepare('UPDATE users SET reset_token = ?, reset_expires_at = ? WHERE id = ?');
      $up->execute([$token, $expires, (int)$u['id']]);
      $link = 'login.html?reset=' . urlencode($token);
      json_out(['ok' => true, 'message' => 'Reset link generated (simulation).', 'reset_link' => $link]);
    }
    json_out(['ok' => true, 'message' => 'If that email exists, a reset link was generated.']);
  }

  if ($action === 'reset') {
    require_post();
    $token = (string)param('token', '');
    $newPass = (string)param('new_password', '');
    if (!$token || strlen($token) < 10) json_out(['ok' => false, 'error' => 'Invalid reset token.'], 422);
    if (strlen($newPass) < 6) json_out(['ok' => false, 'error' => 'Password must be at least 6 characters.'], 422);

    $st = pdo()->prepare('SELECT id, reset_expires_at FROM users WHERE reset_token = ? LIMIT 1');
    $st->execute([$token]);
    $u = $st->fetch();
    if (!$u) json_out(['ok' => false, 'error' => 'Reset token not found.'], 404);
    $exp = $u['reset_expires_at'] ? new DateTimeImmutable((string)$u['reset_expires_at']) : null;
    if (!$exp || $exp < new DateTimeImmutable('now')) json_out(['ok' => false, 'error' => 'Reset token expired.'], 410);

    $hash = password_hash($newPass, PASSWORD_DEFAULT);
    $up = pdo()->prepare('UPDATE users SET password_hash = ?, reset_token = NULL, reset_expires_at = NULL WHERE id = ?');
    $up->execute([$hash, (int)$u['id']]);
    json_out(['ok' => true, 'message' => 'Password updated. You can login now.']);
  }

  json_out(['ok' => false, 'error' => 'Unknown action.'], 400);
} catch (Throwable $e) {
  json_out(['ok' => false, 'error' => 'Server error. Please try again.'], 500);
}

