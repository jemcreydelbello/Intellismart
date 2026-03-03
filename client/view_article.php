<?php

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

include "connect.php";

// Helper function to convert numbers to roman numerals
function toRomanNumeral($num) {
    $romanNumerals = array(
        1000 => 'M', 900 => 'CM', 500 => 'D', 400 => 'CD',
        100 => 'C', 90 => 'XC', 50 => 'L', 40 => 'XL',
        10 => 'X', 9 => 'IX', 5 => 'V', 4 => 'IV', 1 => 'I'
    );
    
    $num = intval($num);
    $result = '';
    
    foreach ($romanNumerals as $value => $numeral) {
        while ($num >= $value) {
            $result .= $numeral;
            $num -= $value;
        }
    }
    
    return $result;
}

// Check if user is logged in
$is_logged_in = isset($_SESSION['client_id']) && !empty($_SESSION['client_id']);

// Check if this is admin preview mode (allows viewing unpublished articles)
$is_admin_preview = isset($_GET['preview_mode']) && $_GET['preview_mode'] === 'admin' && isset($_SESSION['admin_id']);

$article_id = isset($_GET['id']) ? intval($_GET['id']) : 0;
$article = [];
$steps = [];
$article_image = null;
$related_articles = [];
$category_name = '';
$subcategory_name = '';

