<?php
declare(strict_types=1);

const DB_HOST = '127.0.0.1';
const DB_NAME = 'roomchha';
const DB_USER = 'root';
const DB_PASS = '';
const DB_CHARSET = 'utf8mb4';

// --- UPLOADS ---
const UPLOAD_DIR = __DIR__ . '/../uploads';
const UPLOAD_URL_PREFIX = 'uploads/';
const MAX_UPLOAD_BYTES = 5_000_000; // 5MB
const ALLOWED_IMAGE_MIME = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];

// --- SECURITY ---
const CSRF_HEADER = 'HTTP_X_CSRF_TOKEN';
const SESSION_NAME = 'roomchha_sid';

mysqli_report(MYSQLI_REPORT_OFF);

function pdo(): PDO {
  static $pdo = null;
  if ($pdo instanceof PDO) return $pdo;

  $dsn = 'mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=' . DB_CHARSET;
  $pdo = new PDO($dsn, DB_USER, DB_PASS, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES => false,
  ]);
  return $pdo;
}

function start_session(): void {
  if (session_status() === PHP_SESSION_ACTIVE) return;

  $secure = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off');
  session_name(SESSION_NAME);
  session_set_cookie_params([
    'lifetime' => 0,
    'path' => '/',
    'domain' => '',
    'secure' => $secure,
    'httponly' => true,
    'samesite' => 'Lax',
  ]);
  session_start();

  if (!isset($_SESSION['__init'])) {
    $_SESSION['__init'] = time();
    session_regenerate_id(true);
  }
}

function json_out(array $data, int $status = 200): void {
  http_response_code($status);
  header('Content-Type: application/json; charset=utf-8');
  header('Cache-Control: no-store, max-age=0');
  echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
  exit;
}

function method(): string {
  return strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
}

function param(string $key, $default = null) {
  if (isset($_POST[$key])) return is_string($_POST[$key]) ? trim($_POST[$key]) : $_POST[$key];
  if (isset($_GET[$key])) return is_string($_GET[$key]) ? trim($_GET[$key]) : $_GET[$key];
  return $default;
}

function require_post(): void {
  if (method() !== 'POST') json_out(['ok' => false, 'error' => 'POST required'], 405);
}

function csrf_token(): string {
  start_session();
  if (empty($_SESSION['csrf'])) {
    $_SESSION['csrf'] = bin2hex(random_bytes(32));
  }
  return (string)$_SESSION['csrf'];
}

function require_csrf(): void {
  start_session();
  $token = $_SERVER[CSRF_HEADER] ?? '';
  if (!$token || !hash_equals((string)($_SESSION['csrf'] ?? ''), (string)$token)) {
    json_out(['ok' => false, 'error' => 'Invalid CSRF token'], 403);
  }
}

function auth_user(): ?array {
  start_session();
  if (empty($_SESSION['uid'])) return null;
  return [
    'id' => (int)$_SESSION['uid'],
    'full_name' => (string)($_SESSION['full_name'] ?? ''),
    'email' => (string)($_SESSION['email'] ?? ''),
    'user_type' => (string)($_SESSION['user_type'] ?? 'renter'),
  ];
}

function require_login(): array {
  $u = auth_user();
  if (!$u) json_out(['ok' => false, 'error' => 'Login required'], 401);
  return $u;
}

function require_admin(): array {
  $u = require_login();
  if (($u['user_type'] ?? '') !== 'admin') json_out(['ok' => false, 'error' => 'Admin only'], 403);
  return $u;
}

function require_landlord(): array {
  $u = require_login();
  if (($u['user_type'] ?? '') !== 'landlord') json_out(['ok' => false, 'error' => 'Landlord only'], 403);
  return $u;
}

function normalize_email(string $email): string {
  return strtolower(trim($email));
}

function random_token(int $bytes = 32): string {
  return bin2hex(random_bytes($bytes));
}

function safe_int($v, int $default = 0): int {
  if ($v === null || $v === '') return $default;
  if (is_numeric($v)) return (int)$v;
  return $default;
}

function safe_bool($v): int {
  if ($v === true || $v === 1 || $v === '1' || $v === 'true' || $v === 'on') return 1;
  return 0;
}

function upload_image(string $field): ?string {
  if (empty($_FILES[$field]) || !is_array($_FILES[$field])) return null;
  $f = $_FILES[$field];
  if (($f['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) return null;
  if (($f['error'] ?? 0) !== UPLOAD_ERR_OK) return null;
  if (($f['size'] ?? 0) > MAX_UPLOAD_BYTES) return null;

  $tmp = (string)($f['tmp_name'] ?? '');
  if (!$tmp || !is_uploaded_file($tmp)) return null;

  $mime = mime_content_type($tmp) ?: '';
  if (!isset(ALLOWED_IMAGE_MIME[$mime])) return null;

  if (!is_dir(UPLOAD_DIR)) @mkdir(UPLOAD_DIR, 0755, true);
  $ext = ALLOWED_IMAGE_MIME[$mime];
  $name = 'img_' . date('Ymd_His') . '_' . bin2hex(random_bytes(6)) . '.' . $ext;
  $dest = UPLOAD_DIR . '/' . $name;
  if (!move_uploaded_file($tmp, $dest)) return null;
  return UPLOAD_URL_PREFIX . $name;
}

function upload_multiple_images(string $field, int $max = 5): array {
  if (empty($_FILES[$field])) return [];
  $files = $_FILES[$field];
  if (!is_array($files) || empty($files['name']) || !is_array($files['name'])) return [];

  $out = [];
  $count = min(count($files['name']), $max);
  for ($i = 0; $i < $count; $i++) {
    if (($files['error'][$i] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) continue;
    if (($files['size'][$i] ?? 0) > MAX_UPLOAD_BYTES) continue;
    $tmp = (string)($files['tmp_name'][$i] ?? '');
    if (!$tmp || !is_uploaded_file($tmp)) continue;
    $mime = mime_content_type($tmp) ?: '';
    if (!isset(ALLOWED_IMAGE_MIME[$mime])) continue;

    if (!is_dir(UPLOAD_DIR)) @mkdir(UPLOAD_DIR, 0755, true);
    $ext = ALLOWED_IMAGE_MIME[$mime];
    $name = 'room_' . date('Ymd_His') . '_' . bin2hex(random_bytes(6)) . '.' . $ext;
    $dest = UPLOAD_DIR . '/' . $name;
    if (!move_uploaded_file($tmp, $dest)) continue;
    $out[] = UPLOAD_URL_PREFIX . $name;
  }
  return $out;
}

