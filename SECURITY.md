# Security Policy

## Supported Versions

Security updates and patches are actively maintained for the following versions of EasyQ:

| Version | Supported          |
| ------- | ------------------ |
| `main`  | :white_check_mark: |
| < 1.0   | :x:                |

## Security Architecture & Controls

EasyQ implements defense-in-depth across its multi-tenant architecture:
* **Tenant Data & Database Isolation:** Dedicated per-tenant databases with strict subdomain and SQLite database name validation to prevent cross-tenant access and path traversal.
* **Workspace Registration Lock:** Public `/register` is open only during initial workspace owner onboarding and returns `403 Forbidden` once an admin user exists.
* **PII Separation & Private Staff Channels:** Public queue endpoints and WebSocket channels strip customer phone numbers and mask last names server-side; full customer records are restricted to authenticated staff via `/admin/queue/status` and private tenant-scoped broadcast channels.
* **Transport, Session & API Hardening:** Baseline HTTP security headers (`X-Content-Type-Options`, `X-Frame-Options`, `Referrer-Policy`, `Permissions-Policy`, production `HSTS`), explicit CORS origins, tenant-scoped rate limiting, finite Sanctum token lifetimes, and encrypted/secure cookies in production.
* **Secret Hygiene:** Sensitive environment variables are excluded from NativePHP desktop builds and never hardcoded in client bundles or provisioning scripts.

## Reporting a Vulnerability

We take the security of EasyQ and its multi-tenant architecture seriously. If you discover a security vulnerability within this project, please do not open a public issue. 

Instead, please report it using one of the following methods:
* **GitHub Private Vulnerability Reporting:** Navigate to the **Security** tab of this repository, select **Advisories**, and click **Report a vulnerability**.
* **Direct Contact:** Reach out directly to the maintainer via the contact information listed on the [@SadeepSachintha](https://github.com/SadeepSachintha) GitHub profile.

**What to expect:**
* You will receive an acknowledgment of your report within 48 hours.
* We will triage the issue and determine the severity and impact.
* If the vulnerability is accepted, we will work to patch it and release a security update as quickly as possible.
* You will be kept informed of the progress and credited in the release notes once the issue is resolved and safely disclosed.
