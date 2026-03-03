<?php
session_start();
include 'db.php';

header('Content-Type: application/json');

if (!isset($_GET['category_id'])) {
    echo json_encode(['success' => false, 'message' => 'Category ID required']);
    exit;
}

$category_id = intval($_GET['category_id']);

// Fetch articles and their average feedback ratings for the selected category
$articles_sql = "
    SELECT 
        a.article_id,
        a.title,
        COALESCE(AVG(CAST(af.is_helpful as DECIMAL(3,2))), 0) as average_rating,
        COALESCE(COUNT(af.rating_id), 0) as total_ratings
    FROM articles a
    LEFT JOIN article_feedback af ON a.article_id = af.article_id
    WHERE a.category_id = ? AND a.status = 'Published'
    GROUP BY a.article_id, a.title
    ORDER BY a.title ASC
";

$articles_stmt = $conn->prepare($articles_sql);
$articles_stmt->bind_param('i', $category_id);
$articles_stmt->execute();
$articles_result = $articles_stmt->get_result();

$articles = [];
while ($art_row = $articles_result->fetch_assoc()) {
    $articles[] = [
        'article_id' => $art_row['article_id'],
        'title' => $art_row['title'],
        'average_rating' => floatval($art_row['average_rating']),
        'total_ratings' => intval($art_row['total_ratings'])
    ];
}
$articles_stmt->close();

echo json_encode([
    'success' => true,
    'data' => $articles
]);
?>
