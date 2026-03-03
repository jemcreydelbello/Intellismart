#!/usr/bin/env python3
"""
Enhanced RAG Chatbot using LangChain + Chroma + HuggingFace + Local LLM
Semantic search-based FAQ chatbot with human-like conversational responses
"""

import json
import logging
import random
import time
import os
import shutil
import re
from datetime import datetime
from typing import List, Dict
from threading import Thread
from queue import Queue

import requests
from flask import Flask, request, jsonify
from flask_cors import CORS

# LangChain + Chroma + HuggingFace imports
from langchain_community.vectorstores import Chroma
from langchain_community.embeddings import HuggingFaceEmbeddings
from langchain_core.documents import Document
from langchain.prompts import PromptTemplate
from langchain.chains import RetrievalQA
from langchain_community.llms import Ollama

# Logging configuration
logging.basicConfig(
    level=logging.INFO,
    format='%(asctime)s - %(name)s - %(levelname)s - %(message)s'
)
logger = logging.getLogger(__name__)

# Flask app configuration
app = Flask(__name__)
CORS(app)

# Global RAG chatbot instance
rag_chatbot = None


class RAGChatbot:
    """Enhanced RAG Chatbot using LangChain + Chroma + HuggingFace + Ollama"""
    
    def __init__(self, faq_api_url="http://localhost/FAQ/rasa_api.php?action=all_articles", use_ollama=True):
        """Initialize RAG chatbot with LangChain stack"""
        self.faq_api_url = faq_api_url
        self.categories_api_url = "http://localhost/FAQ/client/get_categories.php"
        self.embeddings = None
        self.vector_db = None
        self.vector_db_direct = None  # Direct reference for similarity scoring
        self.retriever = None
        self.qa_chain = None
        self.llm = None
        self.documents = []
        self.articles = []
        self.categories = []  # Store categories for category-based queries
        self.use_ollama = use_ollama
        
        logger.info("Initializing Enhanced RAG Chatbot with LangChain + Chroma + HuggingFace + Local LLM...")
        
        # Initialize embeddings model
        try:
            logger.info("Loading HuggingFace embeddings model (all-MiniLM-L6-v2)...")
            self.embeddings = HuggingFaceEmbeddings(
                model_name="sentence-transformers/all-MiniLM-L6-v2",
                encode_kwargs={"normalize_embeddings": True}
            )
            logger.info("✓ HuggingFace embeddings initialized successfully")
        except Exception as e:
            logger.error(f"✗ Failed to initialize embeddings: {e}")
            raise
        
        # Load FAQ articles and categories
        self.load_faq_articles()
        self.load_categories()
        
        # Initialize LLM if Ollama available
        if self.use_ollama:
            self.initialize_llm()
    
    def initialize_llm(self):
        """Initialize Ollama LLM for conversational responses"""
        try:
            logger.info("Attempting to connect to Ollama for local LLM...")
            # Check if Ollama is running
            try:
                response = requests.get("http://localhost:11434/api/tags", timeout=5)
                if response.status_code == 200:
                    logger.info("✓ Ollama detected! Using local LLM...")
                    try:
                        self.llm = Ollama(
                            model="mistral",  # or try "neural-chat", "dolphin-mixtral"
                            base_url="http://localhost:11434",
                            temperature=0.7,
                            top_p=0.9
                        )
                        
                        # Create custom prompt template for FAQ-aware responses
                        # This prompt guides the LLM to understand hierarchical article structure
                        self.qa_prompt = PromptTemplate(
                            template="""You are a helpful FAQ assistant with access to a structured knowledge base.
You have been given FAQ content that may include:
- Article titles and categories
- Step-by-step procedures (with multiple steps)
- Step titles and detailed content
- Tables, lists, and detailed explanations within steps

CRITICAL INSTRUCTIONS:
1. ALWAYS provide COMPLETE answers - include ALL relevant information from the context
2. If the context provides multiple steps, explain them ALL (don't truncate)
3. If the context has definitions, examples, or lists, include them
4. Search across ALL levels: article title → step title → full step content
5. Be specific about which step or section the information comes from
6. DO NOT leave out important details or sections

If the question has multiple parts, answer EACH part completely.
If the context contains a table or structured list, present it clearly.
If there are numbered steps or points, list them ALL.

IMPORTANT:
- Answer ONLY based on the provided FAQ context
- Be thorough and complete - don't abbreviate
- If the context does NOT contain relevant information, say: "I don't have information about that in my knowledge base. Please contact support or ask another question."
- Cite which step/section you're referring to for multi-step articles

Context from FAQ:
{context}

User Question: {question}

Complete Answer (include all relevant details):""",
                            input_variables=["context", "question"]
                        )
                        
                        # Create QA chain
                        self.qa_chain = RetrievalQA.from_chain_type(
                            llm=self.llm,
                            chain_type="stuff",
                            retriever=self.retriever,
                            return_source_documents=True,
                            chain_type_kwargs={"prompt": self.qa_prompt},
                            verbose=True
                        )
                        logger.info("✓ QA Chain created successfully with Ollama")
                    except Exception as chain_err:
                        logger.warning(f"⚠ Failed to create QA chain: {chain_err}. Using basic retrieval mode.")
                        self.use_ollama = False
                else:
                    logger.warning("⚠ Ollama not responding properly, falling back to basic retrieval")
                    self.use_ollama = False
            except requests.exceptions.RequestException as req_err:
                logger.warning(f"⚠ Ollama not available on localhost:11434. Using basic retrieval mode.")
                logger.info("   To enable enhanced responses, install Ollama from https://ollama.ai")
                self.use_ollama = False
        except Exception as e:
            logger.warning(f"⚠ Failed to initialize LLM: {e}. Using basic retrieval mode.")
            self.use_ollama = False
    
    def clean_html(self, html_text: str) -> str:
        """Clean HTML tags and convert to readable text"""
        if not html_text:
            return ""
        
        # Remove script and style tags
        text = re.sub(r'<script[^>]*>.*?</script>', '', html_text, flags=re.DOTALL | re.IGNORECASE)
        text = re.sub(r'<style[^>]*>.*?</style>', '', text, flags=re.DOTALL | re.IGNORECASE)
        
        # Replace common tags with line breaks for readability
        text = re.sub(r'<br\s*/?>', '\n', text, flags=re.IGNORECASE)
        text = re.sub(r'</p>', '\n', text, flags=re.IGNORECASE)
        text = re.sub(r'</div>', '\n', text, flags=re.IGNORECASE)
        text = re.sub(r'</li>', '\n', text, flags=re.IGNORECASE)
        text = re.sub(r'<li[^>]*>', '• ', text, flags=re.IGNORECASE)
        text = re.sub(r'</tr>', '\n', text, flags=re.IGNORECASE)
        text = re.sub(r'<td[^>]*>|<th[^>]*>', '\t', text, flags=re.IGNORECASE)
        
        # Replace &nbsp; and other HTML entities
        text = text.replace('&nbsp;', ' ')
        text = text.replace('&amp;', '&')
        text = text.replace('&lt;', '<')
        text = text.replace('&gt;', '>')
        text = text.replace('&quot;', '"')
        text = text.replace('&#39;', "'")
        
        # Remove remaining HTML tags
        text = re.sub(r'<[^>]+>', '', text)
        
        # Clean up whitespace
        text = re.sub(r'\n\s*\n', '\n', text)  # Remove excessive line breaks
        text = re.sub(r' +', ' ', text)  # Remove multiple spaces
        text = text.strip()
        
        return text
        
    def _split_content_by_definitions(self, content: str) -> List[str]:
        """Split content into semantic chunks (definitions, rules, lists)"""
        chunks = []
        current_chunk = []
        lines = content.split('\n')
        
        for line in lines:
            line_stripped = line.strip()
            # Split on numbered items, definitions (lines with colons), section headers
            if (line_stripped and 
                (line_stripped[0].isdigit() and ('.' in line_stripped[:3] or ')' in line_stripped[:3]) or
                 ':' in line_stripped and len(line_stripped) < 100 or
                 line_stripped.isupper() and len(line_stripped) < 50)):
                # Start of new semantic unit
                if current_chunk:
                    chunks.append('\n'.join(current_chunk).strip())
                    current_chunk = []
            
            if line_stripped:
                current_chunk.append(line)
        
        # Add final chunk
        if current_chunk:
            chunks.append('\n'.join(current_chunk).strip())
        
        return [c for c in chunks if len(c) > 30]  # Filter out very short chunks
    
    def create_step_by_step_documents(self, article: Dict) -> List[Document]:
        """Create fine-grained documents for step-by-step articles
        
        For each step, creates detailed documents by:
        - Splitting content into semantic chunks (definitions, rules, lists)
        - Creating separate documents for better keyword matching
        - Including article/step context for hierarchical search
        """
        documents = []
        
        tags_list = article.get('tags', [])
        tags_str = ', '.join(tags_list) if isinstance(tags_list, list) else str(tags_list)
        article_id = str(article.get('article_id', article.get('id', '')))
        title = str(article.get('title', 'N/A'))
        category = str(article.get('category', 'N/A'))
        introduction = article.get('introduction', '')
        
        # Create introduction document
        if introduction.strip():
            intro_clean = self.clean_html(introduction)
            if intro_clean.strip():
                intro_doc_content = f"""Article Title: {title}
Category: {category}

Introduction:
{intro_clean}

Tags: {tags_str}"""
                
                intro_doc = Document(
                    page_content=intro_doc_content.strip(),
                    metadata={
                        'article_id': article_id,
                        'article_title': title,
                        'category': category,
                        'tags': tags_str,
                        'article_type': 'step_by_step',
                        'section_type': 'introduction',
                        'search_context': f"{title} {category} introduction"
                    }
                )
                documents.append(intro_doc)
        
        # Create a document for each step with rich context
        steps = article.get('steps', [])
        for step in steps:
            step_id = step.get('step_id', '')  # IMPORTANT: Get step_id for anchor generation
            step_num = step.get('step_number', 0)
            step_title = step.get('step_title', '')
            step_desc = step.get('step_description', '')
            
            # Clean HTML from step description
            step_desc_clean = self.clean_html(step_desc)
            
            if not step_desc_clean.strip():
                logger.warning(f"Step {step_num} of article {article_id} has no content after HTML cleaning")
                continue
            
            # Split step content into semantic chunks for better keyword matching
            content_chunks = self._split_content_by_definitions(step_desc_clean)
            
            # Build comprehensive content that includes all search contexts
            step_doc_content = f"""Article Title: {title}
Category: {category}
Step Number: {step_num}
Step Title: {step_title}

Content:
{step_desc_clean}

Tags: {tags_str}"""
            
            step_doc = Document(
                page_content=step_doc_content.strip(),
                metadata={
                    'article_id': article_id,
                    'article_title': title,
                    'category': category,
                    'tags': tags_str,
                    'article_type': 'step_by_step',
                    'section_type': 'step',
                    'step_number': str(step_num),
                    'step_id': str(step_id),  # IMPORTANT: Store step_id for anchor links
                    'step_title': step_title,
                    'search_context': f"{title} {category} step {step_num} {step_title}"
                }
            )
            documents.append(step_doc)
            
            # Create additional focused documents for each semantic chunk
            for chunk_idx, chunk in enumerate(content_chunks):
                if len(chunk) > 50:  # Only create chunk docs for substantial content
                    chunk_doc = Document(
                        page_content=f"{step_title}\n\n{chunk}",
                        metadata={
                            'article_id': article_id,
                            'article_title': title,
                            'category': category,
                            'tags': tags_str,
                            'article_type': 'step_by_step',
                            'section_type': 'chunk',
                            'step_number': str(step_num),
                            'step_id': str(step_id),  # IMPORTANT: Store step_id for chunk too
                            'step_title': step_title,
                            'chunk_index': chunk_idx,
                            'search_context': f"{title} {step_title} {chunk[:100]}"
                        }
                    )
                    documents.append(chunk_doc)
        
        return documents
        
    def create_standard_articles_documents(self, article: Dict) -> List[Document]:
        """Create documents for standard and simple_question articles"""
        documents = []
        
        tags_list = article.get('tags', [])
        tags_str = ', '.join(tags_list) if isinstance(tags_list, list) else str(tags_list)
        article_id = str(article.get('article_id', article.get('id', '')))
        title = str(article.get('title', 'N/A'))
        category = str(article.get('category', 'N/A'))
        article_type = article.get('article_type', '')
        content = article.get('content', '')
        introduction = article.get('introduction', '')
        
        # Clean HTML from content
        content_clean = self.clean_html(content)
        intro_clean = self.clean_html(introduction)
        
        # Combine introduction and content
        full_content = f"{intro_clean}\n{content_clean}".strip()
        
        if not full_content.strip():
            logger.warning(f"Article {article_id} has no content")
            return documents
        
        doc_content = f"""Article Title: {title}
Category: {category}
Article Type: {article_type}

{full_content}

Tags: {tags_str}"""
        
        doc = Document(
            page_content=doc_content.strip(),
            metadata={
                'article_id': article_id,
                'article_title': title,
                'category': category,
                'tags': tags_str,
                'article_type': article_type,
                'search_context': f"{title} {category}"
            }
        )
        documents.append(doc)
        
        return documents
        
    def load_faq_articles(self):
        """Load FAQ articles from PHP API and create Chroma vector database"""
        try:
            logger.info("Loading FAQ articles from API...")
            response = requests.get(self.faq_api_url, timeout=10)
            response.raise_for_status()
            
            data = response.json()
            # API returns {success, articles, count} structure
            articles = data.get('articles', []) if isinstance(data, dict) else data
            
            if not articles:
                logger.warning("No articles received from API")
                return
            
            self.articles = articles
            logger.info(f"✓ Loaded {len(articles)} articles from FAQ API")
            
            # Convert articles to LangChain documents with improved handling
            self.documents = []
            article_count = 0
            
            for article in articles:
                article_type = article.get('article_type', '')
                
                # Process each article type differently for better semantic understanding
                if article_type == 'step_by_step':
                    # Create multiple documents: one for intro + one per step
                    # This allows searching for content regardless of step structure
                    article_docs = self.create_step_by_step_documents(article)
                    self.documents.extend(article_docs)
                else:
                    # For standard and simple_question articles, create single document
                    article_docs = self.create_standard_articles_documents(article)
                    self.documents.extend(article_docs)
                
                article_count += 1
            
            logger.info(f"✓ Processed {article_count} articles")
            logger.info(f"✓ Created {len(self.documents)} searchable documents (HTML-cleaned, hierarchically organized)")
            
            # Create Chroma vector database
            logger.info("Creating Chroma vector database...")
            try:
                # Delete existing collection to ensure fresh indexing with new steps
                try:
                    chroma_path = "./chroma_db"
                    if os.path.exists(chroma_path):
                        logger.info("Clearing old Chroma database for fresh indexing...")
                        shutil.rmtree(chroma_path)
                except Exception as e:
                    logger.warning(f"Could not clear old Chroma DB: {e}")
                
                self.vector_db = Chroma.from_documents(
                    documents=self.documents,
                    embedding=self.embeddings,
                    persist_directory="./chroma_db",
                    collection_name="faq_articles"
                )
                logger.info("✓ Chroma vector database created successfully")
                
                # Create retriever with MMR (Maximum Marginal Relevance) for better quality
                # MMR balances relevance with diversity
                # Increased k to get more contextual documents for hierarchical search
                self.retriever = self.vector_db.as_retriever(
                    search_type="mmr",
                    search_kwargs={"k": 10, "fetch_k": 20}
                )
                logger.info("✓ Retriever initialized (MMR search with k=10, fetch_k=20 for comprehensive hierarchical search)")
                
                # Also store direct vector DB reference for similarity scoring
                self.vector_db_direct = self.vector_db
                
            except Exception as e:
                logger.error(f"✗ Failed to create vector database: {e}")
                raise
            
        except requests.RequestException as e:
            logger.error(f"✗ Failed to fetch articles from API: {e}")
            raise
        except json.JSONDecodeError as e:
            logger.error(f"✗ Invalid JSON response from API: {e}")
            raise
    
    def load_categories(self):
        """Load FAQ categories with descriptions"""
        try:
            logger.info("Loading FAQ categories...")
            response = requests.get(self.categories_api_url, timeout=10)
            response.raise_for_status()
            
            data = response.json()
            if data.get('success'):
                self.categories = data.get('categories', [])
                logger.info(f"✓ Loaded {len(self.categories)} categories")
            else:
                logger.warning("Failed to load categories from API")
                self.categories = []
        except Exception as e:
            logger.warning(f"⚠ Could not load categories: {e}")
            self.categories = []
    
    def detect_category_query(self, user_query: str) -> Dict:
        """Check if user is asking ABOUT a specific category (direct inquiry only)
        
        NOTE: Database schema has been simplified. This now falls back to semantic search
        for better context matching across all articles and sections.
        """
        # Use semantic search instead of direct category matching for better results
        return {'is_category_query': False}
    
    def detect_subcategory_query(self, user_query: str) -> Dict:
        """Check if user is asking ABOUT a specific subcategory (not searching within it)
        
        NOTE: Subcategories have been removed from the database schema.
        This method now always returns False to fall back to semantic search.
        """
        # Subcategories no longer exist in the database - always use semantic search
        return {'is_subcategory_query': False}
    
    def is_greeting(self, text: str) -> bool:
        """Check if text is a greeting"""
        greetings = {
            'hello', 'hi', 'hey', 'greetings', 'good morning', 'good afternoon',
            'good evening', 'how are you', 'what\'s up', 'yo', 'hola', 'bonjour'
        }
        return text.lower().strip() in greetings
    
    def get_greeting_response(self) -> str:
        """Return a friendly, ChatGPT-like greeting response"""
        responses = [
            "Hey there! 👋 How can I help you today? Feel free to ask me anything about our FAQs!",
            "Hi! Welcome! 😊 What can I assist you with today?",
            "Hello! Thanks for reaching out. What would you like to know?",
            "Hey! Great to see you. What can I help you find today?",
            "Greetings! I'm here to help. What's on your mind?",
            "Hey there! Ready to help. What would you like to ask?",
            "Hi! 👋 I'm your FAQ assistant. What question do you have?",
            "Hello! How's it going? How can I be of assistance?",
            "Hey! Happy to help! What do you need?",
            "Greetings! 😄 Ask me anything about our FAQs!"
        ]
        return random.choice(responses)
    
    def respond(self, user_query: str) -> Dict:
        """Generate enhanced RAG response with human-like conversation"""
        try:
            logger.info(f"[RESPOND] User query: '{user_query}'")
            
            # PRIORITY BOOST: Check if this is a classifications query
            classifications_keywords = ['classification', 'minor offense', 'less grave', 'grave offense', 'offense types']
            is_classifications_query = any(keyword in user_query.lower() for keyword in classifications_keywords)
            
            if is_classifications_query:
                logger.info("[QUERY BOOST] Detected classifications query - prioritizing Step 4")
            
            # Handle greetings
            if self.is_greeting(user_query):
                logger.info(f"[RESPOND] Detected as greeting")
                return {
                    'response': self.get_greeting_response(),
                    'sources': [],
                    'confidence': 1.0,
                    'mode': 'greeting'
                }
            
            # Check if user is asking about a specific category
            category_result = self.detect_category_query(user_query)
            if category_result['is_category_query']:
                logger.info(f"[RESPOND] Detected as category query: {category_result['category_name']}")
                subcategories = category_result['subcategories']
                response = f"Subcategories in {category_result['category_name']}:\n" + "\n".join(f"• {subcat}" for subcat in subcategories)
                return {
                    'response': response,
                    'sources': [],
                    'confidence': 1.0,
                    'mode': 'category_info'
                }
            
            # Check if user is asking about a specific subcategory
            subcategory_result = self.detect_subcategory_query(user_query)
            if subcategory_result['is_subcategory_query']:
                logger.info(f"[RESPOND] Detected as subcategory query: {subcategory_result['subcategory_name']}")
                # Return list of related articles in this subcategory
                articles_list = [article.metadata.get('title', 'N/A') 
                               for article in subcategory_result['related_articles']]
                response = f"Articles in {subcategory_result['subcategory_name']}:\n" + "\n".join(f"• {article}" for article in articles_list)
                
                # Create proper source format with article_id for links
                sources = []
                for article in subcategory_result['related_articles']:
                    sources.append({
                        'title': article.metadata.get('title', 'Unknown'),
                        'category': article.metadata.get('category', 'Unknown'),
                        'article_id': article.metadata.get('article_id', '')
                    })
                
                return {
                    'response': response,
                    'sources': sources,
                    'confidence': 1.0,
                    'mode': 'subcategory_info'
                }
            
            logger.info(f"[RESPOND] Not a greeting or category. LLM available: {self.use_ollama and self.qa_chain}")
            
            # SPECIAL CASE: For classifications queries, skip LLM chain and use priority boost
            # This ensures we get Step 4 instead of Annex B
            if is_classifications_query:
                logger.info("[RESPOND] Classifications query detected - using priority retrieval instead of LLM")
                return self._basic_retrieval_response(user_query, True)  # Pass True for priority boost
            
            # Use LLM-powered QA chain if available  
            if self.use_ollama and self.qa_chain:
                try:
                    logger.info(f"Processing query with LLM: {user_query}")
                    
                    # Execute with timeout to prevent hanging
                    result_queue = Queue()
                    exception_queue = Queue()
                    
                    def llm_invoke():
                        try:
                            res = self.qa_chain.invoke({"query": user_query})
                            result_queue.put(res)
                        except Exception as e:
                            exception_queue.put(e)
                    
                    thread = Thread(target=llm_invoke, daemon=True)
                    thread.start()
                    thread.join(timeout=10)  # REDUCED: 10 second timeout (Ollama can be slow but filter fast with strict matching)
                    
                    # Check if thread completed
                    if thread.is_alive():
                        logger.warning("LLM query timeout (30s). Falling back to basic retrieval.")
                        fallback_response = self._basic_retrieval_response(user_query, is_classifications_query)
                        logger.info(f"[RESPOND] Fallback response: {fallback_response}")
                        return fallback_response
                    
                    # Check for exceptions
                    if not exception_queue.empty():
                        exc = exception_queue.get()
                        logger.warning(f"LLM query failed: {exc}. Falling back to basic retrieval.")
                        fallback_response = self._basic_retrieval_response(user_query, is_classifications_query)
                        logger.info(f"[RESPOND] Fallback response: {fallback_response}")
                        return fallback_response
                    
                    # Get result
                    if result_queue.empty():
                        logger.warning("No result from LLM. Falling back to basic retrieval.")
                        return self._basic_retrieval_response(user_query, is_classifications_query)
                    
                    result = result_queue.get()
                    response_text = result.get('result', 'I could not generate a response.')
                    source_docs = result.get('source_documents', [])
                    
                    # Extract clean answer from response text
                    response_text = self._extract_answer_from_qa(response_text)
                    
                    # IMPROVED: Use ONLY THE FIRST SOURCE DOCUMENT with rich metadata AND CLICKABLE LINKS
                    sources = []
                    for i, doc in enumerate(source_docs[:1]):  # CHANGED: Only take first source
                        article_id = doc.metadata.get('article_id')
                        section_type = doc.metadata.get('section_type', 'content')
                        step_number = doc.metadata.get('step_number')
                        step_id = doc.metadata.get('step_id')  # USE STEP_ID FOR ANCHOR
                        step_title = doc.metadata.get('step_title', 'Unknown')
                        
                        # Construct clickable URL with anchor using step_id
                        # IMPORTANT: Add anchor for both 'step' and 'chunk' section types if step_id exists
                        if step_id:
                            # Use step_id in anchor: /FAQ/client/view_article.php?id=261#step-906
                            article_link = f"/FAQ/client/view_article.php?id={article_id}#step-{step_id}"
                            location_display = f"{step_title}"
                        else:
                            article_link = f"/FAQ/client/view_article.php?id={article_id}"
                            location_display = doc.metadata.get('article_title', 'Unknown')
                        
                        source = {
                            'title': doc.metadata.get('article_title', 'Unknown'),
                            'category': doc.metadata.get('category', 'Unknown'),
                            'article_id': article_id,
                            'section_type': section_type,
                            'url': article_link,  # CLICKABLE LINK with anchor if available
                            'location': location_display  # Display text for the link
                        }
                        # Add step info if this is from a step-by-step article (both 'step' and 'chunk' section types)
                        if step_id:
                            source['step_number'] = step_number
                            source['step_id'] = step_id  # IMPORTANT: Include step_id for anchor navigation
                            source['step_title'] = step_title
                        # Add chunk info if this is a chunk
                        if section_type == 'chunk':
                            source['chunk_index'] = doc.metadata.get('chunk_index', 0)
                        
                        sources.append(source)
                    
                    # Determine confidence based on whether sources were found
                    confidence = 0.95 if sources else 0.3
                    
                    # CHECK: If no sources found or confidence is too low, topic is out of scope
                    # LOWERED THRESHOLD: Now 0.15 instead of 0.35 to reduce false rejections
                    if not sources or confidence < 0.15:
                        logger.info(f"[CONFIDENCE CHECK] LLM response confidence too low ({confidence:.2f}). Topic likely unrelated to FAQ.")
                        return {
                            'response': "I'm sorry, I don't have information about that topic in my knowledge base. I'm designed to help with questions related to the ITI Code of Discipline and Ethics. Please ask me about HR policies, employee responsibilities, disciplinary classifications, or other related workplace topics.",
                            'sources': [],
                            'confidence': 0.0,
                            'mode': 'out_of_scope'
                        }
                    
                    return {
                        'response': response_text,
                        'sources': sources,
                        'confidence': confidence,
                        'mode': 'llm_powered'
                    }
                except Exception as e:
                    logger.warning(f"LLM processing error: {e}. Falling back to basic retrieval.")
                    return self._basic_retrieval_response(user_query, is_classifications_query)
            
            # Fallback: Basic semantic retrieval mode
            # Pass query and query type for better prioritization
            return self._basic_retrieval_response(user_query, is_classifications_query)
            
        except Exception as e:
            logger.error(f"Error in respond: {e}")
            return {
                'response': "I encountered an error while processing your question. Please try again.",
                'sources': [],
                'confidence': 0.0,
                'mode': 'error'
            }
    
    def _extract_answer_from_qa(self, text: str) -> str:
        """Extract only the answer portion from Q&A format and remove all metadata"""
        try:
            import re
            
            # Remove all metadata field labels completely
            # Pattern: Field: value (including multi-line content)
            text = re.sub(r'^Article\s+Title:\s*[^\n]*$\n?', '', text, flags=re.MULTILINE | re.IGNORECASE)
            text = re.sub(r'^Step\s+Number:\s*[^\n]*$\n?', '', text, flags=re.MULTILINE | re.IGNORECASE)
            text = re.sub(r'^Step\s+Title:\s*[^\n]*$\n?', '', text, flags=re.MULTILINE | re.IGNORECASE)
            text = re.sub(r'^Title:\s*[^\n]*$\n?', '', text, flags=re.MULTILINE | re.IGNORECASE)
            text = re.sub(r'^Category:\s*[^\n]*$\n?', '', text, flags=re.MULTILINE | re.IGNORECASE)
            text = re.sub(r'^Tags:\s*[^\n]*$\n?', '', text, flags=re.MULTILINE | re.IGNORECASE)
            
            # Remove "Content:" label but keep the content
            text = re.sub(r'^Content:\s*', '', text, flags=re.MULTILINE | re.IGNORECASE)
            
            # Remove Question/Q section entirely - extract only Answer/A section
            # Pattern 1: Remove everything from start until "Answer:" or "A:"
            answer_match = re.search(r'(?:Answer|A):\s*(.*)', text, re.DOTALL | re.IGNORECASE)
            if answer_match:
                text = answer_match.group(1).strip()
            else:
                # If no explicit "Answer:" label, remove the Question part
                text = re.sub(r'^(?:Question|Q):\s*[^\n]*\n+', '', text, flags=re.MULTILINE | re.IGNORECASE)
            
            # Remove Q: and A: labels that might still exist
            text = re.sub(r'^Q:\s*', '', text, flags=re.MULTILINE | re.IGNORECASE)
            text = re.sub(r'^A:\s*', '', text, flags=re.MULTILINE | re.IGNORECASE)
            
            # Remove all HTML tags (<p>, <strong>, <em>, <u>, <br>, etc.)
            text = re.sub(r'<[^>]+>', '', text)
            
            # Remove HTML entities like &nbsp;, &quot;, etc.
            text = re.sub(r'&[a-z]+;', ' ', text, flags=re.IGNORECASE)
            
            # Remove class/style attributes remnants
            text = re.sub(r'class="[^"]*"', '', text)
            text = re.sub(r'style="[^"]*"', '', text)
            
            # Check if this is step-by-step content BEFORE removing duplicates
            is_step_by_step = bool(re.search(r'Step\s+\d+:', text, re.IGNORECASE))
            
            if is_step_by_step:
                # For step-by-step: preserve structure with newlines
                # Remove duplicate step labels (e.g., "Step 1: Step 1: ..." -> "Step 1: ...")
                text = re.sub(r'(?i)(Step\s+\d+:)\s+\1', r'\1', text)
                
                # Split by steps and clean each one
                steps = re.split(r'(Step\s+\d+:)', text, flags=re.IGNORECASE)
                
                # Reconstruct with proper formatting
                cleaned_steps = []
                for i in range(1, len(steps), 2):
                    if i + 1 < len(steps):
                        step_label = steps[i].strip()
                        step_content = steps[i + 1].strip()
                        # Clean up the step content
                        step_content = re.sub(r'\s+', ' ', step_content)
                        if step_content:
                            cleaned_steps.append(f"{step_label} {step_content}")
                
                text = '\n'.join(cleaned_steps)
            else:
                # For regular content: clean whitespace but preserve ALL content
                text = re.sub(r' +', ' ', text)  # Normalize multiple spaces
                text = re.sub(r'\n\n+', '\n', text)  # Normalize paragraph breaks
                text = text.strip()
                # DO NOT LIMIT TO 3 SENTENCES - provide complete information
            
            # Final cleanup
            text = text.strip()
            
            # If text is empty, return placeholder
            if not text:
                return "No content available"
            
            return text
            
        except Exception as e:
            logger.error(f"Error extracting answer: {e}")
            # Fallback: just remove HTML and metadata labels
            import re
            clean = re.sub(r'<[^>]+>', '', text)
            clean = re.sub(r'^(Article\s+Title|Step\s+Number|Step\s+Title|Title|Category|Content|Tags|Question|Q|A):\s*[^\n]*\n?', '', clean, flags=re.MULTILINE | re.IGNORECASE)
            # Remove duplicate step labels
            clean = re.sub(r'(?i)(Step\s+\d+:)\s+\1', r'\1', clean)
            clean = re.sub(r'\s+', ' ', clean).strip()
            return clean if clean else text
    
    
    def _calculate_keyword_relevance(self, text: str, query: str) -> float:
        """Calculate relevance score based on keyword matching (0.0 to 1.0)"""
        query_words = set(query.lower().split())
        text_lower = text.lower()
        
        # Count how many query words appear in the text
        matches = sum(1 for word in query_words if word in text_lower and len(word) > 2)
        max_possible = len([w for w in query_words if len(w) > 2])
        
        if max_possible == 0:
            return 0.5
        
        return matches / max_possible
    
    def _basic_retrieval_response(self, user_query: str, is_priority_query: bool = False) -> Dict:
        """Fallback: Generate response using semantic + keyword matching (hybrid approach)
        
        Args:
            user_query: The user's question
            is_priority_query: If True, prioritize "step" section_type results and Step 4 specifically
        """
        try:
            if not self.retriever or not self.vector_db_direct:
                return {
                    'response': "I'm not properly initialized. Please try again later.",
                    'sources': [],
                    'confidence': 0.0,
                    'mode': 'error'
                }
            
            # Hybrid semantic + keyword search
            try:
                # Get results with similarity scores
                # For classification queries, increase k to ensure Step 4 is included
                k_value = 20 if is_priority_query else 10
                docs_with_scores = self.vector_db_direct.similarity_search_with_score(user_query, k=k_value)
                
                # HYBRID MODE: Tighter semantic threshold + keyword matching fallback
                # Lower score = higher similarity
                # THRESHOLD LOWERED: 1.5 instead of 0.9 to include more related articles
                SIMILARITY_THRESHOLD = 1.5
                filtered_docs = [(doc, score) for doc, score in docs_with_scores if score <= SIMILARITY_THRESHOLD]
                
                # PRIORITY BOOST: If classifications query, FORCEFULLY prioritize Step 4
                if is_priority_query and docs_with_scores:
                    logger.info("[PRIORITY] Applying classifications priority boost with FORCED Step 4 prioritization")
                    # Look for Step 4 ONLY (section_type == 'step')
                    step_4_docs = [(doc, score) for doc, score in docs_with_scores 
                                  if doc.metadata.get('section_type') == 'step' and 
                                     str(doc.metadata.get('step_number')) == '4']
                    
                    if step_4_docs:
                        logger.info(f"[PRIORITY] Found {len(step_4_docs)} Step 4 documents - USING AS PRIMARY SOURCE")
                        # Use ONLY Step 4 as the result (single best match)
                        filtered_docs = [step_4_docs[0]]  # Use ONLY the first Step 4 result
                    else:
                        logger.warning(f"[PRIORITY] Step 4 NOT found in top {k_value} results")
                        # Fall back to prioritizing any step-type results
                        step_docs = [(doc, score) for doc, score in docs_with_scores 
                                    if doc.metadata.get('section_type') == 'step']
                        if step_docs:
                            logger.info(f"[PRIORITY] Prioritizing {len(step_docs)} step results (fallback)")
                            # Move step docs to front
                            non_step_docs = [(d, s) for d, s in docs_with_scores if d not in [doc for doc, _ in step_docs]]
                            filtered_docs = step_docs + non_step_docs
                        else:
                            # Last resort: use top result
                            logger.warning("[PRIORITY] No step documents found, using semantic ranking")
                            filtered_docs = docs_with_scores[:3]
                
                # KEYWORD MATCHING FALLBACK: If semantic search returns low-confidence results,
                # boost docs that contain many query keywords
                if len(filtered_docs) < 2:  # If few semantic matches
                    logger.info(f"Low semantic matches ({len(filtered_docs)}), applying keyword matching...")
                    # Score all docs by keyword relevance
                    keyword_scores = []
                    for doc, sem_score in docs_with_scores:
                        keyword_rel = self._calculate_keyword_relevance(doc.page_content, user_query)
                        # Combine semantic and keyword scores (weighted)
                        combined_score = (sem_score * 0.6) + ((1.0 - keyword_rel) * 0.4)
                        keyword_scores.append((doc, combined_score, keyword_rel))
                    
                    # Sort by combined score and take best matches
                    keyword_scores.sort(key=lambda x: x[1])
                    filtered_docs = [(doc, score) for doc, score, _ in keyword_scores[:5]]
                    
                    logger.info(f"After keyword matching: {len(filtered_docs)} results")
                
                logger.info(f"Query: '{user_query}' | Found {len(docs_with_scores)} results, {len(filtered_docs)} above threshold {SIMILARITY_THRESHOLD}")
                
                # Log results for debugging
                for i, (doc, score) in enumerate(docs_with_scores[:3]):
                    section = doc.metadata.get('section_type', 'unknown')
                    logger.info(f"  Result {i+1}: '{doc.metadata.get('step_title', doc.metadata.get('title'))}' [{section}] (score: {score:.3f})")
                
                # FINAL FALLBACK: If still no matches, use the absolute best semantic result
                if not filtered_docs and docs_with_scores:
                    logger.info(f"No threshold matches found, using best result (score: {docs_with_scores[0][1]:.3f}) as final fallback")
                    filtered_docs = [docs_with_scores[0]]
                
                if not filtered_docs:
                    return {
                        'response': "I don't have information about that in my knowledge base. Could you rephrase your question or ask something else?",
                        'sources': [],
                        'confidence': 0.0,
                        'mode': 'no_match'
                    }
                
                # Use only the filtered docs
                docs = [doc for doc, _ in filtered_docs[:3]]
                scores = [score for _, score in filtered_docs[:3]]
                
            except Exception as e:
                logger.error(f"Retrieval error: {e}")
                return {
                    'response': f"Error retrieving information: {str(e)}",
                    'sources': [],
                    'confidence': 0.0,
                    'mode': 'error'
                }
            
            # Use ONLY the FIRST (BEST) document - clean answer only
            best_doc = docs[0]
            best_score = scores[0]
            
            # Extract only the answer portion from Q&A format
            answer_text = self._extract_answer_from_qa(best_doc.page_content)
            
            # IMPROVED: Extract source with rich metadata AND CLICKABLE LINKS
            # IMPORTANT: Show ONLY the PRIMARY/BEST source (not multiple)
            sources = []
            
            if docs:
                doc = docs[0]  # Get ONLY the first/best document
                article_id = doc.metadata.get('article_id')
                section_type = doc.metadata.get('section_type', 'content')
                step_number = doc.metadata.get('step_number')
                step_id = doc.metadata.get('step_id')  # USE STEP_ID FOR ANCHOR
                step_title = doc.metadata.get('step_title', 'Unknown')
                
                # Construct clickable URL with anchor using step_id
                # IMPORTANT: Add anchor for both 'step' and 'chunk' section types if step_id exists
                if step_id:
                    # Use step_id in anchor: /FAQ/client/view_article.php?id=261#step-906
                    article_link = f"/FAQ/client/view_article.php?id={article_id}#step-{step_id}"
                    location_display = f"{step_title}"
                else:
                    article_link = f"/FAQ/client/view_article.php?id={article_id}"
                    location_display = doc.metadata.get('article_title', 'Unknown')
                
                source = {
                    'title': doc.metadata.get('article_title', 'Unknown'),
                    'category': doc.metadata.get('category', 'Unknown'),
                    'article_id': article_id,
                    'section_type': section_type,
                    'url': article_link,  # CLICKABLE LINK with anchor if available
                    'location': location_display  # Display text for the link
                }
                # Add step info if from step-by-step article (both 'step' and 'chunk' section types)
                if step_id:
                    source['step_number'] = step_number
                    source['step_id'] = step_id  # IMPORTANT: Include step_id for anchor navigation
                    source['step_title'] = step_title
                
                sources.append(source)
            
            # Calculate confidence: lower similarity score = higher relevance
            # Convert score to confidence (inverse relationship)
            confidence = max(0.0, 1.0 - best_score)  # Convert distance to similarity
            
            # CHECK: If confidence is too low, the topic is likely unrelated to our FAQ content
            # Threshold: 0.35 means the best match has low relevance
            CONFIDENCE_THRESHOLD = 0.35
            if confidence < CONFIDENCE_THRESHOLD:
                logger.info(f"[CONFIDENCE CHECK] Query confidence too low ({confidence:.2f} < {CONFIDENCE_THRESHOLD}). Topic likely unrelated to FAQ.")
                return {
                    'response': "I'm sorry, I don't have information about that topic in my knowledge base. I'm designed to help with questions related to the ITI Code of Discipline and Ethics. Please ask me about HR policies, employee responsibilities, disciplinary classifications, or other related workplace topics.",
                    'sources': [],
                    'confidence': 0.0,
                    'mode': 'out_of_scope'
                }
            
            return {
                'response': answer_text,
                'sources': sources,
                'confidence': confidence,
                'mode': 'basic_retrieval'
            }
            
        except Exception as e:
            logger.error(f"Error in basic retrieval: {e}")
            return {
                'response': "I encountered an error. Please try again.",
                'sources': [],
                'confidence': 0.0,
                'mode': 'error'
            }


