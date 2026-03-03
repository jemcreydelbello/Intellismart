<?php
error_reporting(E_ALL);
ini_set('display_errors', '0');

session_start();
include 'db.php';

header('Content-Type: application/json');

try {
    // Fetch categories with their average feedback ratings
    $categories_sql = "
        SELECT 
            c.category_id,
            c.category_name,
            COALESCE(AVG(CAST(af.is_helpful as DECIMAL(3,2))), 0) as average_rating,
            COALESCE(COUNT(af.rating_id), 0) as total_ratings
        FROM categories c
        LEFT JOIN articles a ON c.category_id = a.category_id
        LEFT JOIN article_feedback af ON a.article_id = af.article_id
        GROUP BY c.category_id, c.category_name
        ORDER BY c.category_name ASC
    ";

    $result = $conn->query($categories_sql);

    if (!$result) {
        http_response_code(500);
        echo json_encode(['success' => false, 'message' => 'Database error: ' . $conn->error]);
        exit;
    }

    $categories = [];
    while ($row = $result->fetch_assoc()) {
        $categories[] = [
            'category_id' => (int)$row['category_id'],
            'category_name' => $row['category_name'],
            'average_rating' => floatval($row['average_rating']),
            'total_ratings' => (int)$row['total_ratings']
        ];
    }

    echo json_encode([
        'success' => true,
        'data' => $categories
    ]);
} catch (Exception $e) {
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Error: ' . $e->getMessage()]);
}
?>
