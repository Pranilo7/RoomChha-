<?php
declare(strict_types=1);
require_once __DIR__ . '/config.php';

start_session();
$pdo = pdo();
$action = (string)param('action', 'list');

try {
  if ($action === 'list') {
    $roomId = safe_int(param('room_id', 0));
    if (!$roomId) json_out(['ok' => false, 'error' => 'Invalid room.'], 422);

    $st = $pdo->prepare('
      SELECT c.id, c.rating, c.comment, c.created_at, u.id AS user_id, u.full_name
      FROM comments c
      JOIN users u ON u.id = c.user_id
      WHERE c.room_id = ?
      ORDER BY c.created_at DESC
      LIMIT 200
    ');
    $st->execute([$roomId]);
    $rows = $st->fetchAll();

    $summary = $pdo->prepare('SELECT AVG(rating) AS avg_rating, COUNT(*) AS cnt FROM comments WHERE room_id = ?');
    $summary->execute([$roomId]);
    $sum = $summary->fetch() ?: ['avg_rating' => null, 'cnt' => 0];

    json_out([
      'ok' => true,
      'comments' => $rows,
      'summary' => ['avg_rating' => $sum['avg_rating'] !== null ? (float)$sum['avg_rating'] : null, 'count' => (int)$sum['cnt']],
      'me' => auth_user(),
      'csrf' => csrf_token(),
    ]);
  }

  if ($action === 'add') {
    require_post();
    require_csrf();
    $me = require_login();

    $roomId = safe_int(param('room_id', 0));
    $rating = safe_int(param('rating', 0));
    $comment = trim((string)param('comment', ''));
    if (!$roomId) json_out(['ok' => false, 'error' => 'Invalid room.'], 422);
    if ($rating < 1 || $rating > 5) json_out(['ok' => false, 'error' => 'Rating must be 1 to 5.'], 422);
    if (strlen($comment) < 2) json_out(['ok' => false, 'error' => 'Please write a short comment.'], 422);

    // Ensure room exists and is approved
    $r = $pdo->prepare('SELECT id FROM rooms WHERE id = ? AND status="approved" LIMIT 1');
    $r->execute([$roomId]);
    if (!$r->fetch()) json_out(['ok' => false, 'error' => 'Room not found.'], 404);

    $st = $pdo->prepare('INSERT INTO comments (room_id, user_id, rating, comment) VALUES (?, ?, ?, ?)');
    $st->execute([$roomId, (int)$me['id'], $rating, $comment]);
    json_out(['ok' => true, 'message' => 'Thanks! Your review was posted.']);
  }

  json_out(['ok' => false, 'error' => 'Unknown action.'], 400);
} catch (Throwable $e) {
  json_out(['ok' => false, 'error' => 'Server error. Please try again.'], 500);
}

