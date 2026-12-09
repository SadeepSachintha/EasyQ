# Production Handover Plan - EasyQ Desktop Application

EasyQ has been successfully converted into an enterprise-grade, fully production-ready, offline-first desktop application using **NativePHP (Electron)**. This handover document serves as a guide for building, packaging, troubleshooting, and releasing the application.

---

## 1. Architectural Highlights & Offline Readiness

To make EasyQ operate independently as a local desktop program without needing a central cloud server, the following components were built into the runtime:

### A. Subdomain Routing Bypass
* **Mechanism:** In Electron, we registered Chromium CLI `host-rules` that map `*.localhost` requests to the loopback `127.0.0.1`.
* **Security Middleware override:** Overrode the base NativePHP security rules using a custom middleware [CustomPreventRegularBrowserAccess.php](app/Http/Middleware/CustomPreventRegularBrowserAccess.php) bound in the IoC container. This allows offline requests on loopbacks (`localhost`, `127.0.0.1`) and subdomains (`*.localhost`) to bypass strict session security cookie requirements, resolving a silent `403 Forbidden` crash.

### B. Production-Grade SQLite Tenancy Manager
* **Database Driver:** MariaDB (port 3307) is used in local web development. In the compiled production package, NativePHP runs entirely on **SQLite** (under the hood of embedded PHP binaries).
* **Storage Location & Path Validation:** Databases are dynamically created and stored securely inside the user's roaming directory (`C:\Users\<username>\AppData\Roaming\easyq\database\`). [SQLiteProductionDatabaseManager.php](app/Tenancy/SQLiteProductionDatabaseManager.php) validates database names against `^[a-zA-Z0-9_-]+$` to prevent path traversal.
* **Database-Agnostic Timing Queries:** Refactored MySQL-specific `TIMESTAMPDIFF()` queries inside [QueueController.php](app/Http/Controllers/Tenant/QueueController.php) to inspect the active connection. When run on SQLite, it shifts queries to native seconds difference calculation:
  `select AVG(strftime("%s", completed_at) - strftime("%s", called_at))`
  This resolved the fatal `General error: 1 no such column: SECOND` crashes on the dashboard.

### C. Self-Contained WebSockets (Laravel Reverb)
* **Daemon Execution:** The Laravel Reverb WebSocket daemon starts automatically as a background child process when the Electron window launches, managed by [NativeAppServiceProvider.php](app/Providers/NativeAppServiceProvider.php) (which also restricts Electron DevTools to local environments).
* **Environment-Driven Client Config:** [resources/js/bootstrap.js](resources/js/bootstrap.js) reads `VITE_REVERB_APP_KEY`, `VITE_REVERB_HOST`, `VITE_REVERB_PORT`, and `VITE_REVERB_SCHEME` from the build environment instead of shipping hardcoded fallback credentials. If `VITE_REVERB_APP_KEY` is not configured, Echo initialization is skipped cleanly and pages fall back to periodic HTTP polling.
* **Channel Isolation:** Public displays and check-in widgets subscribe to the sanitized public channel `tenant.{id}.queue`, while authenticated staff dashboards subscribe to the private channel `tenant.{id}.admin.queue` authorized through tenant-scoped `/broadcasting/auth`.

---

## 2. Production Build Exclusions & Security Hardening

To keep the final build directory light, clean, and free of sensitive credentials:
1. **Developer Assets Exclusions:** Excluded development-only directories (`db-data`, `dist`) in [config/nativephp.php](config/nativephp.php) to avoid locked binary file conflicts during compilation.
2. **Vite Hot-Reload Exclusion:** Added `public/hot` to `cleanup_exclude_files` to prevent local development hot-reload parameters from leaking into production, guaranteeing static production asset mounting.
3. **Secret Scrubbing:** Configured `cleanup_env_keys` in [config/nativephp.php](config/nativephp.php) to strip sensitive credentials (`TWILIO_*`, `REVERB_APP_SECRET`, `DB_PASSWORD`, `MAIL_PASSWORD`, `REDIS_PASSWORD`) from packaged builds.
4. **Runtime Security Controls:** Production builds enforce workspace registration lock (public `/register` returns `403 Forbidden` once an admin exists), server-side PII stripping on public queue endpoints, baseline HTTP security headers ([SecurityHeaders.php](app/Http/Middleware/SecurityHeaders.php)), explicit CORS origins ([config/cors.php](config/cors.php)), finite Sanctum token lifetimes ([config/sanctum.php](config/sanctum.php)), and encrypted/secure session cookies in production ([config/session.php](config/session.php)).

---

## 3. Package Compilation & Local Testing

If you need to compile a standalone installer setup executable (`.exe`) on your machine:

### Step 1: Terminate Existing Instances
Ensure all previous backend PHP daemons and easyq processes are closed to release file handles:
```powershell
Get-Process -Name "easyq" -ErrorAction SilentlyContinue | Stop-Process -Force
Get-Process -Name "php" -ErrorAction SilentlyContinue | Where-Object { $_.Path -like "*AppData*" } | Stop-Process -Force
```

### Step 2: Compile Production Assets
```powershell
# Compile Vite assets
npm.cmd run build
```

### Step 3: Package the Desktop Installer
```powershell
# Run the NativePHP builder
php artisan native:build win
```
When prompted for the CPU architecture choice, type `0` to select `x64` (standard 64-bit Windows). The output installer will be created at:
`D:\xampp\htdocs\EasyQ\dist\EasyQ-1.0.0-setup.exe`

---

## 4. Automated CI/CD Release Pipeline

New official releases are generated automatically via the GitHub Actions runner.

1. **Workflow Location:** [.github/workflows/release.yml](.github/workflows/release.yml)
2. **Trigger:** Create and push a version tag matching the `v*` format:
   ```bash
   git tag v1.1.3
   git push origin v1.1.3
   ```
3. **Execution:** The pipeline kicks off parallel builds on Windows, macOS, and Linux runners, compiles the production code, packages the executable installers, and creates a draft release containing the distribution bundles under your GitHub Releases.
