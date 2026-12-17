# SYNAPSE DDoS & Edge Hardening Runbook

This guide pairs the in-repository origin controls (`docker/nginx.conf`, `docker/php-fpm-pool.conf`, `docker-compose.yml`, `StrictThrottler`, `HeavyActionThrottleFilter`, `LatexReportCompiler` concurrency slots, and Workerman `Hub` limits) with the **external edge controls** required to withstand volumetric L3/L4 and distributed L7 DDoS attacks.

---

## 1. Origin Controls Included in the Repository

| Layer | Control | File |
|---|---|---|
| Nginx edge | `limit_req_zone` (global 30 r/s, auth 10 r/s, verify 5 r/s, API 20 r/s), `limit_conn` (60/IP), 429 responses, 10 s Slowloris timeouts, `X-Accel-Redirect` offload for carousel images | `docker/nginx.conf` |
| Nginx real IP | Commented Cloudflare `set_real_ip_from` + `CF-Connecting-IP` template (no spoofing by default) | `docker/nginx-realip.inc` |
| PHP-FPM | Dynamic worker pool (`PHP_FPM_MAX_CHILDREN=32` instead of upstream default `5`), `pm.max_requests=500`, aligned timeouts (`30s` PHP → `35s` FPM → `40s` Nginx) | `docker/php-fpm-pool.conf`, `Dockerfile` |
| Docker / Redis | Split `redis-session` (`noeviction` + AOF) and `redis-cache` (`allkeys-lru`, no persistence); CPU, memory, and PID limits per container | `docker-compose.yml` |
| App throttling | `StrictThrottler` fails closed (`503`) if Redis falls back to `DummyHandler` in production; per-user `HeavyActionThrottleFilter` on exports/PDF/MIS sync/firmware build (campus-NAT safe) | `app/Services/Security/StrictThrottler.php`, `app/Filters/HeavyActionThrottleFilter.php` |
| Public carousel | 60 s per-tenant login slide cache with write invalidation; `ETag`/`304` + Nginx `X-Accel-Redirect`; 180 r/min per-IP throttle on `/api/v1/auth/carousel` | `app/Services/Carousel/CarouselService.php`, `app/Controllers/CarouselAssetController.php` |
| `pdflatex` cap | Non-blocking `flock()` semaphore caps concurrent TeX compiles (`reportExport.maxConcurrentCompiles=3`) | `app/Services/Reporting/LatexReportCompiler.php` |
| Workerman WS | Per-IP connection ceiling (`realtime.maxConnectionsPerIp=64`) and per-connection frame limit (`realtime.maxMessagesPerSecond=10`) | `app/Services/Realtime/Hub.php`, `app/Config/Realtime.php` |

---

## 2. External Edge Setup (Required for Real DDoS Protection)

Application and Nginx rate limits cannot stop network saturation (SYN/UDP floods) or botnets spanning thousands of IPs. Place **Cloudflare** (or an equivalent DDoS-scrubbing WAF/CDN) in front of the origin using one of two topologies:

### Option A — Cloudflare Tunnel (`cloudflared`) — Recommended for Campus / Self-Hosted
- Run `cloudflared` on the Docker host (or as a sidecar container) forwarding your portal hostnames to `http://web:80` (and `/realtime` to `http://127.0.0.1:8081` if Workerman is enabled).
- **Close inbound ports 80 and 443 on the host firewall.** With zero public inbound ports, attackers cannot bypass Cloudflare or target your origin IP directly.
- In `docker/nginx-realip.inc`, trust **only** the `cloudflared` container/bridge CIDR and set `real_ip_header CF-Connecting-IP;`.

