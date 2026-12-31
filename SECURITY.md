# Security Policy

Last updated: 2026-12-26. This policy covers the SiroPHP application
skeleton (`sirosoft/api`). The framework core (`sirosoft/core`) has its
own policy in
[siro-core/SECURITY.md](https://github.com/SiroSoft/siro-core/blob/main/SECURITY.md);
report core issues there, skeleton issues here — either route reaches
the same maintainer.

## Supported versions

| Version | Supported |
| ------- | --------- |
| 1.2.x   | ✅ (latest line; security fixes land here first) |
| < 1.2   | ❌ — upgrade to the latest 1.2.x release first |

Only the latest minor line receives security fixes. If you are on an
older line, upgrade to the latest 1.2.x release first; if the issue
still reproduces there, report it.

## Reporting a vulnerability

Please report privately — do not open a public issue for a suspected
vulnerability.

1. **Preferred:** GitHub private vulnerability reporting on this
   repository (Security tab → "Report a vulnerability"). It is enabled.
2. **Email:** founder@sirophp.com with subject `[security] <short summary>`.

Include: affected version, a minimal reproduction (route/code/config),
the impact you observed, and any suggested fix. Please do not exploit
the vulnerability beyond what is needed to demonstrate it, and do not
access or modify other people's data.

## What to expect

- Acknowledgement within **3 business days**.
- An initial severity assessment after triage; we will tell you whether
  we accept the report and the target fix window.
- Coordinated disclosure: we agree on a disclosure date with you,
  publish the fix in a patch release, and credit you in the advisory
  and the Hall of Fame below unless you ask not to be named.
- There is currently **no paid bug-bounty program** and no swag.
  Recognition is credit in the advisory, the changelog, and this
  Hall of Fame.

Target fix windows after a report is accepted (best effort, severity is
assessed during triage): Critical (RCE, auth bypass, SQL injection with
data exfiltration) — emergency patch, target 7 days; High — target
14 days; Medium/Low — next scheduled release. If we cannot meet a
window we will say so and explain why rather than going silent.

## Known limitations (honest status)

- No independent third-party penetration test has been run recently.
  Do not describe SiroPHP as penetration-tested or ASVS-certified.
- The in-core `Ai/` track is **EXPERIMENTAL**; its Gemini and Anthropic
  provider integrations have not been live-verified and have not had a
  dedicated security review. Treat AI-generated output as untrusted
  input.
- Debug/trace features are for development and controlled diagnostics.
  Keep `APP_DEBUG=false` in production.

## Hall of Fame

Security researchers who responsibly disclosed vulnerabilities in
SiroPHP:

- **Ahmad Alanazi (0x4161)** — 2026-12-24: arbitrary file deletion via
  post `cover_image`, refresh tokens surviving logout/password change,
  and client-priced order totals. Fixed in skeleton v1.2.4 / core
  v1.6.7 the same day. Thank you.
