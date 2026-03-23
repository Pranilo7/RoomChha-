<?php
declare(strict_types=1);
require_once __DIR__ . '/config.php';

start_session();
$pdo = pdo();
$action = (string)param('action', '');

try {
  if (method() === 'POST') {
    require_csrf();
  }
  $me = require_landlord();

  if ($action === 'list_mine') {
    $st = $pdo->prepare('
      SELECT r.*,
        (SELECT ri.image_url FROM room_images ri WHERE ri.room_id=r.id ORDER BY ri.sort_order ASC, ri.id ASC LIMIT 1) AS cover_image,
        (SELECT COUNT(*) FROM comments c WHERE c.room_id=r.id) AS comments_count
      FROM rooms r
      WHERE r.landlord_id = ?
      ORDER BY r.created_at DESC
    ');
    $st->execute([(int)$me['id']]);
    json_out(['ok' => true, 'rooms' => $st->fetchAll(), 'csrf' => csrf_token()]);
  }

  if ($action === 'create') {
    require_post();

    $title = trim((string)param('title', ''));
    $desc = trim((string)param('description', ''));
    $rent = safe_int(param('rent_npr', 0));
    $location = trim((string)param('location', ''));
    $area = trim((string)param('area', ''));
    $size = param('size_sqft', null);
    $size = ($size === '' || $size === null) ? null : safe_int($size, 0);
    $roommates = safe_bool(param('roommates_allowed', 1));
    $available = trim((string)param('available_from', ''));
    $rules = trim((string)param('rules', ''));

    $amenities = param('amenities', []);
    if (is_string($amenities)) $amenities = array_filter(array_map('trim', explode(',', $amenities)));
    if (!is_array($amenities)) $amenities = [];
    $amenities = array_values(array_unique(array_filter($amenities, fn($x) => is_string($x) && $x !== '')));

    if (strlen($title) < 6) json_out(['ok' => false, 'error' => 'Title must be at least 6 characters.'], 422);
    if (strlen($desc) < 20) json_out(['ok' => false, 'error' => 'Description must be at least 20 characters.'], 422);
    if ($rent < 1000 || $rent > 10000) json_out(['ok' => false, 'error' => 'Rent must be between NPR 1,000 and 10,000.'], 422);
    if (strlen($location) < 3) json_out(['ok' => false, 'error' => 'Location is required.'], 422);
    if (strlen($area) < 2) json_out(['ok' => false, 'error' => 'Area is required.'], 422);

    $availableDate = null;
    if ($available !== '') {
      $d = DateTimeImmutable::createFromFormat('Y-m-d', $available);
      if ($d) $availableDate = $d->format('Y-m-d');
    }

    $pdo->beginTransaction();
    $st = $pdo->prepare('
      INSERT INTO rooms (landlord_id, title, description, rent_npr, location, area, size_sqft, roommates_allowed, available_from, rules, status)
      VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, "pending")
    ');
    $st->execute([
      (int)$me['id'], $title, $desc, $rent, $location, $area,
      $size ? (int)$size : null, $roommates, $availableDate, $rules ?: null
    ]);
    $roomId = (int)$pdo->lastInsertId();

    // images (optional)
    $imgs = upload_multiple_images('images', 5);
    if (count($imgs)) {
      $insImg = $pdo->prepare('INSERT INTO room_images (room_id, image_url, sort_order) VALUES (?, ?, ?)');
      $i = 1;
      foreach ($imgs as $url) {
        $insImg->execute([$roomId, $url, $i++]);
      }
    }

    // amenities (optional)
    if (count($amenities)) {
      $am = $pdo->prepare('SELECT id, slug FROM amenities WHERE slug IN (' . implode(',', array_fill(0, count($amenities), '?')) . ')');
      $am->execute($amenities);
      $found = $am->fetchAll();
      if ($found) {
        $ins = $pdo->prepare('INSERT IGNORE INTO room_amenities (room_id, amenity_id) VALUES (?, ?)');
        foreach ($found as $f) {
          $ins->execute([$roomId, (int)$f['id']]);
        }
      }
    }

    $pdo->commit();
    json_out(['ok' => true, 'message' => 'Room submitted for approval. It will appear after admin approval.', 'room_id' => $roomId]);
  }

  if ($action === 'update') {
    require_post();
    $roomId = safe_int(param('room_id', 0));
    if (!$roomId) json_out(['ok' => false, 'error' => 'Invalid room id.'], 422);

    $own = $pdo->prepare('SELECT id FROM rooms WHERE id=? AND landlord_id=? LIMIT 1');
    $own->execute([$roomId, (int)$me['id']]);
    if (!$own->fetch()) json_out(['ok' => false, 'error' => 'Room not found or not yours.'], 404);

    $title = trim((string)param('title', ''));
    $desc = trim((string)param('description', ''));
    $rent = safe_int(param('rent_npr', 0));
    $location = trim((string)param('location', ''));
    $area = trim((string)param('area', ''));
    $size = param('size_sqft', null);
    $size = ($size === '' || $size === null) ? null : safe_int($size, 0);
    $roommates = safe_bool(param('roommates_allowed', 1));
    $available = trim((string)param('available_from', ''));
    $rules = trim((string)param('rules', ''));

    if (strlen($title) < 6) json_out(['ok' => false, 'error' => 'Title must be at least 6 characters.'], 422);
    if (strlen($desc) < 20) json_out(['ok' => false, 'error' => 'Description must be at least 20 characters.'], 422);
    if ($rent < 1000 || $rent > 10000) json_out(['ok' => false, 'error' => 'Rent must be between NPR 1,000 and 10,000.'], 422);
    if (strlen($location) < 3) json_out(['ok' => false, 'error' => 'Location is required.'], 422);
    if (strlen($area) < 2) json_out(['ok' => false, 'error' => 'Area is required.'], 422);

    $availableDate = null;
    if ($available !== '') {
      $d = DateTimeImmutable::createFromFormat('Y-m-d', $available);
      if ($d) $availableDate = $d->format('Y-m-d');
    }

    $pdo->beginTransaction();
    $st = $pdo->prepare('
      UPDATE rooms
      SET title=?, description=?, rent_npr=?, location=?, area=?, size_sqft=?, roommates_allowed=?, available_from=?, rules=?, status="pending"
      WHERE id=? AND landlord_id=?
    ');
    $st->execute([
      $title, $desc, $rent, $location, $area,
      $size ? (int)$size : null, $roommates, $availableDate, $rules ?: null,
      $roomId, (int)$me['id']
    ]);

    // Add new images (optional)
    $imgs = upload_multiple_images('images', 5);
    if (count($imgs)) {
      $insImg = $pdo->prepare('INSERT INTO room_images (room_id, image_url, sort_order) VALUES (?, ?, ?)');
      $start = 100; // keep after existing
      foreach ($imgs as $url) {
        $insImg->execute([$roomId, $url, $start++]);
      }
    }

    // Replace amenities (optional)
    $amenities = param('amenities', null);
    if ($amenities !== null) {
      if (is_string($amenities)) $amenities = array_filter(array_map('trim', explode(',', $amenities)));
      if (!is_array($amenities)) $amenities = [];
      $amenities = array_values(array_unique(array_filter($amenities, fn($x) => is_string($x) && $x !== '')));

      $pdo->prepare('DELETE FROM room_amenities WHERE room_id=?')->execute([$roomId]);
      if (count($amenities)) {
        $am = $pdo->prepare('SELECT id, slug FROM amenities WHERE slug IN (' . implode(',', array_fill(0, count($amenities), '?')) . ')');
        $am->execute($amenities);
        $found = $am->fetchAll();
        $ins = $pdo->prepare('INSERT IGNORE INTO room_amenities (room_id, amenity_id) VALUES (?, ?)');
        foreach ($found as $f) $ins->execute([$roomId, (int)$f['id']]);
      }
    }

    $pdo->commit();
    json_out(['ok' => true, 'message' => 'Room updated and re-submitted for approval.']);
  }

  if ($action === 'delete') {
    require_post();
    $roomId = safe_int(param('room_id', 0));
    if (!$roomId) json_out(['ok' => false, 'error' => 'Invalid room id.'], 422);
    $st = $pdo->prepare('DELETE FROM rooms WHERE id=? AND landlord_id=?');
    $st->execute([$roomId, (int)$me['id']]);
    json_out(['ok' => true, 'message' => 'Room deleted.']);
  }

  json_out(['ok' => false, 'error' => 'Unknown action.'], 400);
} catch (Throwable $e) {
  if ($pdo->inTransaction()) $pdo->rollBack();
  json_out(['ok' => false, 'error' => 'Server error. Please try again.'], 500);
}

