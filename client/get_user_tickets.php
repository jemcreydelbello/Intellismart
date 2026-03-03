<?php
session_start();
header('Content-Type: application/json; charset=utf-8');

include 'connect.php';

// Support both logged-in users and guests
// For guests submitting tickets: we store email in client_email column
// For logged-in users: we use client_id in submitted_by column

$client_id = isset($_SESSION['client_id']) ? (int)$_SESSION['client_id'] : 0;
$email = isset($_SESSION['client_email']) ? $conn->real_escape_string($_SESSION['client_email']) : '';

// Also check if email is passed via GET parameter (for manual lookups)
if (empty($email) && isset($_GET['email'])) {
    $email = filter_var($_GET['email'], FILTER_SANITIZE_EMAIL);
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        echo json_encode(['success' => false, 'error' => 'Invalid email address']);
        exit;
    }
    $email = $conn->real_escape_string($email);
}

// If email is set, use it as primary lookup method
if (!empty($email)) {
    $sql = "SELECT 
        ticket_id,
        subject_,
        description_,
        status_,
        category_id,
        attachment,
        created_at,
        date_resolved
    FROM TICKETS 
    WHERE client_email = '$email'
    ORDER BY created_at DESC";
} elseif ($client_id > 0) {
    // Fallback to client_id if no email
    $sql = "SELECT 
        ticket_id,
        subject_,
        description_,
        status_,
        category_id,
        attachment,
        created_at,
        date_resolved
    FROM TICKETS 
    WHERE submitted_by = $client_id
    ORDER BY created_at DESC";
} else {
    // No way to identify user
    echo json_encode(['success' => true, 'tickets' => [], 'hasEmail' => false]);
    exit;
}

$result = $conn->query($sql);

if ($result) {
    $tickets = [];
    while ($row = $result->fetch_assoc()) {
        // Map status values
        $status = $row['status_'];
        if ($status === 'To be Reviewed') {
            $status = 'Pending';
        }
        
        $tickets[] = [
            'ticket_id' => $row['ticket_id'],
            'ticket_no' => 'TK' . str_pad($row['ticket_id'], 6, '0', STR_PAD_LEFT),
            'subject' => $row['subject_'],
            'description' => $row['description_'],
            'status' => $status,
            'attachment' => $row['attachment'],
            'created_at' => date('M d, Y H:i', strtotime($row['created_at'])),
            'date_resolved' => $row['date_resolved'] ? date('M d, Y', strtotime($row['date_resolved'])) : null
        ];
    }
    echo json_encode(['success' => true, 'tickets' => $tickets, 'hasEmail' => !empty($email)]);
} else {
    echo json_encode(['success' => false, 'error' => 'Database error: ' . $conn->error]);
}

$conn->close();
?>
