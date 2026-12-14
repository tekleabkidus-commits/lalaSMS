# LalaSMS architecture (v0.1)

## Components
- Laravel API: authentication, tenant-bound reads/writes, device enrollment, SIM assignments, campaigns, consent checks, outbound message state machine, reporting, and staff audit.
- React + TypeScript web: platform superadmin and isolated tenant portals with role-based permissions.
- Kotlin Android gateway: device enrollment, SIM discovery, secure connection, local persistent job journal and SmsManager status callbacks.

## Tenant and SIM isolation
Every tenant-owned record has a non-null tenant ID. Tenant users must be scoped by server-side policies and query constraints. Device/SIM assignments require platform-admin approval. Shared SIM access must be explicit and compatible with operator rules. The sender number shown to recipients is ordinarily the physical SIM number.

## Delivery model
States: QUEUED -> ASSIGNED -> DISPATCHING -> SENT -> DELIVERED. Other states: TEMP_FAILED, PERM_FAILED, UNKNOWN, CANCELLED, SUPPRESSED.
Device persists a job and unique attempt ID locally before acknowledging assignment. The server tracks leases and attempts. Device journals the attempt before calling SmsManager; callbacks are persisted and synchronized. Uncertain results after disconnection are marked UNKNOWN and reconciled, not blindly resent.
Distinguish carrier acceptance from confirmed recipient delivery. Count encoding and SMS segments.

## Compliance and security
Configured rate per SIM must respect carrier-approved limits. Require recipient consent, opt-outs, suppression checks, tenant quotas and appropriate quiet hours. No SIM cycling to evade limits. Use TLS, revocable device authentication, masked identifiers, strict RBAC, tenant isolation tests and audit logs.

## Roadmap
1. Multi-tenant data model and authorization tests.
2. Device enrollment, SIM inventory, heartbeats.
3. Contacts, consent, campaign intake.
4. Durable queue, attempt journal, Android callbacks, reconciliation.
5. Tenant dashboard, reports, quotas.
6. Controlled carrier-approved pilot.

## Implemented boundaries (0.1)

The opening design describes the target. Current execution stops at simulation. A Laravel modular monolith serves the compiled SPA and JSON. Session requests use CSRF. The v1 API uses Sanctum and the intersection of token abilities and current account permissions. Gateway routes use separate random credentials. PostgreSQL is authoritative, including the pending queue, attempt IDs, consent history, suppressions and integer ledger. Redis carries Horizon jobs and cache locks. No external SMS provider is present.

Tenant IDs come from the authenticated user. Null tenant IDs identify platform staff. Access middleware checks the account, tenant and capability for each route. SQL queries scope tenant-owned resources, with composite foreign keys for critical links. Sensitive fields are omitted from platform message listings. There is no PostgreSQL row-level security. Review new queries for scope and add negative tests before exposing them.

Campaign intake deduplicates normalized numbers, resolves a maximum of 5,000 registered contacts, expands names and computes GSM-7 or UTF-16 estimates. A UUID request key and payload hash prevent duplicate campaign creation. A platform simulator locks the tenant, campaign, message, contact, assignment, SIM and device before checking eligibility. Segment budgets, free units, usage charge and assignment are committed together. Simulation charges at synthetic submission even when a later result fails. This is a test policy only.

Receipt uniqueness is per attempt and state. The scheduler reconciles unanswered dispatches to unconfirmed. Only explicit later evidence can advance them. There is no automatic SMS retry. Each simulated transition creates a durable webhook event per active endpoint. Redis failure can delay notification while PostgreSQL retains the outbox. Workers make at most six attempts with exponential delay and deduplicate by event ID. Recipients must also deduplicate.

Web pages poll every 15 seconds. Phone foreground sync runs about every minute while visible. WorkManager provides best-effort background sync with a minimum 15-minute interval. A three-minute freshness limit closes eligibility when the device sleeps. The phone mirrors up to 100 pending simulation events per heartbeat without receiving message text or recipients. Android posts device-scoped event IDs to `/api/gateway/journal` after SQLite commit. A missing acknowledgement causes replay of status metadata only. It never serves as a live sender in this build.
