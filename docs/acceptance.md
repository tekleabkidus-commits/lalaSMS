# Acceptance criteria

- Tenant A cannot access or modify tenant B messages, contacts, campaigns, receipts or API keys.
- Device enrollment authenticated, revocable and auditable.
- No message dispatched without tenant authorization, approved SIM assignment, consent and suppression checks.
- Every attempt durably tracked on server and Android.
- A lost acknowledgement never triggers a blind resend of a possibly transmitted SMS.
- Sending confirmation, delivery confirmation, unavailable delivery receipt and error are distinct.
- Duplicate callbacks and delivery receipts are idempotent.
- Campaign pause stops new assignments but preserves in-flight message status.
- Quotas correctly account for multipart Unicode/Amharic SMS segments.
- Per-SIM rate remains within explicitly configured permitted limits.
- Android reboot, network loss and crash recovery tested.
- Reports reconcile with message and attempt records.
- Live sending disabled until permissions, authorization and opted-in pilot are approved.
