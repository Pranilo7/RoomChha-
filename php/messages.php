<?php
declare(strict_types=1);
require_once __DIR__ . '/config.php';

start_session();
$action = (string)param('action', 'friends');

try {
  $me = require_login();
  $pdo = pdo();
  $pdo->exec("
    CREATE TABLE IF NOT EXISTS messages (
      id INT UNSIGNED NOT NULL AUTO_INCREMENT,
      from_user_id INT UNSIGNED NOT NULL,
      to_user_id INT UNSIGNED NOT NULL,
      body TEXT NOT NULL,
      created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
      PRIMARY KEY (id),
      KEY idx_messages_pair (from_user_id, to_user_id, created_at),
      CONSTRAINT fk_messages_from FOREIGN KEY (from_user_id) REFERENCES users(id) ON DELETE CASCADE,
      CONSTRAINT fk_messages_to FOREIGN KEY (to_user_id) REFERENCES users(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
  ");

  if ($action === 'friends') {
    $st = $pdo->prepare('
      SELECT
        CASE WHEN c.requester_id = :me THEN c.recipient_id ELSE c.requester_id END AS other_id,
        u.full_name,
        u.user_type,
        u.location,
        u.profile_picture
      FROM connections c
      JOIN users u
        ON u.id = CASE WHEN c.requester_id = :me THEN c.recipient_id ELSE c.requester_id END
      WHERE (c.requester_id = :me OR c.recipient_id = :me)
        AND c.status = "accepted"
      ORDER BY c.created_at DESC
    ');
    $st->execute([':me' => (int)$me['id']]);
    $friends = [];
    foreach ($st->fetchAll() as $row) {
      $friends[] = [
        'id' => (int)$row['other_id'],
        'full_name' => (string)$row['full_name'],
        'user_type' => (string)$row['user_type'],
        'location' => (string)($row['location'] ?? ''),
        'profile_picture' => (string)($row['profile_picture'] ?? ''),
      ];
    }
    json_out([
      'ok' => true,
      'friends' => $friends,
      'me' => $me,
    ]);
  }

  if ($action === 'thread') {
    $otherId = safe_int(param('user_id', 0));
    if (!$otherId || $otherId === (int)$me['id']) {
      json_out(['ok' => false, 'error' => 'Invalid user.'], 422);
    }

    // Ensure other user exists
    $u = $pdo->prepare('SELECT id, full_name, user_type, location, profile_picture FROM users WHERE id = ? LIMIT 1');
    $u->execute([$otherId]);
    $other = $u->fetch();
    if (!$other) json_out(['ok' => false, 'error' => 'User not found.'], 404);

    // Require accepted connection between the two users
    $chk = $pdo->prepare('
      SELECT id FROM connections
      WHERE ((requester_id = ? AND recipient_id = ?) OR (requester_id = ? AND recipient_id = ?))
        AND status = "accepted"
      LIMIT 1
    ');
    $chk->execute([(int)$me['id'], $otherId, $otherId, (int)$me['id']]);
    if (!$chk->fetch()) {
      json_out(['ok' => false, 'error' => 'You can message only after connecting.'], 403);
    }

    $m = $pdo->prepare('
      SELECT id, from_user_id, to_user_id, body, created_at
      FROM messages
      WHERE (from_user_id = ? AND to_user_id = ?)
         OR (from_user_id = ? AND to_user_id = ?)
      ORDER BY created_at ASC, id ASC
      LIMIT 200
    ');
    $m->execute([(int)$me['id'], $otherId, $otherId, (int)$me['id']]);
    $messages = [];
    foreach ($m->fetchAll() as $row) {
      $messages[] = [
        'id' => (int)$row['id'],
        'from_id' => (int)$row['from_user_id'],
        'to_id' => (int)$row['to_user_id'],
        'body' => (string)$row['body'],
        'created_at' => (string)$row['created_at'],
        'from_me' => ((int)$row['from_user_id'] === (int)$me['id']),
      ];
    }

    json_out([
      'ok' => true,
      'messages' => $messages,
      'other' => [
        'id' => (int)$other['id'],
        'full_name' => (string)$other['full_name'],
        'user_type' => (string)$other['user_type'],
        'location' => (string)($other['location'] ?? ''),
        'profile_picture' => (string)($other['profile_picture'] ?? ''),
      ],
      'me' => $me,
    ]);
  }

  if ($action === 'send') {
    require_post();
    require_csrf();

    $otherId = safe_int(param('user_id', 0));
    $body = trim((string)param('body', ''));
    if (!$otherId || $otherId === (int)$me['id']) {
      json_out(['ok' => false, 'error' => 'Invalid user.'], 422);
    }
    if ($body === '' || mb_strlen($body) > 2000) {
      json_out(['ok' => false, 'error' => 'Message must be between 1 and 2000 characters.'], 422);
    }
    $chk = $pdo->prepare('
      SELECT id FROM connections
      WHERE ((requester_id = ? AND recipient_id = ?) OR (requester_id = ? AND recipient_id = ?))
        AND status = "accepted"
      LIMIT 1
    ');
    $chk->execute([(int)$me['id'], $otherId, $otherId, (int)$me['id']]);
    if (!$chk->fetch()) {
      json_out(['ok' => false, 'error' => 'You can message only after connecting.'], 403);
    }

    $ins = $pdo->prepare('INSERT INTO messages (from_user_id, to_user_id, body) VALUES (?, ?, ?)');
    $ins->execute([(int)$me['id'], $otherId, $body]);
    $id = (int)$pdo->lastInsertId();

    json_out([
      'ok' => true,
      'message' => [
        'id' => $id,
        'from_id' => (int)$me['id'],
        'to_id' => $otherId,
        'body' => $body,
        'created_at' => date('Y-m-d H:i:s'),
        'from_me' => true,
      ],
    ]);
  }

  json_out(['ok' => false, 'error' => 'Unknown action.'], 400);
} catch (Throwable $e) {
  json_out(['ok' => false, 'error' => 'Server error. Please try again.'], 500);
}

