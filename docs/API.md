# LalaSMS API v1

See [OpenAPI](openapi.yaml). Create a credential in the tenant console. Grant campaigns to submit drafts, list senders and cancel queued messages, reports to read status, billing to view account balance. A token cannot exceed its issuer's current permissions. Default limit is 60 requests per minute per authenticated user. Use JSON and HTTPS. No endpoint in this build sends a real message.

```sh
# Supply BASE, TOKEN and a synthetic registered TEST_NUMBER securely.
curl -fsS -H "Authorization: Bearer $TOKEN" -H 'Accept: application/json' "$BASE/api/v1/senders"
# Use a real assignment ID from the previous response. Reuse KEY and payload on network retry.
KEY=$(node -p 'crypto.randomUUID()')
curl -fsS -H "Authorization: Bearer $TOKEN" -H "Idempotency-Key: $KEY" \
  -H 'Accept: application/json' -H 'Content-Type: application/json' \
  -d "{\"name\":\"Example\",\"assignment_id\":$ASSIGNMENT,\"phones\":[\"$TEST_NUMBER\"],\"body\":\"Hello {{name}}\"}" \
  "$BASE/api/v1/messages"
curl -fsS -H "Authorization: Bearer $TOKEN" -H 'Accept: application/json' "$BASE/api/v1/campaigns/$CAMPAIGN"
```

Submission returns the existing API v1 campaign ID for a single send. In the dashboard, each standalone submission opens its own named campaign. Open that campaign and approve the corresponding message. A dashboard campaign can contain multiple independent sends. Each send retains its own API v1 campaign ID, labeled **Send id** on recipient rows. Use this ID for API v1 status requests. Use the dashboard campaign ID for aggregate usage reports. The campaign status response includes paginated message IDs. Use the individual message ID for cancellation. HTTP 401 means authentication failed, 403 means access denied, 404 means no scoped record, 409 means conflicting payload or transition, 422 means invalid input and 429 means throttled. Never change the idempotency key to resolve a timeout.

## Webhook receiver

Set WEBHOOK_DESTINATIONS to a JSON object such as `{"42":["https://receiver.example.org/events"]}` and refresh cached configuration. Register the exact URL under Webhooks. Store the returned key immediately. The receiver gets a JSON POST with event_id, message_id, status and simulation. Validate X-Lala-Time as a Unix timestamp with a short freshness window. Compare X-Lala-Signature in constant time against lowercase hex HMAC-SHA256 over timestamp, a literal dot and the raw HTTP body, using the returned key. Deduplicate event IDs before applying effects and acknowledge with 2xx. Delivery can arrive out of order. Reconcile against current message status. Inbound SMS events are unavailable.