def initialize_chatbot():
    """Initialize global chatbot instance"""
    global rag_chatbot
    try:
        # Keep LLM enabled for natural responses, with strict similarity filtering
        rag_chatbot = RAGChatbot(use_ollama=True)
        logger.info("✓ Enhanced RAG Chatbot initialized successfully (LLM-Powered with Strict Filtering)")
        return True
    except Exception as e:
        logger.error(f"✗ Failed to initialize chatbot: {e}")
        return False


# Flask Routes

@app.route('/api/health', methods=['GET'])
def health_check():
    """Health check endpoint"""
    if rag_chatbot and rag_chatbot.vector_db:
        llm_mode = "LLM-Powered (Ollama)" if rag_chatbot.use_ollama and rag_chatbot.qa_chain else "Basic Retrieval"
        return jsonify({
            'status': 'healthy',
            'timestamp': datetime.now().isoformat(),
            'articles_loaded': len(rag_chatbot.articles),
            'embeddings_model': 'sentence-transformers/all-MiniLM-L6-v2',
            'response_mode': llm_mode,
            'python_version': '3.10'
        }), 200
    else:
        return jsonify({
            'status': 'unhealthy',
            'timestamp': datetime.now().isoformat(),
            'error': 'Chatbot not initialized'
        }), 503


