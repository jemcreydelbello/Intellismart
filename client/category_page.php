<?php
include "connect.php";

$cat_id = isset($_GET['cat_id']) ? intval($_GET['cat_id']) : 0;
if ($cat_id === 0) {
    die("Invalid category.");
}

$cat_stmt = $conn->prepare("SELECT category_id, category_name, description_, category_image FROM categories WHERE category_id = ?");
if (!$cat_stmt) {
    die("Database error: " . $conn->error);
}
$cat_stmt->bind_param('i', $cat_id);
$cat_stmt->execute();
$cat_result = $cat_stmt->get_result();

if ($cat_result->num_rows === 0) {
    die("Category not found.");
}

$category = $cat_result->fetch_assoc();

// Fix image path if it's relative
if (!empty($category['category_image']) && strpos($category['category_image'], 'http') === false) {
    $category['category_image'] = '../' . $category['category_image'];
}

$cat_stmt->close();

// Get articles for this category
$article_stmt = $conn->prepare("
    SELECT article_id, category_id, title, introduction, article_image, article_date, created_at, sort_order, article_type, status
    FROM articles 
    WHERE category_id = ? AND status = 'Published'
    ORDER BY COALESCE(sort_order, 999999), article_date DESC, created_at DESC
");
if (!$article_stmt) {
    die("Database error: " . $conn->error);
}
$article_stmt->bind_param('i', $cat_id);
$article_stmt->execute();
$article_result = $article_stmt->get_result();

$articles = [];
while ($row = $article_result->fetch_assoc()) {
    // Fetch tags for this article
    $tags = [];
    $tags_stmt = $conn->prepare("
        SELECT t.tag_id, t.tag_name 
        FROM tags t 
        INNER JOIN article_tags at ON t.tag_id = at.tag_id 
        WHERE at.article_id = ?
    ");
    if ($tags_stmt) {
        $tags_stmt->bind_param('i', $row['article_id']);
        $tags_stmt->execute();
        $tags_result = $tags_stmt->get_result();
        while ($tag_row = $tags_result->fetch_assoc()) {
            $tags[] = $tag_row['tag_name'];
        }
        $tags_stmt->close();
    }
    
    $row['tags'] = $tags;
    $articles[] = $row;
}

$article_stmt->close();

// Define article type display names and colors
$article_type_display = [
    'step_by_step' => [
        'name' => 'Step by Step Article',
        'bg_color' => 'bg-emerald-100',
        'text_color' => 'text-emerald-800'
    ],
    'simple_question' => [
        'name' => 'Simple Question',
        'bg_color' => 'bg-purple-100',
        'text_color' => 'text-purple-800'
    ],
    'standard' => [
        'name' => 'Standard Article',
        'bg_color' => 'bg-blue-100',
        'text_color' => 'text-blue-800'
    ]
];
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= htmlspecialchars($category['category_name']) ?> - HR Genie</title>
     <link rel="icon" type="image/jpeg" href="../admin/assets/img/intellismart.jpg">
    <script src="https://cdn.tailwindcss.com"></script>
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.13.1/font/bootstrap-icons.min.css">
    <link rel="stylesheet" href="style.css">
</head>

<body class="bg-[#f5f7fb]">
    <!-- Navbar -->
    <?php include "navbar.php"; ?>
    
    <div class="max-w-7xl mx-auto min-h-[calc(100vh-200px)]">

        <!-- Header Section -->
    <div class="border-gray-200 mb-4 pt-6 md:pt-10">
        <!-- Breadcrumb Navigation -->
       <div class="pl-5 md:pl-10">
       <?php
        $breadcrumbs = [
            ['label' => 'Home', 'url' => 'index.php'],
        ];
        include 'breadcrumb.php';
        ?>
       </div>

       <!-- Category Title -->
<h1 class="text-2xl md:text-4xl font-bold text-[#2c3e50] mb-1 pl-5 md:pl-10 pr-5 md:pr-10">
    <?= htmlspecialchars($category['category_name']) ?>
</h1>

<!-- Category Description -->
<p class="text-sm md:text-base text-gray-500 mb-3 leading-relaxed pl-5 md:pl-10 pr-5 md:pr-10">
    <?= !empty($category['description_']) 
        ? htmlspecialchars($category['description_']) 
        : 'Articles in ' . htmlspecialchars($category['category_name']) . '.' ?>
</p>

        <!-- Articles Section Header -->
        <div class="flex flex-col md:flex-row justify-between items-start md:items-center gap-4 pl-5 md:pl-10 pr-5 md:pr-10 mb-2">
            <!-- Article Count -->
            <div class="text-sm text-gray-600 font-medium">
                Show <span id="articleCount"><?= count($articles) ?></span> Articles
            </div>

            <!-- Search Bar -->
            <div class="relative w-full md:w-80">
                <input type="text" 
       id="categorySearchInput" 
       class="w-full pl-4 pr-10 py-2.5 border border-gray-300 rounded-md text-sm focus:outline-none focus:border-[#4f46e5] focus:ring-2 focus:ring-[#4f46e5]/10 transition-all" 
       placeholder="Search articles">
                <span class="absolute right-3 top-1/2 transform -translate-y-1/2 text-gray-400 pointer-events-none">
                    <i class="bi bi-search"></i>
                </span>
            </div>
        </div>

        <!-- Divider Line -->
        <hr class="border-gray-300">
    </div>
    <!-- Articles List -->
    <div class="flex flex-col gap-4 px-5 md:px-10" id="articlesList">
        <?php if (!empty($articles)): ?>
            <?php foreach ($articles as $article): ?>
                <div class="article-card bg-white border border-gray-200 rounded-lg p-5 cursor-pointer hover:shadow-md hover:-translate-y-0.5 transition-all" 
                     onclick="window.location.href='view_article.php?id=<?= $article['article_id'] ?>'">
                    <!-- Row 1: Title and article type -->
                <div class="flex flex-col md:flex-row justify-between items-start gap-4">
                    <h3 class="text-base md:text-lg font-bold text-[#2c3e50] flex-1 order-1"><?= htmlspecialchars($article['title']) ?></h3>
                </div>
                    
                    <!-- Row 2: Description Preview -->
                    <div class="text-xs md:text-sm text-gray-600 leading-relaxed line-clamp-3 mt-3">
                        <?php
                        $preview_text = '';
                        if (!empty($article['introduction'])) {
                            // Strip HTML tags, decode entities, and clean up whitespace
                            $clean_text = strip_tags($article['introduction']);
                            $clean_text = html_entity_decode($clean_text, ENT_QUOTES, 'UTF-8');
                            $clean_text = preg_replace('/\s+/', ' ', trim($clean_text));
                            $preview_text = substr($clean_text, 0, 140);
                            $preview_full_length = strlen($clean_text);
                        } else {
                            $preview_text = 'Read this article for more information.';
                            $preview_full_length = strlen($preview_text);
                        }
                        echo htmlspecialchars($preview_text);
                        ?>
                        <?php if ($preview_full_length > 160): ?>
                            <span class="text-blue-600 font-semibold cursor-pointer hover:text-blue-800 ml-1">See more...</span>
                        <?php endif; ?>
                    </div>
                    
                    <!-- Row 3: Date Only (Tags Hidden) -->
                    <div class="flex justify-between items-center mt-3 pt-2 border-t border-gray-200">
                        <!-- Date Column -->
                        <span class="text-gray-500 text-xs whitespace-nowrap ml-2">
                            Created on <?= date('M d, Y', strtotime($article['article_date'] ?? $article['created_at'])) ?>
                        </span>
                    </div>
                </div>
            <?php endforeach; ?>
        <?php else: ?>
            <div class="text-center py-10 bg-white rounded-lg text-gray-600">
                <p>No articles available under this category.</p>
            </div>
        <?php endif; ?>
    </div>
        </div>
       

    <!-- Footer -->
    <?php include "footer.php"; ?>

    <script>
        // Article search function
        const categorySearchInput = document.getElementById('categorySearchInput');
        const articlesList = document.getElementById('articlesList');
        const articleCards = articlesList.querySelectorAll('.article-card');
        const articleCount = document.getElementById('articleCount');

        categorySearchInput.addEventListener('input', function() {
            const searchTerm = this.value.toLowerCase().trim();
            let visibleCount = 0;
            
            articleCards.forEach(card => {
                const title = card.querySelector('h3') ? card.querySelector('h3').textContent.toLowerCase() : '';
                const preview = card.querySelector('div.text-sm') ? card.querySelector('div.text-sm').textContent.toLowerCase() : '';
                
                if (title.includes(searchTerm) || preview.includes(searchTerm)) {
                    card.style.display = 'flex';
                    visibleCount++;
                } else {
                    card.style.display = 'none';
                }
            });

            // Update article count
            articleCount.textContent = visibleCount;
        });
    </script>


<?php include 'chatbot_widget.php'; ?>

</body>
</html>