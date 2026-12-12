# DEE MESSAGING

A full-stack, production-oriented private messaging and communication web application built with **PHP 8.2+**, **MySQL/MariaDB (PDO)**, **pure PHP WebSockets (RFC 6455)**, **WebRTC**, **Google OAuth 2.0 / Google Identity Services**, and an Apple-inspired **Liquid Glass** interface.

---

## Key Features

- **Liquid Glass UI & Original Branding**: Custom vector logo (`public/assets/logo.svg`), translucent frosted-glass panels, light & dark modes, smooth spring transitions, 3-column desktop layout, and mobile-first responsive views.
- **Genuine Google OAuth 2.0 + Google Identity Services**: Server-side cryptographic RS256 JWKS verification and OAuth 2.0 Authorization Code exchange with automatic first-time account provisioning and duplicate prevention.
- **Unique 5-Character Case-Sensitive User IDs**: Automatically generated 5-char alphanumeric IDs (e.g., `A7kP2`, `mB9xQ`, `T4nZa`) enforced with MySQL `utf8mb4_bin` binary unique constraints and case-sensitive user discovery.
- **Real-Time Private Messaging**: Instant chat bubbles, sent/delivered/read receipts, animated green online status dot, animated keyboard typing indicator, message replies, emoji reactions, emoji & animated SVG sticker picker, copy & delete messages, image lightbox previews, inline HTML5 video previews, secure file attachments, and MediaRecorder voice notes with play/pause/scrub/download.
- **Three-Day Automatic Message Expiration (72 Hours)**: Database-backed `expires_at` enforcement + `cron/cleanup_expired_messages.php` permanently deletes expired rows and physical uploaded files from disk, configurable by the Administrator.
- **Real Voice & Video Calling (WebRTC)**: End-to-end WebRTC peer connections signaled over WebSockets, configurable STUN/TURN ICE servers, incoming call notifications & ringtone, mute mic, toggle camera, front/rear camera switching, live call timer, and database call logs.
- **Chat Locking & Privacy**: Lock individual conversations into a separate PIN-protected vault, masked previews & notifications for locked chats, brute-force PIN lockout, one-time recovery codes, and Google OAuth re-authentication recovery.
- **Protected Administrator Dashboard (`/admin/login.php`)**: Role-based admin authentication (`admin_users`), live dashboard statistics, user search/filtering/suspension/banning, active device & session monitoring, session revocation, permanent device banning, verification badge creation & assignment, user/message report moderation, audit logs (`admin_actions`), and message retention settings.

---

## Requirements

- **PHP 8.2+** with extensions: `pdo_mysql`, `openssl`, `curl`, `fileinfo`, `mbstring`, `sockets`, `json`
- **MySQL 8.0+** or **MariaDB 10.4+**
- **HTTPS** in production (required by browsers for WebRTC camera/microphone access and Google OAuth 2.0)

---

## 1. Installation Instructions

### Step 1: Configure Environment
Copy `.env.example` to `.env` in the project root and fill in your credentials:

```bash
cp .env.example .env
```

Generate a strong `APP_KEY` and `WS_IPC_SECRET`:
```bash
php -r "echo bin2hex(random_bytes(32)) . PHP_EOL;"
```

Edit `.env`:
```env
APP_URL=http://localhost:8000
APP_KEY=<generated-64-hex-key>

DB_HOST=127.0.0.1
DB_PORT=3306
DB_NAME=dee_messaging
DB_USER=root
DB_PASS=your_mysql_password

GOOGLE_CLIENT_ID=your-client-id.apps.googleusercontent.com
GOOGLE_CLIENT_SECRET=your-google-client-secret
GOOGLE_REDIRECT_URI=http://localhost:8000/auth/google-callback.php

WS_HOST=0.0.0.0
WS_PORT=8080
WS_PUBLIC_URL=ws://localhost:8080
WS_IPC_HOST=127.0.0.1
WS_IPC_PORT=8081
WS_IPC_SECRET=<generated-ipc-secret>
```

### Step 2: Run Database & Initial Admin Setup
Execute the CLI installer to create the database, import `database/schema.sql` and `database/seed.sql`, and securely create your first Super Administrator (never hardcoded):

```bash
php install/setup.php
```

Or pass arguments directly:
```bash
php install/setup.php --admin-user=superadmin --admin-email=admin@yourdomain.com --admin-name="Platform Admin" --admin-pass="ChangeThisStrongPass123!"
```

