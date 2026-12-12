@echo off
REM ============================================================
REM 王者荣耀本地小模型 —— 一键离线启动
REM 不依赖 DSH、不依赖网络，只用本目录的 .venv-offline
REM ============================================================
setlocal
cd /d "%~dp0"

set PY=.venv-offline\Scripts\python.exe

if not exist "%PY%" (
    echo [错误] 找不到离线运行环境 .venv-offline
    echo.
    echo 请先执行一次离线安装（不需要网络）：
    echo   install_offline.bat
    pause
    exit /b 1
)

if "%~1"=="" goto menu
goto %1

:menu
cls
echo ============================================================
echo  王者荣耀本地小模型 - 离线运行
echo ============================================================
echo.
echo  [1] 离线自检        - 确认零外网依赖、模型可加载
echo  [2] 界面识别观测    - 只看不动，输出模型判断
echo  [3] 自主导航        - 模型看屏幕并点击（大厅-对战-5v5）
echo  [4] 局内自动对战    - 需先手动进对局
echo  [5] 端到端进局      - 导航+匹配+确认（会真的打一局）
echo  [6] 重新训练        - 用本地数据训练模型
echo  [0] 退出
echo.
set /p CH=请选择:
if "%CH%"=="1" goto check
if "%CH%"=="2" goto watch
if "%CH%"=="3" goto nav
if "%CH%"=="4" goto ingame
if "%CH%"=="5" goto play
if "%CH%"=="6" goto train
if "%CH%"=="0" exit /b 0
goto menu

:check
"%PY%" offline_audit.py
pause
goto menu

:watch
"%PY%" agent_rt.py --watch 10
pause
goto menu

:nav
"%PY%" verify_agent.py
pause
goto menu

:ingame
"%PY%" ingame.py
pause
goto menu

:play
"%PY%" play.py
pause
goto menu

:train
"%PY%" train_strict.py
pause
goto menu
