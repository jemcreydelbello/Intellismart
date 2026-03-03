"""
Semantic Search API for FAQ Chatbot
Uses sentence-transformers for embedding-based semantic search
"""

import os
import json
import numpy as np
import mysql.connector
from flask import Flask, request, jsonify
from flask_cors import CORS
from sentence_transformers import SentenceTransformer
from dotenv import load_dotenv
import logging

# Setup logging
logging.basicConfig(level=logging.INFO)
logger = logging.getLogger(__name__)

# Load environment variables
load_dotenv()

app = Flask(__name__)
CORS(app)

# Configuration
MODEL_NAME = os.getenv('MODEL_NAME', 'all-MiniLM-L6-v2')  # Lightweight model for CPU
CONFIDENCE_HIGH = 0.75
CONFIDENCE_MEDIUM = 0.55
CONFIDENCE_LOW = 0.40

# Database configuration
DB_CONFIG = {
    'host': os.getenv('DB_HOST', 'localhost'),
    'user': os.getenv('DB_USER', 'root'),
    'password': os.getenv('DB_PASSWORD', ''),
    'database': os.getenv('DB_NAME', 'FAQ')
}

# Load the embedding model
logger.info(f"Loading embedding model: {MODEL_NAME}")
try:
    model = SentenceTransformer(MODEL_NAME)
    logger.info("✓ Embedding model loaded successfully")
except Exception as e:
    logger.error(f"✗ Failed to load model: {e}")
    model = None


def get_db_connection():
    """Get MySQL database connection"""
    try:
        conn = mysql.connector.connect(**DB_CONFIG)
        return conn
    except mysql.connector.Error as err:
        logger.error(f"Database connection error: {err}")
        return None


def get_article_embeddings():
    """Retrieve all articles and their embeddings from database"""
    try:
        conn = get_db_connection()
        if not conn:
            return []
        
        cursor = conn.cursor(dictionary=True)
        cursor.execute("""
            SELECT 
                article_id,
                title,
                content,
                category,
                embedding
            FROM articles 
            WHERE embedding IS NOT NULL
        """)
        
        articles = []
        for row in cursor.fetchall():
            try:
                # Parse embedding from JSON string
                embedding = np.array(json.loads(row['embedding']))
                articles.append({
                    'id': row['article_id'],
                    'title': row['title'],
                    'content': row['content'],
                    'category': row['category'],
                    'embedding': embedding
                })
            except (json.JSONDecodeError, TypeError):
                logger.warning(f"Invalid embedding for article {row['article_id']}")
                continue
        
        cursor.close()
        conn.close()
        return articles
    
    except Exception as e:
        logger.error(f"Error retrieving embeddings: {e}")
        return []


def semantic_search(query, articles, top_k=5):
    """
    Perform semantic search using embeddings
    Returns articles ranked by cosine similarity
    """
    if not model or not articles:
        return []
    
    try:
        # Generate embedding for query
        query_embedding = model.encode(query, convert_to_numpy=True)
        
        results = []
        
        # Calculate cosine similarity with all article embeddings
        for article in articles:
            # Cosine similarity
            similarity = np.dot(query_embedding, article['embedding']) / (
                np.linalg.norm(query_embedding) * np.linalg.norm(article['embedding']) + 1e-10
            )
            
            results.append({
                'id': article['id'],
                'title': article['title'],
                'content': article['content'][:200],  # Preview
                'category': article['category'],
                'similarity': float(similarity),
                'confidence': get_confidence_level(similarity)
            })
        
        # Sort by similarity (descending)
        results.sort(key=lambda x: x['similarity'], reverse=True)
        
        return results[:top_k]
    
    except Exception as e:
        logger.error(f"Error during semantic search: {e}")
        return []


def get_confidence_level(similarity):
    """Determine confidence level based on similarity score"""
    if similarity >= CONFIDENCE_HIGH:
        return 'high'
    elif similarity >= CONFIDENCE_MEDIUM:
        return 'medium'
    elif similarity >= CONFIDENCE_LOW:
        return 'low'
    else:
        return 'very_low'


@app.route('/api/health', methods=['GET'])
def health():
    """Health check endpoint"""
    db_conn = get_db_connection()
    db_status = 'connected' if db_conn else 'disconnected'
    if db_conn:
        db_conn.close()
    
    return jsonify({
        'status': 'healthy',
        'model_loaded': model is not None,
        'database': db_status
    })


