# IPTV Middleware

A comprehensive IPTV middleware platform (Streambox) built with Laravel 10.  
Channels, VOD, EPG, subscriptions, payments, multicast/UDP ingest, and a
self-contained FFmpeg playout engine — no external streaming engine.

## Architecture

```
Internet / IPTV Players
        │
        ▼
┌───────────────────────┐   port 25460 (public)
│  IPTV Middleware      │  ← only public-facing panel
│  (Laravel / Streambox)│
│  • Admin panel        │
│  • Xtream Codes API   │
│  • HLS ingest/proxy   │
│  • VOD upload/serve   │
│  • EPG / subscriptions│
└──────────┬────────────┘
           │ spawns ffmpeg (local processes only)
           ▼
┌───────────────────────┐   filesystem / tmpfs
│  FFmpeg playout       │
│  • Stage 1: -c copy   │  ← zero-freeze loop
│  • Stage 2: encode +  │  ← overlays, logo, clock
│    overlays           │
│  → HLS segments       │
└──────────┬────────────┘
           │ X-Accel-Redirect
           ▼
        Nginx (serves segments)
```

- The middleware is the **single source of truth**: all channels, users, VOD
  and bouquets live here. Nothing else is a dependency.
- Player requests (`/live/`, `/movie/`, `/series/`, `/player_api.php`) are
  authenticated by the middleware; FFmpeg writes HLS segments to disk (RAM-backed
  tmpfs) and Nginx serves them via `X-Accel-Redirect`.
- UDP/multicast reading, scanning, and VOD file upload all live in the
  middleware (Streambox) layer.
- There is no second engine to install, patch, sync to, or keep on a private
  loopback port.

## Requirements

- Ubuntu 22.04 or 24.04 (bare metal or VPS — no Docker)
- Root access for the installer
- PHP 8.2, MySQL 8, Redis, Nginx, FFmpeg (all installed automatically)

## One-Command Install

```bash
sudo bash install.sh
```

Optional flags:

```bash
sudo bash install.sh --domain iptv.example.com --port 25460 --app-dir /opt/iptv-middleware
```

The installer:
1. Installs all system packages (PHP 8.2, MySQL, Redis, Nginx, FFmpeg, Node 20)
2. Creates the middleware MySQL database and user
3. Configures Redis
4. Installs PHP dependencies and builds the frontend assets
5. Writes `.env` with auto-generated secrets
6. Runs database migrations and seeds
7. Configures the public Nginx vhost, kernel tuning (BBR) and PHP-FPM
8. Sets up Supervisor (queue worker + scheduler)
9. Installs systemd services (watchdog, ingest, playout, FFmpeg purge) and file permissions
10. Mounts a RAM-backed tmpfs over the HLS segment directory
11. Opens UFW for the middleware port only
12. Prepares the offline "channel is down" video and reloads services

## Manual Setup (development)

```bash
composer install
npm install
cp .env.example .env
php artisan key:generate
# Edit .env — set DB/Redis and, only if configured on kewirdev.com, KEWIRDEV_API_SECRET
php artisan migrate
php artisan db:seed
npm run dev
php artisan serve --port=25460
```

## License activation

The middleware validates its license online with `https://kewirdev.com/api/license`.
Activate it from the web panel at `/license-required`; IPTV, playlist, and API
content routes remain unavailable until the local installation has a valid
license. Protected endpoints revalidate the installation online at the
`LICENSE_PERIODIC_VALIDATION_INTERVAL` (default: one hour). A license-server
outage does not grant offline access.

`LICENSE_JWT_SECRET` signs short-lived tokens issued by this installation and
defaults to `APP_KEY`. Leave `KEWIRDEV_API_SECRET` empty unless the same shared
secret is configured on kewirdev.com; it is not the local JWT secret.

## API

Versioned under `/api/v1`:

| Endpoint | Description |
|---|---|
| `POST /api/v1/auth/register` | Register |
| `POST /api/v1/auth/login` | Login |
| `GET /api/v1/channels` | Channel list |
| `GET /api/v1/vod` | VOD list |
| `GET /api/v1/epg` | EPG |
| `POST /api/v1/subscription/subscribe` | Subscribe |
| `POST /api/v1/payment/invoice` | Create invoice |

Xtream Codes API (for IPTV players):

| Endpoint | Description |
|---|---|
| `GET /player_api.php` | Auth + stream lists |
| `GET /live/{u}/{p}/{id}.m3u8` | Live stream |
| `GET /movie/{u}/{p}/{id}.mp4` | VOD |
| `GET /series/{u}/{p}/{id}.mp4` | Series episode |
| `GET /get.php` | M3U playlist |

