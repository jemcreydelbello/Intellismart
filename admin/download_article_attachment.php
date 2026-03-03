<?php
session_start();
error_reporting(E_ALL);
ini_set('display_errors', 0);
ini_set('log_errors', 1);
ini_set('error_log', __DIR__ . '/error_log.txt');

if (!isset($_SESSION['admin_id'])) {
    header('HTTP/1.0 403 Forbidden');
    echo 'Unauthorized access';
    exit();
}

include 'db.php';

try {
    $attachment_id = isset($_GET['id']) ? intval($_GET['id']) : 0;
    
    if ($attachment_id <= 0) {
        header('HTTP/1.0 400 Bad Request');
        echo 'Invalid attachment ID';
        exit();
    }
    
    // Get attachment details
    $sql = "SELECT filename, original_filename, file_type FROM article_attachments WHERE attachment_id = ?";
    $stmt = $conn->prepare($sql);
    
    if (!$stmt) {
        header('HTTP/1.0 500 Internal Server Error');
        echo 'Database error';
        exit();
    }
    
    $stmt->bind_param('i', $attachment_id);
    $stmt->execute();
    $result = $stmt->get_result();
    
    if ($result->num_rows === 0) {
        header('HTTP/1.0 404 Not Found');
        echo 'Attachment not found';
        exit();
    }
    
    $row = $result->fetch_assoc();
    $filename = $row['filename'];
    $original_filename = $row['original_filename'];
    $file_type = $row['file_type'];
    $file_path = __DIR__ . '/uploads/attachments/' . $filename;
    
    $stmt->close();
    
    // Check if file exists
    if (!file_exists($file_path)) {
        header('HTTP/1.0 404 Not Found');
        echo 'File not found on server';
        exit();
    }
    
    // Set headers for download
    header('Content-Type: ' . $file_type);
    header('Content-Disposition: attachment; filename="' . basename($original_filename) . '"');
    header('Content-Length: ' . filesize($file_path));
    header('Cache-Control: no-cache, no-store, must-revalidate');
    header('Pragma: no-cache');
    header('Expires: 0');
    
    // Output file
    readfile($file_path);
    exit();
    
} catch (Exception $e) {
    error_log("Exception in download_article_attachment.php: " . $e->getMessage());
    header('HTTP/1.0 500 Internal Server Error');
    echo 'Server error';
    exit();
}

$conn->close();
?>