### Option B — Cloudflare Orange-Cloud Proxy + Origin Firewall + Authenticated Origin Pulls (mTLS)
Use this if the server must keep a public IP:
1. Enable **Full (Strict)** TLS in Cloudflare and install a Cloudflare Origin Certificate on your TLS terminator / Nginx.
2. Restrict host firewall (UFW / `iptables` / cloud Security Group) inbound TCP `443` **exclusively** to Cloudflare's published IPv4/IPv6 ranges (`https://www.cloudflare.com/ips-v4`, `ips-v6`), and block port `80` externally.
3. Enable **Authenticated Origin Pulls** in Cloudflare and configure `ssl_client_certificate` + `ssl_verify_client on;` on the TLS-terminating Nginx so direct-to-IP probes fail at the TLS handshake.
4. Uncomment the Cloudflare ranges and `real_ip_header CF-Connecting-IP;` in `docker/nginx-realip.inc`.

---

## 3. Campus Wi-Fi NAT & ESP32 / Mobile WAF Rules

SYNAPSE serves three very different client types. Misconfigured WAF rules can lock out legitimate campus users or break IoT hardware:

1. **Browser portal routes (`/auth/login`, `/guidance/verify/*`, `/portal/*`):**
   - Prefer **Cloudflare Managed Challenge** over hard IP bans when tuning WAF/rate-limiting rules, because hundreds of students share one campus Wi-Fi NAT IP.
   - Keep `docker/nginx.conf` burst limits generous (`burst=60` global, `burst=20` auth) for normal class-start login spikes.
2. **ESP32-S3 BMG devices (`/api/v1/devices/bmg/*`) & Mobile app (`/api/v1/*`):**
   - **Exclude `/api/v1/devices/bmg/*` and `/api/v1/*` from browser JS Challenges and Under Attack Mode**, because ESP32 microcontrollers and native mobile HTTP clients cannot solve interactive browser challenges.
   - Protect these routes instead with:
     - Token authentication (`X-Device-Token` / `Authorization: Bearer ...`) enforced at the origin,
     - Origin `StrictThrottler` + Nginx `synapse_api` rate limits,
     - Optional Cloudflare WAF rule requiring valid `X-Device-Token` header presence on `/api/v1/devices/bmg/*` (or campus static IP allowlist if devices stay on campus LAN).
3. **WebSocket endpoint (`/realtime`):**
   - Cloudflare inspects only the initial HTTP `Upgrade: websocket` handshake, not subsequent frames. Origin protection relies on `Hub`'s `authTimeout`, `maxConnectionsPerIp`, and `maxMessagesPerSecond`.

---

## 4. Real-IP Trust Checklist (Prevent Shared-Bucket Self-DoS)

Do **not** configure both Nginx `real_ip` and broad `App::$proxyIPs` blindly:
- **Preferred:** Restore the real client IP once in `docker/nginx-realip.inc` (Nginx rewrites `$remote_addr`, which `fastcgi_params` passes directly to PHP as `REMOTE_ADDR`) and leave `App::$proxyIPs = []`.
- **Alternative (external proxy straight to PHP):** Configure exact proxy CIDRs in `.env` (`app.proxyIPs.<cidr> = 'X-Forwarded-For'`). Never use wildcards.

---

## 5. Post-Deployment Verification Checklist

1. **Origin bypass check:** From outside the network, attempt to connect directly to the server's raw IP on ports 80/443 — connection must be dropped or rejected.
2. **Real-IP verification:** Sign in from an external IP and verify Nginx access logs record the visitor's real IP (not a Cloudflare or Docker bridge IP).
3. **Header-spoofing check:** Send `X-Forwarded-For: 198.51.100.77` directly to the public hostname and confirm rate limits still count against your true IP, not the spoofed header.
4. **Redis split check:** Run `docker compose exec redis-session redis-cli CONFIG GET maxmemory-policy` (`noeviction`) and `docker compose exec redis-cache redis-cli CONFIG GET maxmemory-policy` (`allkeys-lru`).
5. **ESP32 / Mobile smoke test:** While Managed Challenge is enabled for browser routes, verify `/api/v1/auth/carousel` and `/api/v1/devices/bmg/heartbeat` still return expected JSON responses without HTML challenge pages.
