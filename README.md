# LalaSMS

Multi-tenant SMS management platform using authorized Android phones and physical SIM cards.

## Scope

- Platform-owner and isolated tenant administration.
- Tenant campaigns, contact imports, consent and suppression management.
- Android gateway registration, device/SIM inventory and health monitoring.
- Persistent message processing, explicit message statuses, delivery callbacks and safe handling of uncertain outcomes.
- Per-SIM rate policies based on carrier permissions; no mechanisms for bypassing operator limits.
- Usage metering, audit logs and tenant API access.

## Architecture

The planned monorepo has `backend/` (Laravel), `web/` (React + TypeScript) and `android/` (Kotlin). Initial development should prioritize tenant isolation and reliable, auditable delivery state management before enabling live sending.

## Important constraints

- For authorized and consent-based messaging only. Recipient opt-outs must be honored.
- Actual permitted throughput is determined by phone/Android behavior and carrier plans, not by software capacity. 25 SMS/minute/phone is an unverified goal, not a guaranteed rate.
- 'Sent' and 'delivered' must be reported distinctly; zero delivery failures cannot be guaranteed.
- Unknown send outcomes must be reconciled instead of blindly retried to avoid duplicates.

## Status

Repository initialized. Application code, tests, APK and deployment are not yet implemented.