@app.route('/api/chat', methods=['POST'])
def chat():
    """Chat endpoint"""
    try:
        data = request.get_json()
        user_message = data.get('message', '').strip()
        
        if not user_message:
            return jsonify({'error': 'Empty message'}), 400
        
        if not rag_chatbot:
            return jsonify({'error': 'Chatbot not initialized'}), 503
        
        response = rag_chatbot.respond(user_message)
        
        return jsonify({
            'success': True,
            'message': response['response'],  # This is what PHP displays as the bot's response
            'user_message': user_message,     # Store original user message separately
            'response': response['response'],  # For API consumers who expect this field
            'sources': response['sources'],
            'confidence': response['confidence'],
            'intent': response.get('mode', 'unknown'),
            'timestamp': datetime.now().isoformat()
        }), 200
        
    except Exception as e:
        logger.error(f"Error in /api/chat: {e}")
        return jsonify({'error': str(e)}), 500


@app.route('/api/search', methods=['POST'])
def search():
    """Search endpoint for semantic similarity search"""
    try:
        data = request.get_json()
        query = data.get('query', '').strip()
        
        if not query:
            return jsonify({'error': 'Empty query'}), 400
        
        if not rag_chatbot or not rag_chatbot.retriever:
            return jsonify({'error': 'Chatbot not initialized'}), 503
        
        # Perform semantic search
        try:
            docs = rag_chatbot.retriever.invoke(query)
        except Exception as e:
            logger.error(f"Search error: {e}")
            return jsonify({'error': str(e)}), 500
        
        results = []
        for doc in docs:
            results.append({
                'title': doc.metadata.get('title', 'Unknown'),
                'category': doc.metadata.get('category', 'Unknown'),
                'content': doc.page_content[:200] + "...",
                'article_id': doc.metadata.get('article_id'),
                'tags': doc.metadata.get('tags', [])
            })
        
        return jsonify({
            'success': True,
            'query': query,
            'results': results,
            'count': len(results),
            'timestamp': datetime.now().isoformat()
        }), 200
        
    except Exception as e:
        logger.error(f"Error in /api/search: {e}")
        return jsonify({'error': str(e)}), 500