@app.route('/api/search', methods=['POST'])
def search():
    """
    Semantic search endpoint
    POST body: { "query": "user question", "top_k": 5 }
    """
    try:
        data = request.get_json()
        
        if not data or 'query' not in data:
            return jsonify({'error': 'Missing query parameter'}), 400
        
        query = data.get('query', '').strip()
        top_k = data.get('top_k', 5)
        
        if not query:
            return jsonify({'error': 'Empty query'}), 400
        
        if not model:
            return jsonify({'error': 'Model not loaded'}), 500
        
        # Get articles and embeddings
        articles = get_article_embeddings()
        
        if not articles:
            return jsonify({
                'success': True,
                'query': query,
                'results': [],
                'message': 'No articles found in database'
            })
        
        # Perform semantic search
        results = semantic_search(query, articles, top_k)
        
        # Determine response strategy based on confidence
        response = {
            'success': True,
            'query': query,
            'results': results,
            'best_match': results[0] if results else None,
            'strategy': determine_response_strategy(results)
        }
        
        return jsonify(response)
    
    except Exception as e:
        logger.error(f"Error in search endpoint: {e}")
        return jsonify({'error': str(e)}), 500


def determine_response_strategy(results):
    """
    Determine how to respond based on confidence scores
    """
    if not results:
        return 'no_match'
    
    best_confidence = results[0]['confidence']
    
    if best_confidence == 'high':
        return 'direct_answer'
    elif best_confidence == 'medium':
        return 'clarify_and_answer'
    elif best_confidence == 'low':
        return 'clarify_question'
    else:
        return 'no_match'


@app.route('/api/generate-embeddings', methods=['POST'])
def generate_embeddings():
    """
    Generate embeddings for articles without them
    Requires admin authentication
    """
    try:
        # TODO: Add authentication check
        auth_token = request.headers.get('Authorization')
        
        conn = get_db_connection()
        if not conn:
            return jsonify({'error': 'Database connection failed'}), 500
        
        cursor = conn.cursor(dictionary=True)
        
        # Get articles without embeddings
        cursor.execute("""
            SELECT article_id, title, content 
            FROM articles 
            WHERE embedding IS NULL OR embedding = ''
        """)
        
        articles_to_embed = cursor.fetchall()
        
        if not articles_to_embed:
            return jsonify({'message': 'All articles already have embeddings'})
        
        updated_count = 0
        
        for article in articles_to_embed:
            try:
                # Create embedding for title + content
                text_to_embed = f"{article['title']}. {article['content']}"
                embedding = model.encode(text_to_embed, convert_to_numpy=True)
                embedding_json = json.dumps(embedding.tolist())
                
                # Update database
                cursor.execute("""
                    UPDATE articles 
                    SET embedding = %s 
                    WHERE article_id = %s
                """, (embedding_json, article['article_id']))
                
                updated_count += 1
                logger.info(f"Generated embedding for article {article['article_id']}")
            
            except Exception as e:
                logger.error(f"Error embedding article {article['article_id']}: {e}")
                continue
        
        conn.commit()
        cursor.close()
        conn.close()
        
        return jsonify({
            'success': True,
            'articles_processed': len(articles_to_embed),
            'embeddings_generated': updated_count
        })
    
    except Exception as e:
        logger.error(f"Error in generate-embeddings: {e}")
        return jsonify({'error': str(e)}), 500


@app.route('/api/articles', methods=['GET'])
def get_articles():
    """Get all articles (admin use)"""
    try:
        conn = get_db_connection()
        if not conn:
            return jsonify({'error': 'Database connection failed'}), 500
        
        cursor = conn.cursor(dictionary=True)
        cursor.execute("""
            SELECT 
                article_id,
                title,
                category,
                LENGTH(content) as content_length,
                embedding IS NOT NULL as has_embedding,
                created_at
            FROM articles
            ORDER BY article_id DESC
        """)
        
        articles = cursor.fetchall()
        cursor.close()
        conn.close()
        
        return jsonify({
            'success': True,
            'total_articles': len(articles),
            'articles': articles
        })
    
    except Exception as e:
        logger.error(f"Error getting articles: {e}")
        return jsonify({'error': str(e)}), 500


if __name__ == '__main__':
    logger.info("🚀 Starting Semantic FAQ API on http://localhost:5001")
    app.run(host='0.0.0.0', port=5001, debug=True)
