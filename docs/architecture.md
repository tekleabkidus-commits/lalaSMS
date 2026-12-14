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