@app.route('/api/reload', methods=['POST'])
def reload_articles():
    """Reload FAQ articles from API"""
    global rag_chatbot
    try:
        logger.info("Reloading FAQ articles...")
        rag_chatbot = RAGChatbot()
        
        return jsonify({
            'success': True,
            'message': 'Articles reloaded successfully',
            'articles_loaded': len(rag_chatbot.articles),
            'timestamp': datetime.now().isoformat()
        }), 200
        
    except Exception as e:
        logger.error(f"Error reloading articles: {e}")
        return jsonify({'error': str(e)}), 500


@app.route('/api/articles', methods=['GET'])
def get_articles():
    """Get list of loaded articles"""
    try:
        if not rag_chatbot:
            return jsonify({'error': 'Chatbot not initialized'}), 503
        
        articles = []
        for article in rag_chatbot.articles[:10]:  # Return first 10
            articles.append({
                'id': article.get('id'),
                'title': article.get('title'),
                'category': article.get('category'),
                'tags': article.get('tags', [])
            })
        
        return jsonify({
            'success': True,
            'articles': articles,
            'total': len(rag_chatbot.articles),
            'returned': len(articles)
        }), 200
        
    except Exception as e:
        logger.error(f"Error in /api/articles: {e}")
        return jsonify({'error': str(e)}), 500


