<?php
require_once '../includes/config.php';
require_once '../includes/functions.php';

header('Content-Type: application/json');

if (!is_logged_in()) {
    echo json_encode(['success' => false, 'message' => 'Unauthorized']);
    exit;
}

$page = isset($_GET['page']) ? max(1, (int)$_GET['page']) : 1;
$per_page = 24;
$offset = ($page - 1) * $per_page;
$search = isset($_GET['search']) ? clean($_GET['search']) : '';

// Auto-sync unrecorded images from disk (media/ and posts/) into media_library
try {
    $sync_dirs = [
        dirname(__DIR__) . '/assets/images/media/',
        dirname(__DIR__) . '/assets/images/posts/'
    ];
    $existing_stmt = $pdo->query("SELECT filename FROM media_library");
    $known = $existing_stmt ? $existing_stmt->fetchAll(PDO::FETCH_COLUMN) : [];
    $known_set = array_flip($known);

    foreach ($sync_dirs as $dir) {
        if (!is_dir($dir)) {
            continue;
        }
        $files = @scandir($dir);
        if (!is_array($files)) {
            continue;
        }
        foreach ($files as $f) {
            if ($f === '.' || $f === '..' || is_dir($dir . $f)) {
                continue;
            }
            $ext = strtolower(pathinfo($f, PATHINFO_EXTENSION));
            if (!in_array($ext, ['jpg', 'jpeg', 'png', 'webp', 'gif'])) {
                continue;
            }
            if (!isset($known_set[$f])) {
                $full = $dir . $f;
                $sz = @filesize($full) ?: 0;
                $dim = @getimagesize($full);
                $w = $dim ? (int)$dim[0] : 0;
                $h = $dim ? (int)$dim[1] : 0;
                $mtime = @filemtime($full);
                $created = $mtime ? date('Y-m-d H:i:s', $mtime) : date('Y-m-d H:i:s');
                $ins = $pdo->prepare("INSERT INTO media_library (filename, original_name, file_size, width, height, uploaded_by, created_at) VALUES (?, ?, ?, ?, ?, NULL, ?)");
                $ins->execute([$f, $f, $sz, $w, $h, $created]);
                $known_set[$f] = true;
            }
        }
    }
} catch (Exception $e) {
    // Non-fatal: continue listing existing DB records
}

try {
    $where_sql = "1=1";
    $params = [];

    if (!empty($search)) {
        $where_sql .= " AND (original_name LIKE ? OR filename LIKE ?)";
        $params[] = "%$search%";
        $params[] = "%$search%";
    }

    // Count total
    $count_stmt = $pdo->prepare("SELECT COUNT(*) FROM media_library WHERE $where_sql");
    $count_stmt->execute($params);
    $total = (int)$count_stmt->fetchColumn();

    // Fetch items
    $sql = "SELECT * FROM media_library WHERE $where_sql ORDER BY created_at DESC, id DESC LIMIT ? OFFSET ?";
    $stmt = $pdo->prepare($sql);

    $param_idx = 1;
    if (!empty($search)) {
        $stmt->bindValue($param_idx++, "%$search%", PDO::PARAM_STR);
        $stmt->bindValue($param_idx++, "%$search%", PDO::PARAM_STR);
    }
    $stmt->bindValue($param_idx++, $per_page, PDO::PARAM_INT);
    $stmt->bindValue($param_idx, $offset, PDO::PARAM_INT);

    $stmt->execute();
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $root_assets = dirname(__DIR__) . '/assets/images/';
    $items = [];
    foreach ($rows as $row) {
        $fname = $row['filename'];
        $sub = 'media/';
        $disk_path = $root_assets . 'media/' . $fname;
        $exists = file_exists($disk_path);

        if (!$exists && file_exists($root_assets . 'posts/' . $fname)) {
            $sub = 'posts/';
            $disk_path = $root_assets . 'posts/' . $fname;
            $exists = true;
        } elseif (!$exists && file_exists($root_assets . $fname)) {
            $sub = '';
            $disk_path = $root_assets . $fname;
            $exists = true;
        }

        if ($exists && ((int)$row['file_size'] === 0 || (int)$row['width'] === 0)) {
            $row['file_size'] = @filesize($disk_path) ?: (int)$row['file_size'];
            $dim = @getimagesize($disk_path);
            if ($dim) {
                $row['width'] = (int)$dim[0];
                $row['height'] = (int)$dim[1];
            }
        }

        $raw_date = !empty($row['created_at']) ? $row['created_at'] : ($exists ? date('Y-m-d H:i:s', @filemtime($disk_path)) : '');
        $ts = $raw_date ? strtotime($raw_date) : false;

        $row['url'] = '../assets/images/' . $sub . $fname;
        $row['full_url'] = BASE_URL . 'assets/images/' . $sub . $fname;
        $row['folder'] = $sub !== '' ? rtrim($sub, '/') : 'images';
        $row['exists'] = $exists;
        $row['upload_date'] = $ts ? date('d M Y, h:i A', $ts) : 'Unknown';
        $row['upload_date_short'] = $ts ? date('d M Y', $ts) : 'Unknown';

        $items[] = $row;
    }

    echo json_encode([
        'success' => true,
        'data' => $items,
        'pagination' => [
            'total' => $total,
            'per_page' => $per_page,
            'current_page' => $page,
            'total_pages' => max(1, (int)ceil($total / $per_page))
        ]
    ]);
} catch (PDOException $e) {
    echo json_encode(['success' => false, 'message' => 'Database error: ' . $e->getMessage()]);
}
