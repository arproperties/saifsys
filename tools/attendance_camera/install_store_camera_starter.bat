@echo off
rem Run this once on the laptop. It puts the Store Camera starter in Windows Startup (so it runs after every sign-in) and starts it now.
cd /d "%~dp0"
powershell -NoProfile -ExecutionPolicy Bypass -Command "$s = (New-Object -ComObject WScript.Shell).CreateShortcut([Environment]::GetFolderPath('Startup') + '\Store Camera Starter.lnk'); $s.TargetPath = (Join-Path (Get-Location) 'store_camera_starter.bat'); $s.WorkingDirectory = (Get-Location).Path; $s.WindowStyle = 7; $s.Save()"
if errorlevel 1 (
  echo Could not add the starter to Startup.
  pause
  exit /b 1
)
start "Store Camera Starter" /min "%~dp0store_camera_starter.bat"
echo Done. The Store Camera starter is running and will start by itself after every sign-in.
echo The "Start program" button on saifsys (Operations - Store Camera) now works for this laptop.
pause