@app.errorhandler(404)
def not_found(error):
    """Handle 404 errors"""
    return jsonify({'error': 'Endpoint not found'}), 404


@app.errorhandler(500)
def server_error(error):
    """Handle 500 errors"""
    return jsonify({'error': 'Internal server error'}), 500


if __name__ == '__main__':
    logger.info("=" * 70)
    logger.info("ENHANCED RAG CHATBOT SERVER")
    logger.info("LangChain + Chroma + HuggingFace + Local LLM (Ollama)")
    logger.info("=" * 70)
    logger.info("Python Version: 3.10")
    logger.info("Embedding Model: sentence-transformers/all-MiniLM-L6-v2")
    logger.info("Vector Database: Chroma (Persistent)")
    logger.info("LLM: Ollama (optional - basic retrieval fallback available)")
    logger.info("=" * 70)
    logger.info("\nNote: For enhanced human-like responses, install Ollama:")
    logger.info("  Download: https://ollama.ai")
    logger.info("  Run: ollama run mistral")
    logger.info("=" * 70)
    
    # Initialize chatbot
    if initialize_chatbot():
        mode = "LLM-Powered" if rag_chatbot.use_ollama else "Basic Retrieval"
        logger.info("\n" + "=" * 70)
        logger.info(f"✓ Enhanced RAG Chatbot Started Successfully")
        logger.info(f"📡 Mode: {mode}")
        logger.info("=" * 70)
        logger.info("\nAvailable API Endpoints:")
        logger.info("  GET  /api/health              - Health check")
        logger.info("  POST /api/chat                - Chat with chatbot")
        logger.info("  POST /api/search              - Semantic search")
        logger.info("  POST /api/reload              - Reload articles")
        logger.info("  GET  /api/articles            - List articles")
        logger.info("\nServer: http://0.0.0.0:5000")
        logger.info("=" * 70 + "\n")
        
        # Start Flask server
        app.run(
            host='0.0.0.0',
            port=5000,
            debug=False,
            use_reloader=False,
            threaded=True
        )
    else:
        logger.error("✗ Failed to initialize chatbot. Exiting.")
        exit(1)
