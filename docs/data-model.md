# Initial data model

- tenants: id, name, status, created_at
- users: id, tenant_id nullable for platform staff, email, password hash, status
- roles, permissions, role_assignments: scoped authorization
- devices: id, enrollment_status, public_id, model, android_version, app_version, last_seen_at
- sim_cards: id, device_id, slot_index, operator, phone_number, status, last_seen_at
- tenant_sim_assignments: tenant_id, sim_card_id, allocation_mode, validity, approved_by
- contacts: id, tenant_id, normalized_number, metadata
- recipient_consents: tenant_id, normalized_number, source, purpose, collected_at, revoked_at
- suppressions: tenant_id, normalized_number, reason, created_at
- campaigns: id, tenant_id, status, created_by, scheduled_at
- messages: id, tenant_id, campaign_id, destination, text, encoding, segment_count, status
- attempts: id, message_id, device_id, sim_card_id, lease_token, state, client_attempt_id, timestamps
- delivery_receipts: attempt_id, receipt_type, raw_code, observed_at
- usage_events: tenant_id, message_id, event_type, segment_count, created_at
- audit_events: actor_id, tenant_id nullable, action, entity_type, entity_id, created_at

Constraints: tenant-scoped unique contacts, globally unique message and attempt IDs, unique lease tokens, all relevant foreign keys. Usage events are append-only and reconcilable.
