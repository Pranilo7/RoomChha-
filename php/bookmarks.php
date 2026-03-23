<?php
declare(strict_types=1);
require_once __DIR__ . '/config.php';

start_session();
$pdo = pdo();
$action = (string)param('action', '');

// Ensure bookmarks table exists (safe to run multiple times)
try {
  $pdo->exec('
    CREATE TABLE IF NOT EXISTS bookmarks (
      id INT UNSIGNED NOT NULL AUTO_INCREMENT,
      user_id INT UNSIGNED NOT NULL,
      room_id INT UNSIGNED NOT NULL,
      created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
      PRIMARY KEY (id),
      UNIQUE KEY uq_bookmarks_user_room (user_id, room_id),
      KEY idx_bookmarks_user (user_id),
      CONSTRAINT fk_bookmarks_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
      CONSTRAINT fk_bookmarks_room FOREIGN KEY (room_id) REFERENCES rooms(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
  ');
} catch (Throwable $e) {
  // If table creation fails, respond with a clear error
  json_out(['ok' => false, 'error' => 'Bookmark storage is not available. Please check database setup.'], 500);
}

try {
  if ($action === 'list') {
    $me = require_login();
    $st = $pdo->prepare('
      SELECT b.room_id, b.created_at,
        r.id, r.title, r.rent_npr, r.location, r.area, r.size_sqft, r.roommates_allowed,
        (SELECT ri.image_url FROM room_images ri WHERE ri.room_id = r.id ORDER BY ri.sort_order ASC, ri.id ASC LIMIT 1) AS cover_image,
        (SELECT AVG(c.rating) FROM comments c WHERE c.room_id = r.id) AS avg_rating,
        (SELECT COUNT(*) FROM comments c WHERE c.room_id = r.id) AS rating_count
      FROM bookmarks b
      JOIN rooms r ON r.id = b.room_id AND r.status = "approved"
      WHERE b.user_id = ?
      ORDER BY b.created_at DESC
      LIMIT 100
    ');
    $st->execute([(int)$me['id']]);
    $rooms = [];
    foreach ($st->fetchAll() as $row) {
      $rooms[] = [
        'id' => (int)$row['id'],
        'title' => (string)$row['title'],
        'rent_npr' => (int)$row['rent_npr'],
        'location' => (string)$row['location'],
        'area' => (string)$row['area'],
        'size_sqft' => $row['size_sqft'] !== null ? (int)$row['size_sqft'] : null,
        'roommates_allowed' => (int)$row['roommates_allowed'],
        'cover_image' => (string)($row['cover_image'] ?? ''),
        'avg_rating' => $row['avg_rating'] !== null ? (float)$row['avg_rating'] : null,
        'rating_count' => (int)($row['rating_count'] ?? 0),
      ];
    }
    json_out(['ok' => true, 'rooms' => $rooms]);
  }

  if ($action === 'add') {
    require_post();
    require_csrf();
    $me = require_login();
    $roomId = safe_int(param('room_id', 0));
    if (!$roomId) json_out(['ok' => false, 'error' => 'Invalid room.'], 422);
    $st = $pdo->prepare('SELECT id FROM rooms WHERE id = ? AND status = "approved"');
    $st->execute([$roomId]);
    if (!$st->fetch()) json_out(['ok' => false, 'error' => 'Room not found.'], 404);
    $pdo->prepare('INSERT IGNORE INTO bookmarks (user_id, room_id) VALUES (?, ?)')->execute([(int)$me['id'], $roomId]);
    json_out(['ok' => true, 'message' => 'Bookmarked.']);
  }

  if ($action === 'remove') {
    require_post();
    require_csrf();
    $me = require_login();
    $roomId = safe_int(param('room_id', 0));
    if (!$roomId) json_out(['ok' => false, 'error' => 'Invalid room.'], 422);
    $pdo->prepare('DELETE FROM bookmarks WHERE user_id = ? AND room_id = ?')->execute([(int)$me['id'], $roomId]);
    json_out(['ok' => true, 'message' => 'Removed from bookmarks.']);
  }

  if ($action === 'check') {
    $me = auth_user();
    if (!$me) json_out(['ok' => true, 'bookmarked' => []]);
    $roomIds = param('room_ids', []);
    if (is_string($roomIds)) $roomIds = array_map('intval', array_filter(explode(',', $roomIds)));
    if (!is_array($roomIds) || empty($roomIds)) json_out(['ok' => true, 'bookmarked' => []]);
    $placeholders = implode(',', array_fill(0, count($roomIds), '?'));
    $st = $pdo->prepare("SELECT room_id FROM bookmarks WHERE user_id = ? AND room_id IN ($placeholders)");
    $st->execute(array_merge([(int)$me['id']], $roomIds));
    $bookmarked = array_map(fn($r) => (int)$r['room_id'], $st->fetchAll());
    json_out(['ok' => true, 'bookmarked' => $bookmarked]);
  }

  json_out(['ok' => false, 'error' => 'Unknown action.'], 400);
} catch (Throwable $e) {
  json_out(['ok' => false, 'error' => 'Server error. Please try again.'], 500);
}
