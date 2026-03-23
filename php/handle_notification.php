<?php
declare(strict_types=1);
require_once __DIR__ . '/config.php';

start_session();
$action = (string)param('action', '');

function conn_status(int $meId, int $otherId): array {
  $pdo = pdo();

  $a = $pdo->prepare('SELECT id, status FROM connections WHERE requester_id = ? AND recipient_id = ? LIMIT 1');
  $a->execute([$meId, $otherId]);
  $out = $a->fetch();

  $b = $pdo->prepare('SELECT id, status FROM connections WHERE requester_id = ? AND recipient_id = ? LIMIT 1');
  $b->execute([$otherId, $meId]);
  $inc = $b->fetch();

  if ($out && (string)$out['status'] === 'accepted') return ['direction' => 'connected', 'status' => 'accepted', 'id' => (int)$out['id']];
  if ($inc && (string)$inc['status'] === 'accepted') return ['direction' => 'connected', 'status' => 'accepted', 'id' => (int)$inc['id']];

  if ($out) return ['direction' => 'outgoing', 'status' => (string)$out['status'], 'id' => (int)$out['id']];
  if ($inc) return ['direction' => 'incoming', 'status' => (string)$inc['status'], 'id' => (int)$inc['id']];
  return ['direction' => 'none', 'status' => 'none', 'id' => null];
}

