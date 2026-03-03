<?php
session_start();

// Allow POST only
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    exit;
}

header('Content-Type: application/json; charset=utf-8');
require_once 'connect.php';
require_once __DIR__ . '/includes/email_config.php';
require_once __DIR__ . '/includes/smtpmailer.php';

try {
    if (!$conn) {
        throw new Exception('Database connection failed.');
    }

    // Optional login - use client_id if logged in, otherwise NULL
    $user_id = isset($_SESSION['client_id']) ? (int) $_SESSION['client_id'] : null;

    // Get and validate inputs
    $category_id = (int) ($_POST['category'] ?? 0);
    $subject     = trim($_POST['subject'] ?? '');
    $message     = trim($_POST['message'] ?? '');
    $full_name   = trim($_POST['full_name'] ?? '');
    $email       = trim($_POST['email'] ?? '');

    // Validate all required fields
    if (!$category_id) {
        throw new Exception('Please select a category.');
    }
    if (!$subject) {
        throw new Exception('Subject is required.');
    }
    if (!$message) {
        throw new Exception('Message is required.');
    }
    if (!$full_name) {
        throw new Exception('Full name is required.');
    }
    if (!$email) {
        throw new Exception('Email is required.');
    }

    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        throw new Exception('Invalid email address.');
    }

    /// File upload (optional)
    $attachment_path = null;
    $upload_dir = __DIR__ . '/../admin/uploads/tickets/';
    $allowed_ext = ['pdf','doc','docx','txt','jpg','jpeg','png','gif','xls','xlsx'];
    $max_size = 10 * 1024 * 1024;

    if (!empty($_FILES['attachment']['name'])) {

        if ($_FILES['attachment']['error'] !== UPLOAD_ERR_OK) {
            throw new Exception('File upload failed.');
        }

        if ($_FILES['attachment']['size'] > $max_size) {
            throw new Exception('File exceeds 10MB limit.');
        }

        $ext = strtolower(pathinfo($_FILES['attachment']['name'], PATHINFO_EXTENSION));
        if (!in_array($ext, $allowed_ext)) {
            throw new Exception('File type not allowed.');
        }

        if (!is_dir($upload_dir) && !mkdir($upload_dir, 0755, true)) {
            throw new Exception('Upload directory not writable.');
        }

        $filename = 'ticket_' . time() . '_' . uniqid() . '.' . $ext;
        $target = $upload_dir . $filename;

        if (!move_uploaded_file($_FILES['attachment']['tmp_name'], $target)) {
            throw new Exception('Failed to save attachment.');
        }

        // Store absolute path instead of relative
        $attachment_path = $target;
    }
    // Insert ticket
    $sql = "
        INSERT INTO TICKETS
        (submitted_by, category_id, subject_, description_, client_name, client_email, status_, attachment, created_at)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, NOW())
    ";

    $stmt = $conn->prepare($sql);
    if (!$stmt) {
        throw new Exception('Prepare failed: ' . $conn->error);
    }

    $status = 'Pending';
    $stmt->bind_param(
        'iissssss',
        $user_id,
        $category_id,
        $subject,
        $message,
        $full_name,
        $email,
        $status,
        $attachment_path
    );

    if (!$stmt->execute()) {
        throw new Exception('Ticket submission failed.');
    }

    $ticket_id = $conn->insert_id;
    $ticket_number = 'TK' . str_pad($ticket_id, 6, '0', STR_PAD_LEFT);

    // Get category name before closing connection
    $category_name = 'Support';
    $cat_stmt = $conn->prepare("SELECT category_name FROM categories WHERE category_id = ?");
    if ($cat_stmt) {
        $cat_stmt->bind_param('i', $category_id);
        $cat_stmt->execute();
        $cat_result = $cat_stmt->get_result();
        if ($cat_result->num_rows > 0) {
            $cat_row = $cat_result->fetch_assoc();
            $category_name = $cat_row['category_name'];
        }
        $cat_stmt->close();
    }

    // Store email and name in session so user can view their tickets
    $_SESSION['client_email'] = $email;
    $_SESSION['client_name'] = $full_name;

    $stmt->close();
    
    // Send confirmation email to user using SimpleMailer
    sendTicketConfirmationEmail($full_name, $email, $ticket_number, $subject, $message, $category_name);
    
    $conn->close();

    echo json_encode([
        'success'       => true,
        'ticket_id'     => $ticket_id,
        'ticket_number' => $ticket_number
    ]);

} catch (Exception $e) {
    echo json_encode([
        'success' => false,
        'error'   => $e->getMessage()
    ]);
}

