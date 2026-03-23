<?php
declare(strict_types=1);
require_once __DIR__ . '/config.php';

start_session();
$action = (string)param('action', '');

try {
  if (method() === 'POST') {
    require_csrf();
  }

  if ($action === 'signup') {
    require_post();

    $full = trim((string)param('full_name', ''));
    $email = normalize_email((string)param('email', ''));
    $pass = (string)param('password', '');
    $phone = trim((string)param('phone', ''));
    $type = (string)param('user_type', 'renter');
    $bio = trim((string)param('bio', ''));
    $location = trim((string)param('location', 'Kathmandu'));

    if (strlen($full) < 2) json_out(['ok' => false, 'error' => 'Full name is required.'], 422);
    if (!preg_match('/^[A-Za-z\s\'\.-]+$/', $full)) {
      json_out(['ok' => false, 'error' => 'Full name can only contain letters and basic punctuation.'], 422);
    }
    if (!$email || !filter_var($email, FILTER_VALIDATE_EMAIL)) json_out(['ok' => false, 'error' => 'Valid email is required.'], 422);
    if (strlen($pass) < 6) json_out(['ok' => false, 'error' => 'Password must be at least 6 characters.'], 422);
    if ($phone !== '' && !preg_match('/^[0-9]{7,15}$/', $phone)) {
      json_out(['ok' => false, 'error' => 'Phone number must contain 7–15 digits only.'], 422);
    }
    if (!in_array($type, ['renter','landlord'], true)) $type = 'renter';
    $hash = password_hash($pass, PASSWORD_DEFAULT);

    $st = pdo()->prepare('INSERT INTO users (full_name, email, password_hash, phone, user_type, bio, location, profile_picture, email_verified, email_verify_token)
                          VALUES (?, ?, ?, ?, ?, ?, ?, NULL, 1, NULL)');
    $st->execute([$full, $email, $hash, $phone ?: null, $type, $bio ?: null, $location ?: null]);

    json_out([
      'ok' => true,
      'message' => 'Signup successful. Your account is ready to use.'
    ]);
  }

  json_out(['ok' => false, 'error' => 'Unknown action.'], 400);
} catch (PDOException $e) {
  // Duplicate email
  if ((int)($e->errorInfo[1] ?? 0) === 1062) {
    json_out(['ok' => false, 'error' => 'Email already exists. Please login instead.'], 409);
  }
  json_out(['ok' => false, 'error' => 'Server error. Please try again.'], 500);
} catch (Throwable $e) {
  json_out(['ok' => false, 'error' => 'Server error. Please try again.'], 500);
}