try {
  if ($action === 'session') {
    $me = auth_user();
    $friends = 0;
    $incomingCount = 0;
    if ($me) {
      $pdo = pdo();
      $st = $pdo->prepare('SELECT COUNT(*) AS c FROM connections WHERE (requester_id = ? OR recipient_id = ?) AND status = "accepted"');
      $st->execute([(int)$me['id'], (int)$me['id']]);
      $friends = (int)($st->fetch()['c'] ?? 0);
      $st2 = $pdo->prepare('SELECT COUNT(*) AS c FROM connections WHERE recipient_id = ? AND status = "pending"');
      $st2->execute([(int)$me['id']]);
      $incomingCount = (int)($st2->fetch()['c'] ?? 0);
    }
    json_out(['ok' => true, 'me' => $me, 'csrf' => csrf_token(), 'friends_count' => $friends, 'incoming_count' => $incomingCount]);
  }

  if ($action === 'list') {
    $me = require_login();
    $pdo = pdo();

    $incoming = $pdo->prepare('
      SELECT c.id, c.requester_id, u.full_name AS requester_name, u.email AS requester_email, u.user_type AS requester_type, u.location AS requester_location, c.status, c.created_at
      FROM connections c
      JOIN users u ON u.id = c.requester_id
      WHERE c.recipient_id = ? AND c.status = "pending"
      ORDER BY c.created_at DESC
      LIMIT 50
    ');
    $incoming->execute([(int)$me['id']]);
    $incomingData = $incoming->fetchAll();

    $outgoing = $pdo->prepare('
      SELECT c.id, c.recipient_id, u.full_name AS recipient_name, u.email AS recipient_email, u.user_type AS recipient_type, u.location AS recipient_location, c.status, c.created_at
      FROM connections c
      JOIN users u ON u.id = c.recipient_id
      WHERE c.requester_id = ? AND c.status = "pending"
      ORDER BY c.created_at DESC
      LIMIT 50
    ');
    $outgoing->execute([(int)$me['id']]);
    $outgoingData = $outgoing->fetchAll();

    $friends = $pdo->prepare('
      SELECT
        CASE WHEN c.requester_id = ? THEN c.recipient_id ELSE c.requester_id END AS other_id,
        u.full_name, u.email, u.user_type, u.location, u.profile_picture
      FROM connections c
      JOIN users u ON u.id = CASE WHEN c.requester_id = ? THEN c.recipient_id ELSE c.requester_id END
      WHERE (c.requester_id = ? OR c.recipient_id = ?) AND c.status = "accepted"
      ORDER BY c.updated_at DESC
      LIMIT 100
    ');
    $friends->execute([(int)$me['id'], (int)$me['id'], (int)$me['id'], (int)$me['id']]);
    $friendsList = [];
    foreach ($friends->fetchAll() as $row) {
      $friendsList[] = [
        'id' => (int)$row['other_id'],
        'full_name' => (string)$row['full_name'],
        'email' => (string)$row['email'],
        'user_type' => (string)$row['user_type'],
        'location' => (string)($row['location'] ?? ''),
        'profile_picture' => (string)($row['profile_picture'] ?? ''),
      ];
    }

    json_out([
      'ok' => true,
      'notifications' => [
        'incoming' => $incomingData,
        'outgoing' => $outgoingData,
        'friends' => $friendsList,
      ],
      'incoming_count' => count($incomingData),
      'csrf' => csrf_token(),
    ]);
  }

  if ($action === 'respond') {
    require_post();
    require_csrf();
    $me = require_login();
    $id = safe_int(param('id', 0));
    $decision = (string)param('decision', '');
    if (!$id) json_out(['ok' => false, 'error' => 'Invalid request id.'], 422);
    if (!in_array($decision, ['accepted','rejected'], true)) json_out(['ok' => false, 'error' => 'Invalid decision.'], 422);

    $pdo = pdo();
    $st = $pdo->prepare('SELECT id, recipient_id, status FROM connections WHERE id = ? LIMIT 1');
    $st->execute([$id]);
    $c = $st->fetch();
    if (!$c) json_out(['ok' => false, 'error' => 'Request not found.'], 404);
    if ((int)$c['recipient_id'] !== (int)$me['id']) json_out(['ok' => false, 'error' => 'Not allowed.'], 403);
    if ((string)$c['status'] !== 'pending') json_out(['ok' => false, 'error' => 'Request already handled.'], 409);

    $up = $pdo->prepare('UPDATE connections SET status = ? WHERE id = ?');
    $up->execute([$decision, $id]);
    json_out(['ok' => true]);
  }

  if ($action === 'profile') {
    $id = safe_int(param('id', 0));
    if (!$id) json_out(['ok' => false, 'error' => 'Invalid profile id.'], 422);

    $pdo = pdo();
    $st = $pdo->prepare('SELECT id, full_name, email, phone, user_type, bio, location, profile_picture, created_at FROM users WHERE id = ? LIMIT 1');
    $st->execute([$id]);
    $u = $st->fetch();
    if (!$u) json_out(['ok' => false, 'error' => 'User not found.'], 404);

    $me = auth_user();
    $conn = ['direction' => 'none', 'status' => 'none', 'id' => null];
    if ($me && (int)$me['id'] !== (int)$id) {
      $conn = conn_status((int)$me['id'], (int)$id);
    }

    // Privacy: show phone/email only to self or connected users, or if profile is landlord and viewer logged in
    $canSeeContact = false;
    if ($me && ((int)$me['id'] === (int)$id)) $canSeeContact = true;
    if ($me && ($conn['direction'] === 'connected')) $canSeeContact = true;
    if ($me && ((string)$u['user_type'] === 'landlord')) $canSeeContact = true;

    json_out([
      'ok' => true,
      'profile' => [
        'id' => (int)$u['id'],
        'full_name' => (string)$u['full_name'],
        'user_type' => (string)$u['user_type'],
        'bio' => (string)($u['bio'] ?? ''),
        'location' => (string)($u['location'] ?? ''),
        'profile_picture' => (string)($u['profile_picture'] ?? ''),
        'created_at' => (string)$u['created_at'],
        'email' => $canSeeContact ? (string)$u['email'] : null,
        'phone' => $canSeeContact ? (string)($u['phone'] ?? '') : null,
      ],
      'me' => $me,
      'connection' => $conn,
      'csrf' => csrf_token(),
    ]);
  }

  if ($action === 'update_profile') {
    require_post();
    require_csrf();
    $me = require_login();

    $full = trim((string)param('full_name', ''));
    $phone = trim((string)param('phone', ''));
    $bio = trim((string)param('bio', ''));
    $location = trim((string)param('location', ''));
    if (strlen($full) < 2) json_out(['ok' => false, 'error' => 'Full name is required.'], 422);

    $pic = upload_image('profile_picture');
    $pdo = pdo();

    if ($pic) {
      $st = $pdo->prepare('UPDATE users SET full_name=?, phone=?, bio=?, location=?, profile_picture=? WHERE id=?');
      $st->execute([$full, $phone ?: null, $bio ?: null, $location ?: null, $pic, (int)$me['id']]);
    } else {
      $st = $pdo->prepare('UPDATE users SET full_name=?, phone=?, bio=?, location=? WHERE id=?');
      $st->execute([$full, $phone ?: null, $bio ?: null, $location ?: null, (int)$me['id']]);
    }

    $_SESSION['full_name'] = $full;
    json_out(['ok' => true, 'me' => auth_user()]);
  }

  json_out(['ok' => false, 'error' => 'Unknown action.'], 400);
} catch (Throwable $e) {
  json_out(['ok' => false, 'error' => 'Server error. Please try again.'], 500);
}