## Project Structure

```
app/
├── Console/Commands/       # Artisan commands (streams:*, ingest:*, epg:*, channels:*)
├── Http/Controllers/
│   ├── Admin/              # Streambox admin panel controllers
│   ├── Api/                # REST API controllers
│   └── XtreamController.php # Xtream Codes protocol + HLS ingest
├── Models/                 # Eloquent models
├── Services/
│   ├── AdminChannel/       # Two-stage playout engine (MyChannelHlsService)
│   ├── StreamingService/   # Multicast/UDP ingest, HLS
│   └── VOD/                # VOD upload, transcoding
config/
├── playout.php             # Playout/encoder config (threads, FIFO, overlays)
├── streaming.php           # HLS/ingest config
├── epg.php                 # EPG config
deploy/
├── nginx-middleware.conf   # Production Nginx vhost
├── iptv-playout@.service   # Systemd per-channel playout unit
├── iptv-playout-ctl        # Privileged start/stop helper (sudoers)
├── iptv-watchdog.*         # Systemd watchdog
├── iptv-ingest.service     # Systemd ingest service
└── iptv-purge-ffmpeg.*     # Systemd FFmpeg cleanup
install.sh                  # Bare-metal auto-installer
```

## Playout

Every "My Channel" runs as two supervised FFmpeg processes connected by a FIFO:

- **Stage 1** — stream-copy loop (`-c copy -stream_loop -1` over a concat list)
  reading the pre-normalised intermediates and feeding Stage 2 through a FIFO.
  No re-encode, so the loop point never freezes.
- **Stage 2** — one encode pass applying fps/timebase normalisation plus the
  logo, watermark, clock, ticker and rotating-canvas overlays, writing HLS
  segments to disk.

Because Stage 2 reads from a pipe, ticker text is re-read from disk every
frame. Logo and watermark canvas changes restart Stage 2 so FFmpeg decodes the
new image. Graph or canvas changes coordinate a fresh Stage 1 NUT header with
Stage 2, keeping the channel supervisor alive and appending HLS segments to
the existing manifest. The current playlist item is placed first for the
reload.

Playlist items can be categorized as **Program** or **Jingle**. Saving category
changes updates the live overlay gate; all channel overlays are hidden while a
jingle is on air. Applying the category uses the coordinated reload above; it
does not stop the broadcast service or reset the HLS manifest.

```bash
# Start / stop / restart a channel's playout (privileged helper, no shell)
sudo iptv-playout-ctl {start|stop|restart|status|show} <channel-slug>

# Run the Linux end-to-end playout test: five playlist clips (one is 1 second), HLS output,
# live playlist switching, overlays, encoder recovery and segment timeline
./deploy/playout-smoke-test.sh
```

The smoke test requires Linux, FFmpeg, FFprobe, PHP and Python 3. It renders
five visually distinct clips, including a one-second item, and verifies each
reaches HLS output while the clock and ticker overlays are enabled. It also
checks coordinated producer/encoder reloads and respects HLS timestamp
discontinuities during segment validation.

### Manual server update

To update an existing Ubuntu installation directly from GitHub, download and
run the updater on that server as root (replace the app path if it differs):

```bash
curl -fsSL https://raw.githubusercontent.com/basilkewir/iptv-middleware/main/update.sh \
  -o /tmp/iptv-update.sh
sudo bash /tmp/iptv-update.sh --app-dir /opt/middleware
```

The updater stages the latest `main` checkout, builds production Composer and
frontend dependencies, then applies the release to the installed app. If Git, Composer, or rsync are missing, it installs them through APT. It
installs Node.js 20 from NodeSource when no supported Node.js is present, and
requires PHP 8.1+. It preserves `.env` and `storage/`,
runs pending migrations, refreshes Laravel caches, restarts the queue worker,
and reloads PHP-FPM. It does not restart any channel playout process. It will
stop before deploying if the app path or running PHP-FPM/queue services do not
match an existing installation.

## UDP / Multicast

Channels with `udp://` or `rtp://` sources are automatically routed through
the shared multicast group reader — one FFmpeg process reads the entire mux
and fans out per-program HLS, preventing socket buffer overflow.

Scan for multicast channels:

```bash
php artisan channels:scan-multicast
```

## VOD Upload

Upload via the admin panel (`/admin/vod`) or the API:

```bash
POST /admin/vod/upload          # file upload
POST /admin/vod/import/url      # import from URL
POST /admin/vod/import/xtream   # import from Xtream source
```

Uploaded files are stored in `storage/app/public/vod/` and served via the
`/storage/` Nginx alias.