if ($article_id > 0) {
    $sql = "
        SELECT a.article_id, a.title, a.article_type, a.created_at, a.article_image, a.admin_id, a.introduction, a.category_id, a.status
        FROM articles a
        WHERE a.article_id = ?";
    
    // Only filter by published status if NOT in admin preview mode
    if (!$is_admin_preview) {
        $sql .= " AND a.status = 'Published'";
    }
    $sql .= "";

    
    $stmt = $conn->prepare($sql);
    if ($stmt === false) {
        die('Prepare failed: ' . htmlspecialchars($conn->error));
    }
    
    $stmt->bind_param('i', $article_id);
    if (!$stmt->execute()) {
        die('Execute failed: ' . htmlspecialchars($stmt->error));
    }
    $result = $stmt->get_result();
    
    if ($result && $result->num_rows > 0) {
        $article = $result->fetch_assoc();
        
        // Set article image - only if it's a valid single filename (not JSON)
        $article_image = null;
        if (!empty($article['article_image'])) {
            // Check if it's JSON (contains curly braces) - if so, ignore it
            if (strpos($article['article_image'], '{') === false && strpos($article['article_image'], '}') === false) {
                $article_image = '../admin/uploads/' . htmlspecialchars($article['article_image']);
            }
        } 
        
        // For standard articles, fetch description from article_standard table
        $standard_description = null;
        $standard_image = null;
        if ($article['article_type'] === 'standard') {
            $standard_stmt = $conn->prepare("SELECT description, standard_image FROM article_standard WHERE article_id = ?");
            if ($standard_stmt) {
                $standard_stmt->bind_param('i', $article_id);
                $standard_stmt->execute();
                $standard_result = $standard_stmt->get_result();
                if ($standard_result->num_rows > 0) {
                    $standard_row = $standard_result->fetch_assoc();
                    $standard_description = $standard_row['description'];
                    $standard_image = !empty($standard_row['standard_image']) 
                        ? '../admin/uploads/articles/' . htmlspecialchars($standard_row['standard_image'])
                        : null;
                }
                $standard_stmt->close();
            }
        }
        
        // Get category name for breadcrumb
        $cat_stmt = $conn->prepare("
            SELECT c.category_id, c.category_name 
            FROM categories c
            WHERE c.category_id = ?
        ");
        if ($cat_stmt) {
            $cat_stmt->bind_param('i', $article['category_id']);
            $cat_stmt->execute();
            $cat_result = $cat_stmt->get_result();
            if ($cat_result->num_rows > 0) {
                $cat_row = $cat_result->fetch_assoc();
                $article['category'] = $cat_row['category_name'];
                $article['category_id'] = $cat_row['category_id'];
                $category_name = $cat_row['category_name'];
            }
            $cat_stmt->close();
        }
        
        if ($article['article_type'] === 'standard') {
            // Content is already fetched from article_standard table
     
         } elseif ($article['article_type'] === 'step_by_step') {

            $steps_stmt = $conn->prepare("SELECT step_id, step_number, step_title, step_description, step_image FROM article_steps WHERE article_id = ? ORDER BY step_number ASC");
            if ($steps_stmt === false) {
                die('Prepare failed: ' . htmlspecialchars($conn->error));
            }
            $steps_stmt->bind_param('i', $article_id);
            if (!$steps_stmt->execute()) {
                die('Execute failed: ' . htmlspecialchars($steps_stmt->error));
            }
            $steps_result = $steps_stmt->get_result();
            if ($steps_result === false) {
                die('Get result failed: ' . htmlspecialchars($steps_stmt->error));
            }
            
            // Debug: Check how many rows
            error_log('Article ID: ' . $article_id . ', Article Type: ' . $article['article_type'] . ', Rows found: ' . $steps_result->num_rows);
            
            while ($step_row = $steps_result->fetch_assoc()) {
                $steps[] = $step_row;
            }
            $steps_stmt->close();
        } elseif ($article['article_type'] === 'simple_question') {
            $qa_stmt = $conn->prepare("SELECT question, answer FROM article_qa WHERE article_id = ?");
            if ($qa_stmt === false) {
                die('Prepare failed: ' . htmlspecialchars($conn->error));
            }
            $qa_stmt->bind_param('i', $article_id);
            if (!$qa_stmt->execute()) {
                die('Execute failed: ' . htmlspecialchars($qa_stmt->error));
            }
            $qa_result = $qa_stmt->get_result();
            if ($qa_result === false) {
                die('Get result failed: ' . htmlspecialchars($qa_stmt->error));
            }
            
            while ($qa_row = $qa_result->fetch_assoc()) {
                $steps[] = $qa_row;
            }
            $qa_stmt->close();
        }
        
       // Fetch related articles based on the same category OR same tags
        $article_tag_ids = [];
        
        // First, get all tags for the current article
        if ($article_id > 0) {
            $tags_stmt = $conn->prepare("
                SELECT t.tag_id 
                FROM tags t 
                INNER JOIN article_tags at ON t.tag_id = at.tag_id 
                WHERE at.article_id = ?
            ");
            if ($tags_stmt !== false) {
                $tags_stmt->bind_param('i', $article_id);
                $tags_stmt->execute();
                $tags_result = $tags_stmt->get_result();
                while ($tag_row = $tags_result->fetch_assoc()) {
                    $article_tag_ids[] = $tag_row['tag_id'];
                }
                $tags_stmt->close();
            }
        }
        
        // Fetch related articles: same category OR same tags
        if (!empty($article['category_id']) || !empty($article_tag_ids)) {
            $related_sql = "
                SELECT DISTINCT a.article_id, a.title 
                FROM articles a
                WHERE a.article_id != ?
                AND (";
            
            $params = [$article_id];
            $param_types = 'i';
            
            // Add category condition
            if (!empty($article['category_id'])) {
                $related_sql .= "a.category_id = ?";
                $params[] = $article['category_id'];
                $param_types .= 'i';
            }
            
            // Add tags condition
            if (!empty($article_tag_ids)) {
                if (!empty($article['category_id'])) {
                    $related_sql .= " OR ";
                }
                $related_sql .= "a.article_id IN (
                    SELECT DISTINCT at.article_id 
                    FROM article_tags at 
                    WHERE at.tag_id IN (" . implode(',', array_fill(0, count($article_tag_ids), '?')) . ")
                )";
                $params = array_merge($params, $article_tag_ids);
                $param_types .= str_repeat('i', count($article_tag_ids));
            }
            
            $related_sql .= ")";
            
            // Only filter by published status if NOT in admin preview mode
            if (!$is_admin_preview) {
                $related_sql .= " AND a.status = 'Published'";
            }
            $related_sql .= " LIMIT 5";
            
            $related_stmt = $conn->prepare($related_sql);
            if ($related_stmt !== false) {
                $related_stmt->bind_param($param_types, ...$params);
                $related_stmt->execute();
                $related_result = $related_stmt->get_result();
                while ($related_row = $related_result->fetch_assoc()) {
                    $related_articles[] = $related_row;
                }
                $related_stmt->close();
            }
        }

    }
    $stmt->close();
}


if (empty($article)) {
    // In preview mode, show error; in normal mode, redirect
    if ($is_admin_preview) {
        echo '<!DOCTYPE html><html><body style="padding: 20px; font-family: Arial;">';
        echo '<h2>Article not found</h2>';
        echo '<p>Article ID: ' . htmlspecialchars($article_id) . '</p>';
        echo '<p>Preview Mode: ' . ($is_admin_preview ? 'Yes (Admin)' : 'No (Public)') . '</p>';
        if (!isset($_SESSION['admin_id'])) {
            echo '<p style="color: red;"><strong>Warning:</strong> Admin session not set. Session admin_id: ' . (isset($_SESSION['admin_id']) ? 'SET' : 'NOT SET') . '</p>';
        }
        echo '</body></html>';
        exit;
    } else {
        header('Location: index.php');
        exit;
    }
}
?>
<?php
// Handle feedback submission
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['is_helpful'])) {
    // Set JSON header immediately for AJAX requests
    if (isset($_POST['ajax'])) {
        header('Content-Type: application/json');
    }
    
    $is_helpful = intval($_POST['is_helpful']);
    $visitor_token = isset($_POST['visitor_token']) ? trim($_POST['visitor_token']) : '';
    $feedback_article_id = isset($_POST['article_id']) ? intval($_POST['article_id']) : $article_id;
    
    // Debug logging
    error_log("Feedback handler - Article ID: " . $feedback_article_id . ", Token: " . substr($visitor_token, 0, 20) . ", Rating: " . $is_helpful);
    
    // Validate article_id
    if ($feedback_article_id <= 0) {
        if (isset($_POST['ajax'])) {
            echo json_encode(['success' => false, 'error' => 'Invalid article ID']);
            exit;
        }
    }
    
    // Validate rating is between 1-5
    if ($is_helpful < 1 || $is_helpful > 5) {
        if (isset($_POST['ajax'])) {
            echo json_encode(['success' => false, 'error' => 'Invalid rating']);
            exit;
        }
    }
    
    // Validate token
    if (empty($visitor_token)) {
        if (isset($_POST['ajax'])) {
            echo json_encode(['success' => false, 'error' => 'Invalid request']);
            exit;
        }
    } else {
        // Check if this visitor has already rated this article
        $check_sql = "SELECT rating_id FROM article_feedback WHERE article_id = ? AND visitor_token = ?";
        $check_stmt = $conn->prepare($check_sql);
        if (!$check_stmt) {
            error_log("Prepare error: " . $conn->error);
            if (isset($_POST['ajax'])) {
                echo json_encode(['success' => false, 'error' => 'Database error: ' . $conn->error]);
                exit;
            }
        }
        
        $check_stmt->bind_param('is', $feedback_article_id, $visitor_token);
        if (!$check_stmt->execute()) {
            error_log("Execute error: " . $check_stmt->error);
            if (isset($_POST['ajax'])) {
                echo json_encode(['success' => false, 'error' => 'Database error: ' . $check_stmt->error]);
                exit;
            }
        }
        
        $check_result = $check_stmt->get_result();
        $is_update = $check_result->num_rows > 0;
        
        if ($is_update) {
            // Update existing rating
            $update_sql = "UPDATE article_feedback SET is_helpful = ? WHERE article_id = ? AND visitor_token = ?";
            $update_stmt = $conn->prepare($update_sql);
            if (!$update_stmt) {
                error_log("Update prepare error: " . $conn->error);
                if (isset($_POST['ajax'])) {
                    echo json_encode(['success' => false, 'error' => 'Database error: ' . $conn->error]);
                    exit;
                }
            }
            
            $update_stmt->bind_param('iis', $is_helpful, $feedback_article_id, $visitor_token);
            if ($update_stmt->execute()) {
                error_log("Feedback updated successfully");
                $update_stmt->close();
                
                // Return JSON response for AJAX
                if (isset($_POST['ajax'])) {
                    echo json_encode(['success' => true, 'message' => 'Thank you for updating your rating!', 'isUpdate' => true]);
                    exit;
                }
            } else {
                error_log("Execute update error: " . $update_stmt->error);
                $update_stmt->close();
                if (isset($_POST['ajax'])) {
                    echo json_encode(['success' => false, 'error' => 'Failed to update feedback: ' . $update_stmt->error]);
                    exit;
                }
            }
        } else {
            // This is a new rating, insert it
            $feedback_sql = "INSERT INTO article_feedback (article_id, is_helpful, visitor_token) 
                            VALUES (?, ?, ?)";
            $feedback_stmt = $conn->prepare($feedback_sql);
            if (!$feedback_stmt) {
                error_log("Insert prepare error: " . $conn->error);
                if (isset($_POST['ajax'])) {
                    echo json_encode(['success' => false, 'error' => 'Database error: ' . $conn->error]);
                    exit;
                }
            }
            
            $feedback_stmt->bind_param('iis', $feedback_article_id, $is_helpful, $visitor_token);
            if ($feedback_stmt->execute()) {
                error_log("Feedback inserted successfully");
                $feedback_stmt->close();
                
                // Return JSON response for AJAX
                if (isset($_POST['ajax'])) {
                    echo json_encode(['success' => true, 'message' => 'Thank you for your rating!', 'isUpdate' => false]);
                    exit;
                }
            } else {
                error_log("Execute insert error: " . $feedback_stmt->error);
                $feedback_stmt->close();
                if (isset($_POST['ajax'])) {
                    echo json_encode(['success' => false, 'error' => 'Failed to save feedback: ' . $feedback_stmt->error]);
                    exit;
                }
            }
        }
        $check_stmt->close();
    }
}

