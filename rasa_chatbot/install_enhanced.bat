@echo off
REM Installation script for Enhanced RAG Chatbot

setlocal enabledelayedexpansion

echo.
echo ======================================================================
echo ENHANCED RAG CHATBOT - INSTALLATION
echo ======================================================================
echo.

REM Check Python
echo [1/4] Checking Python 3.10...
.venv310\Scripts\python.exe --version >nul 2>&1
if %errorlevel% neq 0 (
    echo ERROR: Python 3.10 virtual environment not found!
    echo Please create it first: python -m venv .venv310
    pause
    exit /b 1
)
echo OK - Python 3.10 found

REM Install/Update packages
echo.
echo [2/4] Installing/updating Python packages...
echo This may take a few minutes...
.venv310\Scripts\pip install -q --upgrade pip
.venv310\Scripts\pip install -r requirements_enhanced.txt
if %errorlevel% neq 0 (
    echo ERROR: Failed to install packages
    pause
    exit /b 1
)
echo OK - Packages installed

REM Check Ollama
echo.
echo [3/4] Checking Ollama installation...
where ollama >nul 2>&1
if %errorlevel% neq 0 (
    echo.
    echo WARNING: Ollama not found!
    echo.
    echo Ollama is optional but recommended for human-like responses.
    echo.
    echo To install Ollama:
    echo 1. Visit: https://ollama.ai
    echo 2. Download and run the installer
    echo 3. Restart your computer
    echo 4. Run: ollama pull mistral
    echo.
    set /p install_ollama="Install Ollama now? (y/n): "
    if /i "!install_ollama!"=="y" (
        echo Opening Ollama download page...
        start https://ollama.ai
        echo Please install Ollama and then rerun this script.
        pause
        exit /b 0
    )
) else (
    echo OK - Ollama found
    
    REM Check if a model is installed
    echo.
    echo [4/4] Checking Ollama models...
    ollama list >nul 2>&1
    if %errorlevel% equ 0 (
        echo OK - Models available
    ) else (
        echo Note: You may need to run "ollama pull mistral" to download a model
    )
)

echo.
echo ======================================================================
echo ✓ Installation Complete!
echo ======================================================================
echo.
echo Next steps:
echo 1. Start Ollama service (if not running):
echo    ollama serve
echo.
echo 2. Start the chatbot server:
echo    start_enhanced_chatbot.bat
echo.
echo 3. Test the API:
echo    http://localhost:5000/api/health
echo.
echo ======================================================================
echo.

pause