// Function to send ticket confirmation email using SMTPMailer
function sendTicketConfirmationEmail($full_name, $email, $ticket_number, $subject, $message, $category_name) {
    // Initialize SMTPMailer with SMTP config
    $mailer = new SMTPMailer(
        SMTP_HOST,
        SMTP_PORT,
        SMTP_USER,
        SMTP_PASSWORD,
        EMAIL_FROM,
        EMAIL_FROM_NAME
    );
    
    // Get current date/time
    $current_date = date('F d, Y H:i A');
    
    // Create HTML email body
    $html_body = "<!DOCTYPE html>
<html>
<head>
    <meta charset='UTF-8'>
    <style>
        body { font-family: Arial, sans-serif; line-height: 1.6; color: #333; }
        .container { max-width: 600px; margin: 0 auto; padding: 20px; }
        .header { background: linear-gradient(135deg, #559CDA 0%, #ED8028 100%); color: white; padding: 20px; border-radius: 8px 8px 0 0; text-align: center; }
        .header h1 { margin: 0; font-size: 24px; }
        .content { background: #f9f9f9; border: 1px solid #e0e0e0; border-radius: 0 0 8px 8px; padding: 20px; }
        .section { margin-bottom: 20px; }
        .section h2 { color: #559CDA; font-size: 16px; border-bottom: 2px solid #FFB58D; padding-bottom: 10px; margin-bottom: 10px; }
        .detail-row { display: flex; margin-bottom: 12px; }
        .detail-label { font-weight: bold; width: 120px; color: #666; }
        .detail-value { flex: 1; color: #333; word-break: break-word; }
        .message-box { background: white; padding: 15px; margin-top: 10px; border-radius: 4px; }
        .footer { text-align: center; font-size: 12px; color: #999; margin-top: 20px; padding-top: 20px; border-top: 1px solid #e0e0e0; }
        .button { display: inline-block; background: #559CDA; color: white; padding: 10px 20px; border-radius: 4px; text-decoration: none; margin-top: 15px; }
    </style>
</head>
<body>
    <div class='container'>
        <div class='header'>
            <h1>Ticket Submitted Successfully</h1>
        </div>
        <div class='content'>
            <p>Dear <strong>" . htmlspecialchars($full_name) . "</strong>,</p>
            
            <p>Thank you for contacting our support team. We have successfully received your support ticket and will review it shortly.</p>
            
            <div class='section'>
                <h2>Ticket Details</h2>
                <div class='detail-row'>
                    <span class='detail-label'>Ticket Number:</span>
                    <span class='detail-value'><strong>" . htmlspecialchars($ticket_number) . "</strong></span>
                </div>
                <div class='detail-row'>
                    <span class='detail-label'>Category:</span>
                    <span class='detail-value'>" . htmlspecialchars($category_name) . "</span>
                </div>
                <div class='detail-row'>
                    <span class='detail-label'>Subject:</span>
                    <span class='detail-value'>" . htmlspecialchars($subject) . "</span>
                </div>
                <div class='detail-row'>
                    <span class='detail-label'>Submitted:</span>
                    <span class='detail-value'>" . $current_date . "</span>
                </div>
                <div class='detail-row'>
                    <span class='detail-label'>Status:</span>
                    <span class='detail-value'><strong style='color: #ED8028 ;'>Pending</strong></span>
                </div>
            </div>
            
            <div class='section'>
                <h2>Your Message</h2>
                <div class='message-box'>
                    " . nl2br(htmlspecialchars($message)) . "
                </div>
            </div>
            
            <p>Our support team will respond to your ticket as soon as possible.</p>
            
            <p>Best regards,<br><strong>" . EMAIL_FROM_NAME . " Support Team</strong></p>
            
            <div class='footer'>
                <p>This is an automated message. Please do not reply to this email address.</p>
                <p>&copy; " . date('Y') . " " . EMAIL_FROM_NAME . ". All rights reserved.</p>
            </div>
        </div>
    </div>
</body>
</html>";

    // Send email with subject line
    $email_subject = "Support Ticket Confirmation - " . $ticket_number;
    $result = $mailer->sendGenericEmail($email, $email_subject, $html_body);
    
    if ($result) {
        error_log("Ticket confirmation email sent to: " . $email . " (Ticket: " . $ticket_number . ")");
    } else {
        error_log("Failed to send ticket confirmation email to: " . $email);
    }
    
    return $result;
}
