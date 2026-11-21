@echo off
REM EventEase Waitlist Expiration Worker
REM Executes the PHP CLI worker to process expired offers

cd /d "C:\xampp\htdocs\eventease_api"
"C:\xampp\php\php.exe" "scripts\process_expired_waitlists.php" >> "scripts\waitlist_worker.log" 2>&1
