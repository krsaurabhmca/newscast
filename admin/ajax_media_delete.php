<?php
require_once '../includes/config.php';
require_once '../includes/functions.php';

if (!is_logged_in() || !is_admin()) {
    echo json_encode(['success' => false, 'message' => 'Unauthorized']);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !isset($_POST['id'])) {
    echo json_encode(['success' => false, 'message' => 'Invalid request']);
    exit;
}

$id = (int)$_POST['id'];

try {
    $stmt = $pdo->prepare("SELECT filename FROM media_library WHERE id = ?");
    $stmt->execute([$id]);
    $media = $stmt->fetch();
    
    if ($media) {
        $root_assets = dirname(__DIR__) . '/assets/images/';
        foreach (['media/', 'posts/', ''] as $sub) {
            $file_path = $root_assets . $sub . $media['filename'];
            if (file_exists($file_path)) {
                @unlink($file_path);
            }
        }
        
        $del_stmt = $pdo->prepare("DELETE FROM media_library WHERE id = ?");
        $del_stmt->execute([$id]);
        
        echo json_encode(['success' => true]);
    } else {
        echo json_encode(['success' => false, 'message' => 'Media not found']);
    }
} catch (PDOException $e) {
    echo json_encode(['success' => false, 'message' => 'Database error']);
}