// Fetch current user's feedback if logged in
$user_feedback = null;
if ($is_logged_in && $article_id > 0) {
    // Note: Since article_feedback doesn't track individual user feedback,
    // we can't retrieve user-specific feedback. This would require a dedicated feedback table.
    // For now, simply check if article has any feedback.
    $feedback_stats_sql = "SELECT COUNT(*) as total, SUM(is_helpful) as helpful_count FROM article_feedback WHERE article_id = ?";
    $feedback_stats_stmt = $conn->prepare($feedback_stats_sql);
    if ($feedback_stats_stmt) {
        $feedback_stats_stmt->bind_param('i', $article_id);
        $feedback_stats_stmt->execute();
        $feedback_stats_result = $feedback_stats_stmt->get_result();
        $feedback_stats_stmt->close();
    }
}

// Fetch feedback counts and average rating
$feedback_sql = "SELECT 
    AVG(CAST(is_helpful as DECIMAL(3,2))) as average_rating,
    COUNT(*) as total_feedback
    FROM article_feedback WHERE article_id = ?";
$feedback_stmt = $conn->prepare($feedback_sql);
$average_rating = 0;
$total_feedback = 0;
if ($feedback_stmt) {
    $feedback_stmt->bind_param('i', $article_id);
    $feedback_stmt->execute();
    $feedback_result = $feedback_stmt->get_result();
    if ($feedback_result->num_rows > 0) {
        $feedback_data = $feedback_result->fetch_assoc();
        $average_rating = floatval($feedback_data['average_rating'] ?? 0);
        $total_feedback = intval($feedback_data['total_feedback'] ?? 0);
    }
    $feedback_stmt->close();
}

