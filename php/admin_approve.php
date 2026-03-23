<?php
declare(strict_types=1);
require_once __DIR__ . '/config.php';

start_session();
$pdo = pdo();
$action = (string)param('action', 'list');

try {
  $admin = require_admin();
  if (method() === 'POST') {
    require_csrf();
  }

  if ($action === 'list') {
    $pending = $pdo->query('
      SELECT r.id, r.title, r.rent_npr, r.location, r.area, r.created_at, r.status,
             u.full_name AS landlord_name, u.email AS landlord_email
      FROM rooms r
      JOIN users u ON u.id = r.landlord_id
      WHERE r.status = "pending"
      ORDER BY r.created_at DESC
      LIMIT 200
    ')->fetchAll();

    $allRooms = $pdo->query('
      SELECT r.id, r.title, r.rent_npr, r.location, r.area, r.created_at, r.status,
             u.full_name AS landlord_name, u.email AS landlord_email
      FROM rooms r
      JOIN users u ON u.id = r.landlord_id
      ORDER BY r.created_at DESC
      LIMIT 500
    ')->fetchAll();

    $reports = $pdo->query('
      SELECT rep.id, rep.room_id, rep.reason, rep.status, rep.created_at,
             u.full_name AS reporter_name, r.title AS room_title
      FROM reports rep
      JOIN users u ON u.id = rep.reporter_id
      JOIN rooms r ON r.id = rep.room_id
      ORDER BY rep.created_at DESC
      LIMIT 200
    ')->fetchAll();

    $comments = $pdo->query('
      SELECT c.id, c.room_id, c.rating, c.comment, c.created_at, u.full_name AS user_name, r.title AS room_title
      FROM comments c
      JOIN users u ON u.id = c.user_id
      JOIN rooms r ON r.id = c.room_id
      ORDER BY c.created_at DESC
      LIMIT 200
    ')->fetchAll();

    $users = $pdo->query('
      SELECT id, full_name, email, user_type, email_verified, created_at
      FROM users
      ORDER BY created_at DESC
      LIMIT 200
    ')->fetchAll();

    $connections = $pdo->query('
      SELECT c.id, c.status, c.created_at,
        u1.full_name AS requester_name, u2.full_name AS recipient_name
      FROM connections c
      JOIN users u1 ON u1.id = c.requester_id
      JOIN users u2 ON u2.id = c.recipient_id
      ORDER BY c.created_at DESC
      LIMIT 200
    ')->fetchAll();

    $roomCounts = [
      'total' => (int)$pdo->query('SELECT COUNT(*) AS c FROM rooms')->fetch()['c'],
      'pending' => (int)$pdo->query('SELECT COUNT(*) AS c FROM rooms WHERE status="pending"')->fetch()['c'],
      'approved' => (int)$pdo->query('SELECT COUNT(*) AS c FROM rooms WHERE status="approved"')->fetch()['c'],
      'users' => (int)$pdo->query('SELECT COUNT(*) AS c FROM users')->fetch()['c'],
    ];

    json_out([
      'ok' => true,
      'pending_rooms' => $pending,
      'all_rooms' => $allRooms,
      'stats' => $roomCounts,
      'reports' => $reports,
      'comments' => $comments,
      'users' => $users,
      'connections' => $connections,
      'me' => $admin,
      'csrf' => csrf_token(),
    ]);
  }

  if ($action === 'approve_room') {
    require_post();
    $id = safe_int(param('room_id', 0));
    if (!$id) json_out(['ok' => false, 'error' => 'Invalid room.'], 422);
    $st = $pdo->prepare('UPDATE rooms SET status="approved" WHERE id=?');
    $st->execute([$id]);
    json_out(['ok' => true, 'message' => 'Room approved.']);
  }

  if ($action === 'reject_room') {
    require_post();
    $id = safe_int(param('room_id', 0));
    if (!$id) json_out(['ok' => false, 'error' => 'Invalid room.'], 422);
    $st = $pdo->prepare('UPDATE rooms SET status="rejected" WHERE id=?');
    $st->execute([$id]);
    json_out(['ok' => true, 'message' => 'Room rejected.']);
  }

  if ($action === 'delete_room') {
    require_post();
    $id = safe_int(param('room_id', 0));
    if (!$id) json_out(['ok' => false, 'error' => 'Invalid room.'], 422);
    // Hard delete room; related rows use ON DELETE CASCADE where defined.
    $st = $pdo->prepare('DELETE FROM rooms WHERE id=?');
    $st->execute([$id]);
    json_out(['ok' => true, 'message' => 'Room removed.']);
  }

  if ($action === 'delete_comment') {
    require_post();
    $id = safe_int(param('comment_id', 0));
    if (!$id) json_out(['ok' => false, 'error' => 'Invalid comment.'], 422);
    $st = $pdo->prepare('DELETE FROM comments WHERE id=?');
    $st->execute([$id]);
    json_out(['ok' => true, 'message' => 'Comment deleted.']);
  }

  if ($action === 'close_report') {
    require_post();
    $id = safe_int(param('report_id', 0));
    if (!$id) json_out(['ok' => false, 'error' => 'Invalid report.'], 422);
    $st = $pdo->prepare('UPDATE reports SET status="closed" WHERE id=?');
    $st->execute([$id]);
    json_out(['ok' => true, 'message' => 'Report closed.']);
  }

  json_out(['ok' => false, 'error' => 'Unknown action.'], 400);
} catch (Throwable $e) {
  json_out(['ok' => false, 'error' => 'Server error. Please try again.'], 500);
}

