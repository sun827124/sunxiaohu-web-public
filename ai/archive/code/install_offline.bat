@echo off
REM ============================================================
REM 完全离线安装 —— 只从本目录 wheelhouse 装，不访问任何网络
REM 前置条件：机器上已有 Python 3.12（任意来源，不需联网）
REM ============================================================
setlocal
cd /d "%~dp0"

echo ============================================================
echo  离线安装（--no-index，全程不联网）
echo ============================================================
echo.

REM 1. 找一个可用的 Python 3.12
set PYEXE=
if exist ".venv-offline\Scripts\python.exe" set PYEXE=.venv-offline\Scripts\python.exe
if not defined PYEXE (
    py -3.12 --version >nul 2>&1 && set PYEXE=py -3.12
)
if not defined PYEXE (
    python --version >nul 2>&1 && set PYEXE=python
)
if not defined PYEXE (
    echo [错误] 找不到 Python。请先安装 Python 3.12（仅此一步需要安装包，之后全离线）
    pause
    exit /b 1
)

echo 使用 Python: %PYEXE%
%PYEXE% --version
echo.

REM 2. 确认 wheelhouse 存在
if not exist "wheelhouse" (
    echo [错误] 找不到 wheelhouse 目录（离线依赖包）
    pause
    exit /b 1
)
echo wheelhouse 中 wheel 数量:
dir /b wheelhouse\*.whl 2>nul | find /c ".whl"
echo.

REM 3. 建 venv
if not exist ".venv-offline" (
    echo 创建独立运行环境 .venv-offline ...
    %PYEXE% -m venv .venv-offline
    if errorlevel 1 (
        echo [错误] venv 创建失败
        pause
        exit /b 1
    )
)

REM 4. 从本地 wheelhouse 安装（关键：--no-index 保证不联网）
echo 从本地 wheelhouse 离线安装依赖 ...
".venv-offline\Scripts\python.exe" -m pip install --no-index --find-links "wheelhouse" --upgrade ^
    torch av opencv-python-headless numpy pillow
if errorlevel 1 (
    echo [错误] 离线安装失败
    pause
    exit /b 1
)

echo.
echo ============================================================
echo  安装完成。运行 run_offline.bat 开始使用
echo ============================================================
pause
