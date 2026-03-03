<?php
session_start();
error_reporting(E_ALL);
ini_set('display_errors', 0);
ini_set('log_errors', 1);
ini_set('error_log', __DIR__ . '/error_log.txt');

header('Content-Type: application/json; charset=utf-8');

if (!isset($_SESSION['admin_id'])) {
    echo json_encode(['success' => false, 'message' => 'Unauthorized access']);
    exit();
}

include 'db.php';

try {
    if ($_SERVER['REQUEST_METHOD'] === 'GET') {
        // Fetch attachments for an article
        $article_id = isset($_GET['article_id']) ? intval($_GET['article_id']) : 0;
        
        if ($article_id <= 0) {
            echo json_encode(['success' => false, 'message' => 'Invalid article ID']);
            exit();
        }
        
        $sql = "SELECT attachment_id, original_filename, file_size, file_type FROM article_attachments 
                WHERE article_id = ? ORDER BY uploaded_at DESC";
        $stmt = $conn->prepare($sql);
        $stmt->bind_param('i', $article_id);
        $stmt->execute();
        $result = $stmt->get_result();
        
        $attachments = [];
        while ($row = $result->fetch_assoc()) {
            $attachments[] = $row;
        }
        
        echo json_encode(['success' => true, 'attachments' => $attachments]);
        $stmt->close();
        
    } elseif ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $action = $_POST['action'] ?? '';
        
        if ($action === 'upload') {
            // Handle file upload
            $article_id = isset($_POST['article_id']) ? intval($_POST['article_id']) : 0;
            // Note: article_id can be 0 for staging (new articles not yet created)
            
            if (!isset($_FILES['file']) || $_FILES['file']['error'] === UPLOAD_ERR_NO_FILE) {
                echo json_encode(['success' => false, 'message' => 'No file selected']);
                exit();
            }
            
            $file = $_FILES['file'];
            $original_filename = $file['name'];
            $file_tmp = $file['tmp_name'];
            $file_size = $file['size'];
            $file_type = finfo_file(finfo_open(FILEINFO_MIME_TYPE), $file_tmp);
            
            // Allowed file types
            $allowed_types = [
                'application/pdf',
                'application/msword',
                'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
                'application/vnd.ms-powerpoint',
                'application/vnd.openxmlformats-officedocument.presentationml.presentation',
                'application/vnd.ms-excel',
                'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                'text/plain',
                'application/zip',
                'application/x-zip-compressed'
            ];
            
            $max_size = 50 * 1024 * 1024; // 50MB
            
            if (!in_array($file_type, $allowed_types)) {
                echo json_encode(['success' => false, 'message' => 'File type not allowed. Supported: PDF, DOC, DOCX, PPT, PPTX, XLS, XLSX, TXT, ZIP']);
                exit();
            }
            
            if ($file_size > $max_size) {
                echo json_encode(['success' => false, 'message' => 'File size exceeds 50MB limit']);
                exit();
            }
            
            // Create upload directory if it doesn't exist
            $upload_dir = 'uploads/attachments/';
            if (!is_dir($upload_dir)) {
                mkdir($upload_dir, 0755, true);
            }
            
            // Generate unique filename
            $file_ext = pathinfo($original_filename, PATHINFO_EXTENSION);
            $unique_filename = 'attachment_' . time() . '_' . uniqid() . '.' . $file_ext;
            $file_path = $upload_dir . $unique_filename;
            
            // Move uploaded file
            if (!move_uploaded_file($file_tmp, $file_path)) {
                echo json_encode(['success' => false, 'message' => 'Failed to upload file']);
                exit();
            }
            
            // Insert into database only if article_id is valid
            // For new articles (article_id = 0), we'll just store the file and return info
            // The article creation handler will create the DB records later
            if ($article_id > 0) {
                $sql = "INSERT INTO article_attachments (article_id, filename, original_filename, file_size, file_type, uploaded_at) 
                        VALUES (?, ?, ?, ?, ?, NOW())";
                $stmt = $conn->prepare($sql);
                
                if (!$stmt) {
                    echo json_encode(['success' => false, 'message' => 'Database error: ' . $conn->error]);
                    exit();
                }
                
                $stmt->bind_param('issis', $article_id, $unique_filename, $original_filename, $file_size, $file_type);
                
                if ($stmt->execute()) {
                    $attachment_id = $stmt->insert_id;
                    echo json_encode([
                        'success' => true,
                        'message' => 'File uploaded successfully',
                        'attachment_id' => $attachment_id,
                        'original_filename' => htmlspecialchars($original_filename),
                        'file_size' => $file_size,
                        'is_staging' => false
                    ]);
                } else {
                    // Delete the file if database insert fails
                    unlink($file_path);
                    echo json_encode(['success' => false, 'message' => 'Failed to save file information: ' . $stmt->error]);
                }
                
                $stmt->close();
            } else {
                // For new articles (staging), just return file info without DB record
                echo json_encode([
                    'success' => true,
                    'message' => 'File uploaded successfully (staging)',
                    'attachment_id' => 'staging_' . time() . '_' . uniqid(),
                    'filename' => $unique_filename,
                    'original_filename' => htmlspecialchars($original_filename),
                    'file_size' => $file_size,
                    'is_staging' => true
                ]);
            }
            
        } elseif ($action === 'delete') {
            // Handle file deletion
            $attachment_id = isset($_POST['attachment_id']) ? intval($_POST['attachment_id']) : 0;
            
            if ($attachment_id <= 0) {
                echo json_encode(['success' => false, 'message' => 'Invalid attachment ID']);
                exit();
            }
            
            // Get attachment details
            $sql = "SELECT filename FROM article_attachments WHERE attachment_id = ?";
            $stmt = $conn->prepare($sql);
            $stmt->bind_param('i', $attachment_id);
            $stmt->execute();
            $result = $stmt->get_result();
            
            if ($result->num_rows === 0) {
                echo json_encode(['success' => false, 'message' => 'Attachment not found']);
                exit();
            }
            
            $row = $result->fetch_assoc();
            $filename = $row['filename'];
            $file_path = 'uploads/attachments/' . $filename;
            
            $stmt->close();
            
            // Delete from database
            $sql = "DELETE FROM article_attachments WHERE attachment_id = ?";
            $stmt = $conn->prepare($sql);
            $stmt->bind_param('i', $attachment_id);
            
            if ($stmt->execute()) {
                // Delete physical file
                if (file_exists($file_path)) {
                    unlink($file_path);
                }
                echo json_encode(['success' => true, 'message' => 'Attachment deleted successfully']);
            } else {
                echo json_encode(['success' => false, 'message' => 'Failed to delete attachment: ' . $stmt->error]);
            }
            
            $stmt->close();
            
        } else {
            echo json_encode(['success' => false, 'message' => 'Invalid action']);
        }
        
    } else {
        echo json_encode(['success' => false, 'message' => 'Invalid request method']);
    }
    
} catch (Exception $e) {
    error_log("Exception in manage_attachments.php: " . $e->getMessage());
    echo json_encode(['success' => false, 'message' => 'Server error: ' . $e->getMessage()]);
}

$conn->close();
?>
