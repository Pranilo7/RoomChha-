<?php
declare(strict_types=1);
require_once __DIR__ . '/config.php';

start_session();

try {
  require_post();
  require_csrf();
  $me = require_login();

  $action = (string)param('action', 'send');
  $recipientId = safe_int(param('recipient_id', 0));
  if (!$recipientId) json_out(['ok' => false, 'error' => 'Invalid recipient.'], 422);
  if ($recipientId === (int)$me['id']) json_out(['ok' => false, 'error' => 'You cannot connect to yourself.'], 422);

  $pdo = pdo();

  if ($action === 'send') {
    // Ensure recipient exists
    $u = $pdo->prepare('SELECT id FROM users WHERE id=? LIMIT 1');
    $u->execute([$recipientId]);
    if (!$u->fetch()) json_out(['ok' => false, 'error' => 'User not found.'], 404);

    // If reverse exists and pending, avoid duplicate confusion
    $rev = $pdo->prepare('SELECT id, status FROM connections WHERE requester_id=? AND recipient_id=? LIMIT 1');
    $rev->execute([$recipientId, (int)$me['id']]);
    $revRow = $rev->fetch();
    if ($revRow && (string)$revRow['status'] === 'pending') {
      json_out(['ok' => false, 'error' => 'You already have an incoming request from this user. Check notifications.'], 409);
    }

    // Upsert outgoing
    $st = $pdo->prepare('SELECT id, status FROM connections WHERE requester_id=? AND recipient_id=? LIMIT 1');
    $st->execute([(int)$me['id'], $recipientId]);
    $row = $st->fetch();
    if ($row) {
      if ((string)$row['status'] === 'accepted') json_out(['ok' => false, 'error' => 'You are already connected.'], 409);
      if ((string)$row['status'] === 'pending') json_out(['ok' => true, 'message' => 'Request already pending.']);
      // rejected -> allow re-send
      $up = $pdo->prepare('UPDATE connections SET status="pending" WHERE id=?');
      $up->execute([(int)$row['id']]);
      json_out(['ok' => true, 'message' => 'Connection request sent again.']);
    }

    $ins = $pdo->prepare('INSERT INTO connections (requester_id, recipient_id, status) VALUES (?, ?, "pending")');
    $ins->execute([(int)$me['id'], $recipientId]);
    json_out(['ok' => true, 'message' => 'Connection request sent.']);
  }

  if ($action === 'cancel') {
    $st = $pdo->prepare('DELETE FROM connections WHERE requester_id=? AND recipient_id=? AND status="pending"');
    $st->execute([(int)$me['id'], $recipientId]);
    json_out(['ok' => true, 'message' => 'Request cancelled.']);
  }

  json_out(['ok' => false, 'error' => 'Unknown action.'], 400);
} catch (Throwable $e) {
  json_out(['ok' => false, 'error' => 'Server error. Please try again.'], 500);
}

