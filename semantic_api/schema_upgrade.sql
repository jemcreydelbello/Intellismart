-- Add embedding column to articles table if it doesn't exist
ALTER TABLE articles ADD COLUMN embedding LONGTEXT NULL COMMENT 'JSON array of embedding vector';
ALTER TABLE articles ADD COLUMN embedding_model VARCHAR(100) DEFAULT 'all-MiniLM-L6-v2';
ALTER TABLE articles ADD COLUMN embedding_generated_at TIMESTAMP NULL DEFAULT NULL;
ALTER TABLE articles ADD INDEX idx_has_embedding (embedding(1));

-- Create FAQ cache table for storing frequently asked questions
CREATE TABLE IF NOT EXISTS faq_cache (
    cache_id INT AUTO_INCREMENT PRIMARY KEY,
    question VARCHAR(500) NOT NULL,
    answer LONGTEXT NOT NULL,
    article_id INT,
    confidence VARCHAR(20),
    query_count INT DEFAULT 1,
    last_accessed TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (article_id) REFERENCES articles(article_id),
    INDEX idx_question (question(50)),
    INDEX idx_confidence (confidence)
);

-- Create confidence scoring table
CREATE TABLE IF NOT EXISTS search_analytics (
    search_id INT AUTO_INCREMENT PRIMARY KEY,
    query VARCHAR(500) NOT NULL,
    best_match_id INT,
    confidence_score DECIMAL(3, 2),
    response_strategy VARCHAR(50),
    user_feedback VARCHAR(20),
    searched_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (best_match_id) REFERENCES articles(article_id),
    INDEX idx_query (query(50)),
    INDEX idx_confidence_score (confidence_score),
    INDEX idx_strategy (response_strategy)
);
