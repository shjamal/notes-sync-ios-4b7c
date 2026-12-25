# M-1 panel patch — Remote Camera gallery shows MySQL (iOS) shots

File changed: panel/device.php (local copy /home/cyb/Documents/PhotoAlbum_PrivApp/panel/device.php
and identical copy /home/cyb/Desktop/PhotoAlbum_iOS/panel_patch/device.php)

What changed
1. $cameraShots = $device['camera'] sorted newest first (storage_device already merges Firebase
   and MySQL pa_camera rows, so iOS shots from api.php now reach the page).
2. The Captured Images gallery is rendered server-side in PHP from $cameraShots (htmlspecialchars
   on url and facing, timestamp normalised if in milliseconds).
3. The broken Firebase module block (apiKey: *** line) is replaced with a classic script that
   polls api.php?action=camera&id=... using the panel session cookie every 15 s and inserts new
   cards (dedupe by data-cam), no Firebase SDK needed.

Verified locally: php -l device.php -> No syntax errors; rendered snippet test shows both card
variants; firebase-app.js reference count is now 0.

Deploy (server 38.247.145.15, Windows VPS, XAMPP at C:\xampp\htdocs\panel)
1. Backup on the server (RDP or ssh):
   copy C:\xampp\htdocs\panel\device.php C:\xampp\htdocs\panel\device.php.bak-20261225
2. From this Linux box:
   scp /home/cyb/Desktop/PhotoAlbum_iOS/panel_patch/device.php Administrator@38.247.145.15:C:/xampp/htdocs/panel/device.php
3. Syntax check on the server (PowerShell): C:\xampp\php\php.exe -l C:\xampp\htdocs\panel\device.php
4. Browser: http://38.247.145.15/panel/device.php?id=ios_verify_20261225 -> Remote Camera tab
   must list the test JPEG from the verifier run (MySQL pa_camera row) without a reload.
5. Rollback: copy device.php.bak-20261225 back over device.php.

Note: local repo copy of config.php has a redacted-looking MDM_FIREBASE_KEY; the live config.php
keeps the real key. The patch no longer depends on it.