*(You can also import `database/schema.sql` and `database/seed.sql` manually in phpMyAdmin/MySQL CLI, then run `php install/create_admin.php`.)*

---

## 2. Google OAuth 2.0 Configuration

1. Open [Google Cloud Console → Credentials](https://console.cloud.google.com/apis/credentials).
2. Configure the **OAuth consent screen** (External or Internal) with scopes `openid`, `email`, `profile`.
3. Create an **OAuth 2.0 Client ID** of type **Web application**:
   - **Authorized JavaScript origins**: `http://localhost:8000` (and `https://chat.yourdomain.com` in production)
   - **Authorized redirect URIs**: `http://localhost:8000/auth/google-callback.php` (and `https://chat.yourdomain.com/auth/google-callback.php` in production)
4. Paste the resulting `Client ID` and `Client Secret` into `.env`.

---

## 3. Running Locally (Development)

Open two terminal windows:

**Terminal 1 — Start PHP Web Server:**
```bash
php -S 0.0.0.0:8000
```
*(Or place the folder inside XAMPP's `htdocs` and access via Apache.)*

**Terminal 2 — Start Real-Time WebSocket & WebRTC Signaling Server:**
```bash
php websocket/server.php
```

Visit:
- **User App**: `http://localhost:8000/public/login.php`
- **Administrator Console**: `http://localhost:8000/admin/login.php`

---

## 4. Three-Day Auto-Delete Cron Job Setup

The script `cron/cleanup_expired_messages.php` permanently deletes expired messages and their attached media files from disk.

### Linux / macOS Crontab (runs every 15 minutes)
```cron
*/15 * * * * /usr/bin/php /var/www/dee-messaging/cron/cleanup_expired_messages.php >> /var/www/dee-messaging/storage/logs/cleanup.log 2>&1
```

### Windows Task Scheduler (XAMPP)
- **Trigger**: Repeat every 15 minutes indefinitely
- **Program**: `C:\xampp\php\php.exe`
- **Arguments**: `C:\path\to\DEE-MESSAGING\cron\cleanup_expired_messages.php`

---

## 5. WebRTC STUN & TURN Configuration (Cross-Network Calls)

By default, `.env.example` configures Google's public STUN servers. For reliable voice & video calls behind strict symmetric NATs or corporate firewalls, deploy **coturn** (or a TURN provider) and update `WEBRTC_ICE_SERVERS` in `.env`:

```env
WEBRTC_ICE_SERVERS='[{"urls":["stun:stun.l.google.com:19302"]},{"urls":["turn:turn.yourdomain.com:3478","turns:turn.yourdomain.com:5349"],"username":"turnuser","credential":"strongturnpassword"}]'
```

---

## 6. Production Hosting & Deployment Guide

1. **TLS / HTTPS**: Serve over HTTPS (Let's Encrypt / Certbot). Set `SESSION_SECURE=true` and `APP_DEBUG=false` in `.env`.
2. **Protect Sensitive Directories**: `.htaccess` blocks direct HTTP access to `app/`, `database/`, `storage/`, `cron/`, `websocket/`, `install/`, and `.env`. On Nginx, add:
   ```nginx
   location ~ ^/(app|database|storage|cron|websocket|install|\.env) {
       deny all;
       return 403;
   }
   ```
3. **Reverse Proxy WebSockets (`wss://`)**:
   Proxy `/ws` in Nginx to `http://127.0.0.1:8080` and set `WS_PUBLIC_URL=wss://chat.yourdomain.com/ws`:
   ```nginx
   location /ws {
       proxy_pass http://127.0.0.1:8080;
       proxy_http_version 1.1;
       proxy_set_header Upgrade $http_upgrade;
       proxy_set_header Connection "Upgrade";
       proxy_set_header Host $host;
       proxy_read_timeout 3600s;
   }
   ```
4. **Keep WebSocket Server Running with `systemd`**:
   ```ini
   [Unit]
   Description=DEE MESSAGING WebSocket Server
   After=network.target mysql.service

   [Service]
   User=www-data
   WorkingDirectory=/var/www/dee-messaging
   ExecStart=/usr/bin/php /var/www/dee-messaging/websocket/server.php
   Restart=always
   RestartSec=3

   [Install]
   WantedBy=multi-user.target
   ```
5. **Upload Limits (`php.ini`)**: Set `upload_max_filesize = 64M` and `post_max_size = 64M` to support video uploads up to 50 MB.
