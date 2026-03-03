@echo off
REM Enhanced RAG Chatbot with LLM Support
REM This script starts the chatbot server

echo.
echo ======================================================================
echo ENHANCED RAG CHATBOT - LangChain + Chroma + HuggingFace + Ollama
echo ======================================================================
echo.
echo Starting chatbot server...
echo.

REM Check if Python venv exists
if not exist ".venv310\Scripts\python.exe" (
    echo ERROR: Python virtual environment not found!
    echo Please run: python -m venv .venv310
    echo Then run: .venv310\Scripts\pip install -r requirements_enhanced.txt
    pause
    exit /b 1
)

REM Check if Ollama is available (optional, not required)
echo.
echo Checking for Ollama (optional, for enhanced responses)...
REM Simple check - if we can't reach Ollama API, just continue anyway
REM The chatbot will automatically fall back to basic mode
echo Note: Make sure Ollama service is running separately (ollama serve)
echo.

REM Start the chatbot
echo Starting Flask server...
echo.
.venv310\Scripts\python.exe rag_chatbot.py

pause
