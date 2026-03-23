<?php
declare(strict_types=1);
require_once __DIR__ . '/config.php';

start_session();
$pdo = pdo();
$action = (string)param('action', 'search');

function has_bookmarks_table(PDO $pdo): bool {
  try {
    $st = $pdo->query("SELECT 1 FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'bookmarks' LIMIT 1");
    return (bool)$st->fetch();
  } catch (Throwable $e) {
    return false;
  }
}

function room_card_rows(array $rows): array {
  foreach ($rows as &$r) {
    $r['id'] = (int)$r['id'];
    $r['rent_npr'] = (int)$r['rent_npr'];
    $r['size_sqft'] = $r['size_sqft'] !== null ? (int)$r['size_sqft'] : null;
    $r['avg_rating'] = $r['avg_rating'] !== null ? (float)$r['avg_rating'] : null;
    $r['rating_count'] = (int)($r['rating_count'] ?? 0);
  }
  return $rows;
}

try {
  if ($action === 'search') {
    $q = trim((string)param('q', ''));

    $min = safe_int(param('min_rent', 0), 0);
    $max = safe_int(param('max_rent', 0), 0);
    $roommates = param('roommates', '');
    $landlordId = safe_int(param('landlord_id', 0), 0);
    $bookmarkedOnly = param('bookmarked', '') === '1' || param('bookmarked', '') === 'true';
    $me = auth_user();
    $sort = (string)param('sort', 'newest');
    $page = max(1, safe_int(param('page', 1), 1));
    $perPage = 10;
    $offset = ($page - 1) * $perPage;

    $amenities = param('amenities', []);
    if (is_string($amenities)) {
      $amenities = array_filter(array_map('trim', explode(',', $amenities)));
    }
    if (!is_array($amenities)) $amenities = [];
    $amenities = array_values(array_unique(array_filter($amenities, fn($x) => is_string($x) && $x !== '')));

    $where = ['r.status = "approved"'];
    $params = [];

    if ($q !== '') {
      $where[] = '(r.location LIKE ? OR r.area LIKE ? OR r.title LIKE ?)';
      $like = '%' . $q . '%';
      $params[] = $like; $params[] = $like; $params[] = $like;
    }

    if ($max > 0 && $max < $min) {
      $max = $min;
    }
    if ($min > 0) { $where[] = 'r.rent_npr >= ?'; $params[] = $min; }
    if ($max > 0) { $where[] = 'r.rent_npr <= ?'; $params[] = $max; }
    if ($roommates !== '') {
      if ($roommates === 'yes') $where[] = 'r.roommates_allowed = 1';
      if ($roommates === 'no') $where[] = 'r.roommates_allowed = 0';
    }
    if ($landlordId > 0) {
      $where[] = 'r.landlord_id = ?';
      $params[] = $landlordId;
    }
    $hasBookmarks = has_bookmarks_table($pdo);
    if ($bookmarkedOnly && $me && $hasBookmarks) {
      $where[] = 'r.id IN (SELECT room_id FROM bookmarks WHERE user_id = ?)';
      $params[] = (int)$me['id'];
    }
    $orderBy = 'r.created_at DESC';
    if ($sort === 'rent_asc') $orderBy = 'r.rent_npr ASC, r.created_at DESC';
    if ($sort === 'rent_desc') $orderBy = 'r.rent_npr DESC, r.created_at DESC';

    // Base query with first image + ratings
    $joins = '';
    $having = '';
    if (count($amenities) > 0) {
      $joins .= ' JOIN room_amenities ra ON ra.room_id = r.id
                  JOIN amenities a ON a.id = ra.amenity_id ';
      $where[] = 'a.slug IN (' . implode(',', array_fill(0, count($amenities), '?')) . ')';
      $params = array_merge($params, $amenities);
      $having = ' HAVING COUNT(DISTINCT a.slug) = ' . (int)count($amenities) . ' ';
    }

    $whereSql = 'WHERE ' . implode(' AND ', $where);

    // Count
    $countSql = "
      SELECT COUNT(*) AS cnt FROM (
        SELECT r.id
        FROM rooms r
        $joins
        $whereSql
        GROUP BY r.id
        $having
      ) x
    ";
    $stCount = $pdo->prepare($countSql);
    $stCount->execute($params);
    $total = (int)($stCount->fetch()['cnt'] ?? 0);

    $sql = "
      SELECT
        r.id, r.title, r.rent_npr, r.location, r.area, r.size_sqft, r.roommates_allowed, r.available_from,
        (SELECT ri.image_url FROM room_images ri WHERE ri.room_id = r.id ORDER BY ri.sort_order ASC, ri.id ASC LIMIT 1) AS cover_image,
        (SELECT AVG(c.rating) FROM comments c WHERE c.room_id = r.id) AS avg_rating,
        (SELECT COUNT(*) FROM comments c WHERE c.room_id = r.id) AS rating_count
      FROM rooms r
      $joins
      $whereSql
      GROUP BY r.id
      $having
      ORDER BY $orderBy
      LIMIT $perPage OFFSET $offset
    ";
    $st = $pdo->prepare($sql);
    $st->execute($params);
    $rooms = room_card_rows($st->fetchAll());

    if ($me && count($rooms) > 0 && $hasBookmarks) {
      try {
        $ids = array_map(fn($r) => $r['id'], $rooms);
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $bSt = $pdo->prepare("SELECT room_id FROM bookmarks WHERE user_id = ? AND room_id IN ($placeholders)");
        $bSt->execute(array_merge([(int)$me['id']], $ids));
        $booked = array_flip(array_map(fn($r) => (int)$r['room_id'], $bSt->fetchAll()));
        foreach ($rooms as &$r) { $r['bookmarked'] = isset($booked[$r['id']]); }
      } catch (Throwable $e) {
        foreach ($rooms as &$r) { $r['bookmarked'] = false; }
      }
    } else {
      foreach ($rooms as &$r) { $r['bookmarked'] = false; }
    }

    json_out([
      'ok' => true,
      'page' => $page,
      'per_page' => $perPage,
      'total' => $total,
      'rooms' => $rooms,
      'me' => auth_user(),
      'csrf' => csrf_token(),
    ]);
  }

  if ($action === 'details') {
    $id = safe_int(param('id', 0));
    if (!$id) json_out(['ok' => false, 'error' => 'Invalid room id.'], 422);

    $me = auth_user();
    $where = 'r.id = ?';
    $params = [$id];
    if (!$me) {
      $where .= ' AND r.status="approved"';
    } else if (($me['user_type'] ?? '') === 'admin') {
      // allow any status
    } else if (($me['user_type'] ?? '') === 'landlord') {
      $where .= ' AND (r.status="approved" OR r.landlord_id = ?)';
      $params[] = (int)$me['id'];
    } else {
      $where .= ' AND r.status="approved"';
    }

    $roomSt = $pdo->prepare("
      SELECT r.*, u.full_name AS landlord_name, u.email AS landlord_email, u.phone AS landlord_phone, u.id AS landlord_id
      FROM rooms r
      JOIN users u ON u.id = r.landlord_id
      WHERE $where
      LIMIT 1
    ");
    $roomSt->execute($params);
    $room = $roomSt->fetch();
    if (!$room) json_out(['ok' => false, 'error' => 'Room not found.'], 404);

    $imgSt = $pdo->prepare('SELECT image_url FROM room_images WHERE room_id = ? ORDER BY sort_order ASC, id ASC');
    $imgSt->execute([$id]);
    $images = array_map(fn($r) => (string)$r['image_url'], $imgSt->fetchAll());

    $amSt = $pdo->prepare('
      SELECT a.slug, a.label
      FROM room_amenities ra
      JOIN amenities a ON a.id = ra.amenity_id
      WHERE ra.room_id = ?
      ORDER BY a.label ASC
    ');
    $amSt->execute([$id]);
    $amenities = $amSt->fetchAll();

    $canSeeContact = $me !== null;
    $landlord = [
      'id' => (int)$room['landlord_id'],
      'name' => (string)$room['landlord_name'],
      'email' => $canSeeContact ? (string)$room['landlord_email'] : null,
      'phone' => $canSeeContact ? (string)($room['landlord_phone'] ?? '') : null,
    ];

    $sim = $pdo->prepare('
      SELECT r.id, r.title, r.rent_npr, r.location, r.area,
        (SELECT ri.image_url FROM room_images ri WHERE ri.room_id = r.id ORDER BY ri.sort_order ASC, ri.id ASC LIMIT 1) AS cover_image
      FROM rooms r
      WHERE r.status="approved" AND r.area = ? AND r.id <> ?
      ORDER BY r.created_at DESC
      LIMIT 6
    ');
    $sim->execute([(string)$room['area'], $id]);

    $bookmarked = false;
    if ($me && has_bookmarks_table($pdo)) {
      try {
        $bSt = $pdo->prepare('SELECT 1 FROM bookmarks WHERE user_id = ? AND room_id = ?');
        $bSt->execute([(int)$me['id'], $id]);
        $bookmarked = (bool)$bSt->fetch();
      } catch (Throwable $e) {
        $bookmarked = false;
      }
    }

    json_out([
      'ok' => true,
      'room' => [
        'id' => (int)$room['id'],
        'title' => (string)$room['title'],
        'description' => (string)$room['description'],
        'rent_npr' => (int)$room['rent_npr'],
        'location' => (string)$room['location'],
        'area' => (string)$room['area'],
        'size_sqft' => $room['size_sqft'] !== null ? (int)$room['size_sqft'] : null,
        'roommates_allowed' => (int)$room['roommates_allowed'],
        'available_from' => (string)($room['available_from'] ?? ''),
        'rules' => (string)($room['rules'] ?? ''),
        'status' => (string)($room['status'] ?? 'approved'),
        'created_at' => (string)$room['created_at'],
      ],
      'images' => $images,
      'amenities' => $amenities,
      'landlord' => $landlord,
      'similar' => $sim->fetchAll(),
      'me' => $me,
      'bookmarked' => $bookmarked,
      'csrf' => csrf_token(),
    ]);
  }

  if ($action === 'report') {
    require_post();
    require_csrf();
    $me = require_login();

    $roomId = safe_int(param('room_id', 0));
    $reason = trim((string)param('reason', ''));
    $details = trim((string)param('details', ''));
    if (!$roomId) json_out(['ok' => false, 'error' => 'Invalid room.'], 422);
    if (strlen($reason) < 3) json_out(['ok' => false, 'error' => 'Please provide a reason.'], 422);

    $st = $pdo->prepare('INSERT INTO reports (room_id, reporter_id, reason, details) VALUES (?, ?, ?, ?)');
    $st->execute([$roomId, (int)$me['id'], $reason, $details ?: null]);
    json_out(['ok' => true, 'message' => 'Report submitted. Thanks for keeping RoomChha? safe.' ]);
  }

  json_out(['ok' => false, 'error' => 'Unknown action.'], 400);
} catch (Throwable $e) {
  json_out(['ok' => false, 'error' => 'Server error. Please try again.'], 500);
}