// Return JSON if feedback counts are requested via AJAX
if (isset($_GET['get_feedback']) && $_GET['get_feedback'] === 'true') {
    header('Content-Type: application/json');
    echo json_encode([
        'average_rating' => round($average_rating, 1),
        'total_feedback' => $total_feedback
    ]);
    exit;
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= htmlspecialchars($article['title']) ?> - HR Genie</title>
    <link rel="icon" type="image/jpeg" href="../admin/assets/img/intellismart.jpg">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.13.1/font/bootstrap-icons.min.css">
    <script src="https://cdn.tailwindcss.com"></script>
    <link rel="stylesheet" href="style.css">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/quill@2.0.0/dist/quill.snow.css">
    <style>
        /* Toast Notification Styles */
        #ratingToast {
            position: fixed;
            top: 20px;
            right: 20px;
            padding: 16px 24px;
            border-radius: 8px;
            color: white;
            z-index: 10001;
            box-shadow: 0 4px 12px rgba(0,0,0,0.15);
            opacity: 0;
            transform: translateX(400px);
            transition: all 0.4s ease-in-out;
            display: flex;
            align-items: center;
            gap: 12px;
            font-size: 14px;
            max-width: 400px;
        }
        
        #ratingToast.show {
            opacity: 1;
            transform: translateX(0);
        }
        
        #ratingToast.success {
            background: #10b981;
        }
        
        #ratingToast.error {
            background: #ef4444;
        }
        
        #ratingToast.info {
            background: #3b82f6;
        }
        
        #ratingToast i {
            font-size: 18px;
        }
        
        /* Quill Editor Display Styles */
        .ql-editor {
            padding: 0 !important;
            font-size: 1rem;
            margin: 0 !important;
            margin-top: 0 !important;
            margin-block: 0 !important;
            margin-block-start: 0 !important;
            line-height: 1.6 !important;
            overflow: visible !important;
        }
        
        .ql-editor * {
            line-height: 1.6;
        }
        
        .ql-editor.ql-blank::before {
            display: none !important;
        }
        
        .ql-editor p {
            margin: 0 0 1rem 0 !important;
            line-height: 1.6 !important;
        }
        
        .ql-editor p:first-child {
            margin: 0 !important;
            margin-top: 0 !important;
            margin-block-start: 0 !important;
        }
        
        .ql-editor p:last-child {
            margin-bottom: 0 !important;
        }
        
        /* Remove top margin from first element in ql-editor */
        .ql-editor > :first-child {
            margin-top: 0 !important;
            margin-block-start: 0 !important;
            padding-top: 0 !important;
        }
        
        .ql-editor h1, .ql-editor h2, .ql-editor h3, .ql-editor h4, .ql-editor h5, .ql-editor h6 {
            margin: 1.5rem 0 0.5rem 0 !important;
            font-weight: bold;
            line-height: 1.4 !important;
        }
        
        .ql-editor > h1:first-child, .ql-editor > h2:first-child, .ql-editor > h3:first-child,
        .ql-editor > h4:first-child, .ql-editor > h5:first-child, .ql-editor > h6:first-child {
            margin-top: 0 !important;
        }
        
        .ql-editor ul, .ql-editor ol {
            margin: 0 0 1rem 1.5rem !important;
            line-height: 1.6 !important;
            padding-left: 1.5rem !important;
        }
        
        .ql-editor ul {
            list-style-type: disc !important;
        }
        
        .ql-editor ol {
            list-style-type: decimal !important;
        }
        
        .ql-editor li {
            line-height: 1.6 !important;
            margin-bottom: 0.5rem !important;
            list-style: inherit !important;
            display: list-item !important;
        }
        
        .ql-editor strong, .ql-editor b {
            font-weight: 700 !important;
            line-height: 1.6 !important;
        }
        
        .ql-editor em, .ql-editor i {
            font-style: italic !important;
            line-height: 1.6 !important;
        }
        
        .ql-editor blockquote {
            border-left: 4px solid #ccc;
            margin: 0 0 1rem 0 !important;
            padding-left: 1rem;
            line-height: 1.6 !important;
        }
        
        .ql-editor code {
            background-color: #f5f5f5;
            padding: 0.2rem 0.4rem;
            border-radius: 3px;
            font-family: monospace;
            line-height: 1.6 !important;
        }
        
        .ql-editor pre {
            background-color: #f5f5f5;
            padding: 1rem;
            border-radius: 5px;
            overflow-x: auto;
            margin-bottom: 1rem !important;
            max-width: 100%;
            word-wrap: break-word;
            line-height: 1.6 !important;
        }
        
        .ql-editor img {
            max-width: 100%;
            height: auto;
            border-radius: 5px;
            cursor: pointer;
        }
        
        .ql-editor a {
            color: #0066cc;
            text-decoration: underline;
            line-height: 1.6 !important;
        }
        
        .ql-editor a:hover {
            color: #0052a3;
        }
        
        /* Remove space before step descriptions */
        h3.text-lg.sm\:text-xl {
            margin-bottom: 0 !important;
        }
        
        .space-y-4 .ql-editor {
            margin-top: 0 !important;
            margin-block-start: 0 !important;
            padding-top: 0 !important;
            margin-top: -2.5rem !important;
        }
        
        .space-y-4 .ql-editor.pt-0.mt-0 {
            margin-top: 0 !important;
            padding-top: 0 !important;
            margin-top: -2.25rem !important;
        }
        
        .space-y-4 .ql-editor > :first-child {
            margin-top: 0 !important;
        }
        
        /* Override space-y padding */
        .space-y-4 > .ql-editor {
            margin-top: -2.5rem !important;
            padding-top: 0 !important;
        }
        
        /* Remove h3 margin completely */
        h3.mb-3.sm\:mb-4 {
            margin-bottom: 0 !important;
        }
        
        /* Remove space at top of standard article description */
        .text-gray-700.leading-relaxed.ql-editor {
            margin-top: 0 !important;
            margin-block-start: 0 !important;
            padding-top: 0 !important;
        }
        
        .text-gray-700.leading-relaxed.ql-editor > :first-child {
            margin-top: 0 !important;
            margin-block-start: 0 !important;
        }
        
        .text-gray-700.leading-relaxed.ql-editor > p:first-of-type {
            margin-top: 0 !important;
            margin-block-start: 0 !important;
            margin: 0 0 1rem 0 !important;
        }
        
        .text-gray-700.leading-relaxed.ql-editor p:first-child {
            margin-top: 0 !important;
            margin-block-start: 0 !important;
            margin: 0 0 1rem 0 !important;
        }
        
        /* Active TOC indicator */
        .toc-link { position: relative; padding-right: 12px; display: block; transition: all 0.3s ease; }
        .toc-link::before { content: ''; position: absolute; right: 0; top: 0; bottom: 0; width: 3px; background-color: transparent; transition: background-color 0.3s ease; border-radius: 2px; }
        .toc-link.active::before { background-color: #2563eb; }
        .toc-link.active { color: #1e40af; font-weight: 600; }
        
        /* Article hero image responsive */
        .article-hero-image { height: auto !important; max-height: 60vh; }
    </style>
    <script>
    function refreshArticleContent() {
            const articleId = <?= $article_id ?>;
            
            fetch(`get_article_content.php?id=${articleId}&type=<?= $article['article_type'] ?>`)
                .then(response => response.json())
                .then(data => {
                    if (data.success) {
                        // Update content based on article type
                        const contentDiv = document.querySelector('.prose');
                        if (contentDiv) {
                            contentDiv.innerHTML = data.html;
                        }
                        
                        // If it's a step article, update table of contents
                        if (<?= $article['article_type'] === 'step_by_step' ? 'true' : 'false' ?>) {
                            updateTableOfContents(data.steps);
                        }
                    }
                })
                .catch(error => console.log('Auto-refresh check completed'));
        }
        
    //Refresh every 30 seconds
        
        function updateTableOfContents(steps) {
            const tocNav = document.querySelector('nav');
            if (tocNav) {
                tocNav.innerHTML = steps.map(step => 
                    `<a href="#step-${step.step_id}" class="block text-sm text-blue-600 hover:text-blue-800 hover:underline transition-colors">
                        ${step.step_title}
                    </a>`
                ).join('');
            }
        }
</script>
</head>
<body class="bg-[#f5f7fb] flex flex-col min-h-screen">

    <!-- Navbar -->
    <?php include "navbar.php"; ?>

    <!-- Main Content -->
    <div class="flex-1 w-full">
        <!-- Header Section -->
        <div class="bg-gray-50 border-b border-gray-200">
            <div class="w-full md:w-11/12 mx-auto px-3 sm:px-5 md:px-10 py-4 md:py-6">
              <!-- Breadcrumb Navigation -->
            <?php
                $breadcrumbs = [
                    ['label' => 'Home', 'url' => 'index.php'],
                    ['label' => htmlspecialchars($category_name), 'url' => 'category_page.php?cat_id=' . ($article['category_id'] ?? '')]
                ];
                include 'breadcrumb.php';
                ?>

                <!-- Title -->
                <div class="flex items-center gap-2 md:gap-3">
                    <h1 class="text-[28px] sm:text-[28px] md:text-3xl lg:text-4xl font-bold text-[#2c3e50] mb-3 md:mb-4"><?= htmlspecialchars($article['title']) ?></h1>
                    <?php if ($is_admin_preview && $article['status'] !== 'Published'): ?>
                        <span class="inline-block px-2 py-1 bg-yellow-100 text-yellow-800 rounded-full text-xs font-semibold">
                            <i class="bi bi-exclamation-circle mr-1"></i>DRAFT
                        </span>
                    <?php endif; ?>
                </div>

               <!-- Meta Info: Category and Date -->
                <div class="flex items-center gap-2 sm:gap-4 flex-wrap">
                    <span class="px-2 sm:px-3 py-1 bg-blue-100 text-blue-700 rounded-full text-xs sm:text-sm font-medium">
                        <i class="bi bi-folder mr-1 sm:mr-2"></i><?= htmlspecialchars($article['category'] ?? 'General') ?>
                    </span>
                    <span class="text-xs sm:text-sm text-gray-600">
                        <i class="bi bi-calendar mr-2"></i><?= ($is_admin_preview && $article['status'] !== 'Published') ? 'Last updated' : 'Published' ?> on <?= date('F d, Y', strtotime($article['created_at'])) ?>
                    </span>
                </div>
            </div>
        </div>

     
    <!-- Article Layout Grid -->
    <div class="w-full">
          <!-- ROW 1: Article Image (Full Width) -->
         <?php if ($article_image): ?>
            <div class="w-full md:w-11/12 mx-auto px-3 sm:px-5 md:px-10">
                <img src="<?= htmlspecialchars($article_image) ?>" alt="<?= htmlspecialchars($article['title']) ?>" class="article-hero-image w-full h-screen object-cover hover:opacity-90 transition-opacity rounded-lg">
            </div>
        <?php endif; ?>

         <!-- ROW 2: Introduction (Left Column) - Only for Standard and Simple Question Articles -->
        <?php if (!empty($article['introduction']) && ($article['article_type'] === 'standard' || $article['article_type'] === 'simple_question')): ?>
            <div class="w-full md:w-11/12 mx-auto px-3 sm:px-5 md:px-10 py-4 sm:py-6 md:py-8">
            <div class="flex gap-8 items-start lg:items-start flex-col lg:flex-row">
                <!-- Main Content -->
                <div class="flex-1 min-w-0">
                        <div class="ql-editor text-gray-700 leading-relaxed text-base sm:text-base md:text-base" style="line-height: 1.8; color: #333;">
                            <?= $article['introduction'] ?>
                        </div>
                    </div>
                </div>
            </div>
        <?php endif; ?>

       <!-- ROW 3: Article Content -->
        <div class="w-full md:w-11/12 mx-auto px-3 sm:px-5 md:px-10 py-4 sm:py-6 md:py-8">
            <div class="flex gap-8 items-start lg:items-start flex-col lg:flex-row">
                <!-- Main Content -->
                <div class="flex-1 min-w-0">
                    <div class="prose prose-sm max-w-none">
                        <?php if ($article['article_type'] === 'standard'): ?>
    <!-- Standard Article -->
    <div class="space-y-6">
        <!-- Standard Article Image -->
        <?php if ($standard_image): ?>
            <div class="border-2 border-gray-300 rounded-lg overflow-hidden mb-8">
                <img src="<?= htmlspecialchars($standard_image) ?>" alt="<?= htmlspecialchars($article['title']) ?>" class="w-full h-auto object-cover cursor-pointer hover:opacity-90 transition-opacity" onclick="openImageModal(this.src, this.alt)">
            </div>
        <?php endif; ?>
        
       <!-- Standard Article Description -->
        <div class="text-gray-700 leading-relaxed ql-editor text-base sm:text-base">
            <?= $standard_description ?? '' ?>
        </div>
    </div>

                           <?php elseif ($article['article_type'] === 'simple_question'): ?>
                            <!-- Q&A Article -->
                            <div class="space-y-6">
                                <?php foreach ($steps as $qa): ?>
                                        <div class="space-y-4">
                                        <!-- Question Table -->
                                        <table class="w-full border border-blue-200 rounded-lg overflow-hidden shadow-sm bg-blue-50">
                                            <tbody>
                                                <tr class="bg-gradient-to-r from-blue-50 via-blue-50 to-blue-100 border-b border-blue-200">
                                                    <td class="px-4 sm:px-6 md:px-8 py-3 md:py-4">
                                                        <div class="flex items-center gap-2 sm:gap-3">
                                                            <i class="bi bi-info-circle text-blue-600 text-xl sm:text-2xl flex-shrink-0"></i>
                                                            <h3 class="text-sm sm:text-base font-bold text-blue-700 uppercase tracking-wide">Question</h3>
                                                        </div>
                                                    </td>
                                                </tr>
                                                <tr>
                                                    <td class="px-4 sm:px-6 md:px-8 py-4 sm:py-5 md:py-6 bg-blue-50">
                                                        <div class="text-gray-800 font-semibold text-base sm:text-base leading-relaxed ql-editor">
                                                            <?= $qa['question'] ?>
                                                        </div>
                                                    </td>
                                                </tr>
                                            </tbody>
                                        </table>

                                        <!-- Answer Table -->
                                        <table class="w-full border border-green-200 rounded-lg overflow-hidden shadow-sm bg-green-50">
                                            <tbody>
                                                <tr class="bg-gradient-to-r from-green-50 via-green-50 to-emerald-100 border-b border-green-200">
                                                    <td class="px-4 sm:px-6 md:px-8 py-3 md:py-4">
                                                        <div class="flex items-center gap-2 sm:gap-3">
                                                            <i class="bi bi-check-circle text-green-600 text-xl sm:text-2xl flex-shrink-0"></i>
                                                            <h3 class="text-sm sm:text-base font-bold text-green-700 uppercase tracking-wide">Answer</h3>
                                                        </div>
                                                    </td>
                                                </tr>
                                                <tr>
                                                    <td class="px-4 sm:px-6 md:px-8 py-4 sm:py-5 md:py-6 bg-green-50">
                                                        <div class="text-gray-800 leading-relaxed ql-editor text-base sm:text-base">
                                                            <?= $qa['answer'] ?>
                                                        </div>
                                                    </td>
                                                </tr>
                                            </tbody>
                                        </table>
                                        </div>
                                <?php endforeach; ?>
                            </div>

                            <?php elseif ($article['article_type'] === 'step_by_step'): ?>
                             <!-- Step-by-Step Article -->
                            <div class="space-y-8">
                                <!-- Introduction for Step-by-Step (First Row) -->
                                <?php if (!empty($article['introduction'])): ?>
                                    <div id="article-introduction" class="mb-6 sm:mb-8 pb-6 sm:pb-8 border-b border-gray-200">
                                        <div class="ql-editor text-gray-700 leading-relaxed text-base sm:text-base" style="line-height: 1.8; color: #333;">
                                            <?= $article['introduction'] ?>
                                        </div>
                                    </div>
                                <?php endif; ?>
                                  <?php foreach ($steps as $step): ?>
                                    <!-- Step Title -->
                                    <div>
                                    
                                        <h3 class="text-lg sm:text-xl font-bold text-[#2c3e50] mb-3 sm:mb-4" id="step-<?= $step['step_id'] ?>">
                                            <?= toRomanNumeral($step['step_number']) ?>. <?= htmlspecialchars($step['step_title']) ?>
                                        </h3>

                                        <!-- Step Content - Single Column Layout -->
                                        <div class="space-y-4">
                                            <!-- Step Description -->
                                            <div class="ql-editor pt-0 mt-0 text-base sm:text-base">
                                                <?= $step['step_description'] ?>
                                            </div>
                                                                                    
                                            <!-- Step Image -->
                                            <?php if (!empty($step['step_image'])): ?>
                                                <div class="border-2 border-gray-300 rounded-lg p-2 sm:p-3 md:p-4 bg-gray-50">
                                                    <img src="<?= htmlspecialchars('/FAQ/admin/uploads/articles/' . $step['step_image']) ?>" alt="<?= htmlspecialchars($step['step_title']) ?>" class="w-full rounded-md object-cover cursor-pointer hover:opacity-90 transition-opacity" onclick="openImageModal(this.src, this.alt)" onerror="this.src='/FAQ/assets/img/placeholder.png">
                                                </div>
                                            <?php endif; ?>
                                        </div>
                                    </div>
                                    
                                    <!-- Divider between steps -->
                                    <?php if ($step !== end($steps)): ?>
                                        <hr class="border-gray-200 my-8">
                                    <?php endif; ?>
                                <?php endforeach; ?>
                            </div>
                        <?php endif; ?>
                    </div>
                    
                    <!-- Attachments Section -->
                    <?php 
                    // Fetch attachments for this article
                    $attachments_sql = "SELECT attachment_id, original_filename, file_size FROM article_attachments WHERE article_id = ? ORDER BY uploaded_at DESC";
                    $attachments_stmt = $conn->prepare($attachments_sql);
                    if ($attachments_stmt) {
                        $attachments_stmt->bind_param('i', $article_id);
                        $attachments_stmt->execute();
                        $attachments_result = $attachments_stmt->get_result();
                        
                        if ($attachments_result->num_rows > 0):
                    ?>
                    <div class="mt-10 pt-8 border-t border-gray-200">
                        <h3 style="font-size: 1.25rem; font-weight: 700; color: #1F2937; margin-bottom: 1.5rem; display: flex; align-items: center; gap: 0.75rem;">
                            <svg width="24" height="24" viewBox="0 0 24 24" fill="none" style="color: #3B82F6;">
                                <path d="M9 12H15M9 16H15M17 3H5C3.9 3 3 3.9 3 5V19C3 20.1 3.9 21 5 21H19C20.1 21 21 20.1 21 19V7L17 3Z" fill="currentColor"/>
                            </svg>
                            Resources & Attachments
                        </h3>
                        <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                            <?php while ($attachment = $attachments_result->fetch_assoc()): 
                                $ext = strtoupper(pathinfo($attachment['original_filename'], PATHINFO_EXTENSION));
                                $fileSizeKB = round($attachment['file_size'] / 1024, 2);
                            ?>
                            <a href="../admin/download_article_attachment.php?id=<?= $attachment['attachment_id'] ?>" 
                               class="flex items-center gap-3 p-3 sm:p-4 bg-gradient-to-r from-blue-50 to-orange-50 border border-blue-200 rounded-lg hover:shadow-md hover:border-blue-300 transition-all duration-200">
                                <div style="width: 40px; height: 40px; display: flex; align-items: center; justify-content: center; background: linear-gradient(90deg, #3B82F6 0%, #F97316 100%); color: white; border-radius: 6px; font-size: 0.7rem; font-weight: bold; flex-shrink: 0;">
                                    <?= substr($ext, 0, 3) ?>
                                </div>
                                <div class="flex-1 min-w-0">
                                    <div class="font-500 text-gray-800 text-sm sm:text-base truncate"><?= htmlspecialchars($attachment['original_filename']) ?></div>
                                    <div class="text-gray-600 text-xs sm:text-sm"><?= $fileSizeKB ?> KB</div>
                                </div>
                                <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" class="text-blue-500 flex-shrink-0">
                                    <path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"></path>
                                    <polyline points="7 10 12 15 17 10"></polyline>
                                    <line x1="12" y1="15" x2="12" y2="3"></line>
                                </svg>
                            </a>
                            <?php endwhile; ?>
                        </div>
                    </div>
                    <?php 
                        endif;
                        $attachments_stmt->close();
                    }
                    ?>
                </div>

                  <!-- Sticky Sidebar -->
                <aside id="sidebarArticleInfo" class="hidden lg:block w-72 flex-shrink-0 sticky top-[100px] h-fit">
                    <div class="bg-white border border-gray-200 rounded-lg p-6 shadow-sm">            
                        <!-- Table of Contents for Step Articles -->
                        <?php if ($article['article_type'] === 'step_by_step'): ?>
                            <h3 class="font-bold text-base lg:text-lg text-gray-800 mb-3 lg:mb-4">
                                <i class="bi bi-list-check mr-2 text-blue-500"></i>Table of Contents
                            </h3>
                             <nav class="space-y-2 lg:space-y-3 mb-6 pb-6 border-b border-gray-200">
                                <!-- Introduction Link for Step-by-Step -->
                                <?php if (!empty($article['introduction'])): ?>
                                    <a href="#article-introduction" class="toc-link text-sm text-blue-600 hover:text-blue-800 transition-colors">
                                        Introduction
                                    </a>
                                <?php endif; ?>
                                
                                <?php foreach ($steps as $step): ?>
                                    <a href="#step-<?= $step['step_id'] ?>" class="toc-link text-sm text-blue-600 hover:text-blue-800 transition-colors">
                                        <?= toRomanNumeral($step['step_number']) ?>. <?= htmlspecialchars($step['step_title']) ?>
                                    </a>
                                <?php endforeach; ?>
                            </nav>
                        <?php endif; ?>

                                                <!-- Related Articles -->
                        <?php if (!empty($related_articles)): ?>
                            <div class="mb-6 pb-6 border-b border-gray-200">
                                <h4 class="font-semibold text-gray-800 mb-2 lg:mb-3 text-xs lg:text-sm">
                                    <i class="bi bi-link-45deg mr-2 text-blue-500"></i>Related Articles
                                </h4>
                                <div class="space-y-2">
                                    <?php foreach ($related_articles as $related): ?>
                                        <a href="view_article.php?id=<?= $related['article_id'] ?>" class="block text-sm text-blue-600 hover:text-blue-800 hover:underline transition-colors line-clamp-2">
                                            <?= htmlspecialchars($related['title']) ?>
                                        </a>
                                    <?php endforeach; ?>
                                </div>
                            </div>
                        <?php endif; ?>

                  

                        <!-- Share Section -->
                        <div>
                            <h4 class="font-semibold text-gray-800 mb-2 lg:mb-3 text-xs lg:text-sm">Share</h4>
                            <div class="flex gap-3">
                                <button onclick="shareArticle('twitter')" class="flex-1 px-3 py-2 bg-gray-100 hover:bg-blue-50 text-gray-700 rounded text-sm transition-colors" title="Share on Twitter">
                                    <i class="bi bi-twitter"></i>
                                </button>
                                <button onclick="shareArticle('linkedin')" class="flex-1 px-3 py-2 bg-gray-100 hover:bg-blue-50 text-gray-700 rounded text-sm transition-colors" title="Share on LinkedIn">
                                    <i class="bi bi-linkedin"></i>
                                </button>
                                <button onclick="shareArticle('copy')" class="flex-1 px-3 py-2 bg-gray-100 hover:bg-blue-50 text-gray-700 rounded text-sm transition-colors" title="Copy Link">
                                    <i class="bi bi-link-45deg"></i>
                                </button>
                            </div>
                        </div>
                    </div>
                </aside>
            </div>

        </div>

        <!-- Feedback Section - Two Column Layout -->
        <div class="w-full md:w-11/12 mx-auto px-3 sm:px-5 md:px-10 py-4 sm:py-6 md:py-8 pb-6 md:pb-8">
            <div class="flex gap-4 md:gap-8 items-start flex-col lg:flex-row">
                <!-- Feedback Column -->
                <div class="flex-1 w-full min-w-0 bg-white rounded-lg p-4 sm:p-5 md:p-6">
                    <div class="flex items-center gap-2 sm:gap-3 md:gap-4 flex-wrap flex-col sm:flex-row">
                        <span class="text-sm sm:text-base text-gray-700 font-medium w-full sm:w-auto">How would you rate this article?</span>
                        
                        <!-- 5 Star Rating -->
                        <div id="starRating" class="flex gap-1 sm:gap-2">
                            <?php for ($i = 1; $i <= 5; $i++): ?>
                                <button class="feedback-star text-2xl sm:text-3xl transition-all hover:scale-110" data-rating="<?= $i ?>" title="Rate <?= $i ?> stars">
                                    <i class="bi bi-star text-gray-300"></i>
                                </button>
                            <?php endfor; ?>
                        </div>
                        
                        <!-- Rating Display -->
                        <div class="flex items-center gap-1 sm:gap-2 ml-auto">
                            <span id="ratingText" class="text-sm sm:text-base font-semibold text-blue-600">
                                <?php if ($total_feedback > 0): ?>
                                    <?= round($average_rating, 1) ?>/5 (<?= $total_feedback ?> rate<?= $total_feedback !== 1 ? 's' : '' ?>)
                                <?php else: ?>
                                    No ratings yet
                                <?php endif; ?>
                            </span>
                        </div>
                    </div>
                </div>

                <!-- Empty Column (matching sidebar width) -->
                <div class="hidden lg:block w-72 flex-shrink-0"></div>
            </div>
        </div>

        <!-- Related Articles Section - Mobile/Tablet View -->
        <?php if (!empty($related_articles)): ?>
            <div class="w-full md:w-11/12 mx-auto px-3 sm:px-5 md:px-10 py-4 sm:py-6 md:py-8 lg:hidden">
                <div class="bg-white border border-gray-200 rounded-lg p-4 sm:p-5 md:p-6 shadow-sm">
                    <h4 class="font-semibold text-gray-800 mb-3 text-sm">
                        <i class="bi bi-link-45deg mr-2 text-blue-500"></i>Related Articles
                    </h4>
                    <div class="space-y-2">
                        <?php foreach ($related_articles as $related): ?>
                            <a href="view_article.php?id=<?= $related['article_id'] ?>" class="block text-sm text-blue-600 hover:text-blue-800 hover:underline transition-colors line-clamp-2">
                                <?= htmlspecialchars($related['title']) ?>
                            </a>
                        <?php endforeach; ?>
                    </div>
                </div>
            </div>
        <?php endif; ?>
                     <!-- Image Modal -->
    <div id="imageModal" class="hidden fixed inset-0 bg-black bg-opacity-50 flex items-center justify-center p-4" style="z-index: 9999;" onclick="closeImageModal(event)">
                <div id="modalContainer" class="bg-white rounded-lg shadow-xl w-auto max-w-4xl max-h-[90vh] overflow-hidden transition-all duration-300 flex flex-col" onclick="event.stopPropagation()">
            <div class="flex justify-between items-center p-4 border-b border-gray-200 flex-shrink-0">
                <h3 id="modalImageAlt" class="text-lg font-semibold text-gray-800 flex-1 truncate"></h3>
                <div class="flex gap-2 ml-4">
                    
                    <button onclick="closeImageModal()" class="text-gray-500 hover:text-gray-700 text-2xl p-2 hover:bg-gray-100 rounded transition-colors flex-shrink-0" title="Close">
                        <i class="bi bi-x"></i>
                    </button>
                </div>
            </div>
                        <div id="modalContent" class="flex items-center justify-center bg-gray-100 flex-1">
                <img id="modalImage" src="" alt="" class="max-w-full max-h-full object-contain">
            </div>
        </div>
    </div>   

    <!-- Footer -->
    <?php include "footer.php"; ?>

    <script>
        function shareArticle(platform) {
            const title = "<?= htmlspecialchars(addslashes($article['title'])) ?>";
            const url = window.location.href;
            
            if (platform === 'twitter') {
                window.open(`https://twitter.com/intent/tweet?text=${encodeURIComponent(title)}&url=${encodeURIComponent(url)}`, '_blank', 'width=600,height=400');
            } else if (platform === 'linkedin') {
                window.open(`https://www.linkedin.com/sharing/share-offsite/?url=${encodeURIComponent(url)}`, '_blank', 'width=600,height=400');
            } else if (platform === 'copy') {
                navigator.clipboard.writeText(url).then(() => {
                    showRatingToast('📋 Link copied to clipboard!', 'success', 2500);
                }).catch(() => {
                    showRatingToast('Failed to copy link', 'error', 2500);
                });
            }
        }

        // Smart sticky sidebar with active section indicator
        document.addEventListener('DOMContentLoaded', function() {
            const sidebar = document.getElementById('sidebarArticleInfo');
            const navbar = document.querySelector('nav.navbar');
            const navbarHeight = navbar ? navbar.offsetHeight : 70;

            window.addEventListener('scroll', updateActiveTocLink);
            
            // Initial call on page load
            updateActiveTocLink();
        });

            function updateActiveTocLink() {
            const links = document.querySelectorAll('.toc-link');
            const navbar = document.querySelector('nav.navbar');
            const navbarHeight = navbar ? navbar.offsetHeight : 70;
            const offset = navbarHeight + 150;

            let currentActive = null;
            let closestDistance = Infinity;

            links.forEach(link => {
                const targetId = link.getAttribute('href').substring(1);
                const targetElement = document.getElementById(targetId);

                if (targetElement) {
                    const rect = targetElement.getBoundingClientRect();
                    const distance = Math.abs(rect.top - offset);
                    
                    // Find the section closest to the viewport top
                    // Changed condition to also include sections slightly below the offset
                    if (rect.top <= offset + 100 && rect.top > -500 && distance < closestDistance) {
                        closestDistance = distance;
                        currentActive = link;
                    }
                }
            });

            // Remove active class from all links
            links.forEach(link => link.classList.remove('active'));

            // Add active class to current section
            if (currentActive) {
                currentActive.classList.add('active');
            }
        }
    
         // Enable smooth scrolling for anchor links
        document.documentElement.style.scrollBehavior = 'smooth';
        document.documentElement.style.scrollPaddingTop = '120px';

        function openImageModal(src, alt) {
            const modal = document.getElementById('imageModal');
            const modalImage = document.getElementById('modalImage');
            const modalImageAlt = document.getElementById('modalImageAlt');
            
            modalImage.src = src;
            modalImage.alt = alt;
            modalImageAlt.textContent = alt;
            modal.classList.remove('hidden');
            document.body.style.overflow = 'hidden';
        }

        function closeImageModal(event) {
            if (event && event.target.id !== 'imageModal') return;
            
            const modal = document.getElementById('imageModal');
            modal.classList.add('hidden');
            document.body.style.overflow = 'auto';
        }

        // Close modal with Escape key
        document.addEventListener('keydown', function(event) {
            if (event.key === 'Escape') {
                closeImageModal();
            }
        });

    // Global rating variables
    let visitorToken = localStorage.getItem('visitor_token');
    let starBtns = null;
    let articleId = <?= $article_id ?>;
    let userRatings = {};
    let currentRating = 0;
    let hoverRating = 0;
    
    function updateStarDisplay(rating, isHover) {
        if (!starBtns || starBtns.length === 0) return;
        
        starBtns.forEach(btn => {
            const btnRating = parseInt(btn.getAttribute('data-rating'));
            const icon = btn.querySelector('i');
            
            if (btnRating <= rating) {
                icon.classList.remove('bi-star');
                icon.classList.add('bi-star-fill');
                icon.style.color = isHover ? '#FFC107' : '#FFD700';
            } else {
                icon.classList.add('bi-star');
                icon.classList.remove('bi-star-fill');
                icon.style.color = '#D3D3D3';
            }
        });
    }
    
    document.addEventListener('DOMContentLoaded', function() {
        // Initialize visitor token
        if (!visitorToken) {
            visitorToken = 'visitor_' + Math.random().toString(36).substr(2, 9) + '_' + Date.now();
            localStorage.setItem('visitor_token', visitorToken);
        }
        
        starBtns = document.querySelectorAll('.feedback-star');
        
        // Only proceed if star buttons exist
        if (starBtns.length === 0) {
            console.log('No star buttons found');
            return;
        }
        
        // Track user ratings to know if they already voted and can edit
        userRatings = JSON.parse(localStorage.getItem('user_ratings') || '{}');
        currentRating = userRatings[articleId] || 0;
        
        starBtns.forEach(btn => {
            const rating = parseInt(btn.getAttribute('data-rating'));
            
            btn.addEventListener('mouseenter', function() {
                hoverRating = rating;
                updateStarDisplay(rating, true);
            });
            
            btn.addEventListener('mouseleave', function() {
                hoverRating = 0;
                updateStarDisplay(currentRating, false);
            });
            
            btn.addEventListener('click', function(e) {
                e.preventDefault();
                submitRating(rating, visitorToken);
            });
        });
        
        // Show current rating if already voted
        if (currentRating > 0) {
            updateStarDisplay(currentRating, false);
        }
    });
    
    function submitRating(rating, visitorToken) {
        console.log('submitRating called - Article ID:', articleId, 'Rating:', rating, 'Token:', visitorToken);
        
        if (!articleId || articleId <= 0) {
            console.error('Invalid article ID:', articleId);
            showRatingToast('Error: Invalid article ID. Please refresh the page.', 'error', 4000);
            return;
        }
        
        if (rating < 1 || rating > 5) {
            console.error('Invalid rating:', rating);
            showRatingToast('Error: Invalid rating.', 'error', 4000);
            return;
        }
        
        const formData = new FormData();
        formData.append('is_helpful', rating);
        formData.append('visitor_token', visitorToken);
        formData.append('article_id', articleId);
        formData.append('ajax', 'true');
        
        console.log('Sending rating with data:', { articleId, rating, token: visitorToken });
        
        fetch('<?= $_SERVER['REQUEST_URI'] ?>', {
            method: 'POST',
            body: formData
        })
        .then(response => {
            console.log('Response received - Status:', response.status, 'ContentType:', response.headers.get('content-type'));
            
            if (!response.ok) {
                throw new Error('HTTP ' + response.status + ': ' + response.statusText);
            }
            
            // Get response as text first to debug
            return response.text().then(text => {
                console.log('Raw response text length:', text.length, 'First 200 chars:', text.substring(0, 200));
                
                if (!text) {
                    throw new Error('Empty response from server');
                }
                
                try {
                    return JSON.parse(text);
                } catch (e) {
                    console.error('JSON parse error:', e);
                    throw new Error('Invalid JSON response: ' + text.substring(0, 150));
                }
            });
        })
        .then(data => {
            console.log('Parsed response data:', data);
            
            if (data.success) {
                // UPDATE STARS IMMEDIATELY
                currentRating = rating;
                updateStarDisplay(rating, false);
                
                // Store user's rating for this article
                userRatings = JSON.parse(localStorage.getItem('user_ratings') || '{}');
                userRatings[articleId] = rating;
                localStorage.setItem('user_ratings', JSON.stringify(userRatings));
                
                // Show success message
                const message = data.isUpdate ? ' Rating updated successfully!' : 'Thank you for your rating!';
                showRatingToast(message, 'success', 3000);
                
                // Refresh average rating display (asynchronously, doesn't block star update)
                fetch('<?= $_SERVER['REQUEST_URI'] ?>?get_feedback=true')
                    .then(response => response.json())
                    .then(data => {
                        const ratingText = document.getElementById('ratingText');
                        if (ratingText) {
                            if (data.total_feedback > 0) {
                                ratingText.textContent = data.average_rating.toFixed(1) + '/5 (' + data.total_feedback + ' rate' + (data.total_feedback !== 1 ? 's' : '') + ')';
                            }
                        }
                    })
                    .catch(err => console.log('Could not update rating:', err));
            } else {
                showRatingToast('Error: ' + (data.error || 'Failed to submit rating'), 'error', 4000);
            }
        })
        .catch(error => {
            console.error('Rating submission error:', error);
            console.error('Error message:', error.message);
            showRatingToast('Error submitting rating: ' + error.message, 'error', 4000);
        });
    }
    </script>

    <!-- Rating Toast Notification -->
    <div id="ratingToast" class="hidden">
        <i class="bi bi-check-circle"></i>
        <span id="ratingToastMessage">Thank you for your rating!</span>
    </div>

    <!-- Include Chatbot Widget -->
    <?php include 'chatbot_widget.php'; ?>

    <script>
    function showRatingToast(message, type = 'success', duration = 3000) {
        const toast = document.getElementById('ratingToast');
        const toastMessage = document.getElementById('ratingToastMessage');
        const icon = toast.querySelector('i');
        
        if (toast && toastMessage) {
            toastMessage.textContent = message;
            
            // Update icon based on type
            icon.className = 'bi ';
            if (type === 'success') {
                icon.classList.add('bi-check-circle');
            } else if (type === 'error') {
                icon.classList.add('bi-exclamation-circle');
            } else {
                icon.classList.add('bi-info-circle');
            }
            
            // Update styling
            toast.className = '';
            toast.classList.add(type, 'show');
            
            setTimeout(() => {
                toast.classList.remove('show');
                setTimeout(() => {
                    toast.className = 'hidden';
                }, 400);
            }, duration);
        }
    }
    </script>

</body>
</html>