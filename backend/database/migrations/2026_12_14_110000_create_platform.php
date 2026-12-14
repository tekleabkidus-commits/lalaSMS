<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
CREATE TABLE tenants (
 id bigserial PRIMARY KEY, name text NOT NULL UNIQUE, active boolean NOT NULL DEFAULT true,
 price bigint NOT NULL DEFAULT 0 CHECK(price>=0), balance bigint NOT NULL DEFAULT 0,
 credit_limit bigint NOT NULL DEFAULT 0 CHECK(credit_limit>=0), free_segments int NOT NULL DEFAULT 0 CHECK(free_segments>=0),
 daily_limit int NOT NULL DEFAULT 0, monthly_limit int NOT NULL DEFAULT 0, created_at timestamptz DEFAULT now()
);
CREATE TABLE roles (id bigserial PRIMARY KEY, tenant_id bigint REFERENCES tenants, name text NOT NULL, abilities jsonb NOT NULL, UNIQUE NULLS NOT DISTINCT(tenant_id,name));
ALTER TABLE users ADD tenant_id bigint REFERENCES tenants, ADD role text NOT NULL DEFAULT 'analyst', ADD active boolean NOT NULL DEFAULT true;
CREATE INDEX users_scope ON users(tenant_id,role);
CREATE TABLE devices (
 id bigserial PRIMARY KEY, name text NOT NULL, activation char(64) UNIQUE, expires_at timestamptz,
 credential char(64) UNIQUE, paused boolean DEFAULT true, revoked boolean DEFAULT false,
 last_seen timestamptz, health jsonb, created_at timestamptz DEFAULT now()
);
CREATE TABLE heartbeats(id bigserial PRIMARY KEY,device_id bigint REFERENCES devices NOT NULL,health jsonb NOT NULL,created_at timestamptz DEFAULT now());
CREATE TABLE sims (
 id bigserial PRIMARY KEY, device_id bigint NOT NULL REFERENCES devices, slot int NOT NULL, subscription int NOT NULL,
 operator text NOT NULL, phone text UNIQUE, available boolean DEFAULT true, approved boolean DEFAULT false,
 per_minute integer DEFAULT 0 CHECK(per_minute>=0), evidence text, shared boolean DEFAULT false,
 last_seen timestamptz, UNIQUE(device_id,subscription)
);
CREATE TABLE assignments (
 id bigserial PRIMARY KEY, tenant_id bigint NOT NULL REFERENCES tenants, sim_id bigint NOT NULL REFERENCES sims,
 active boolean DEFAULT true, created_at timestamptz DEFAULT now(), UNIQUE(tenant_id,id)
);
CREATE UNIQUE INDEX one_assignment ON assignments(tenant_id,sim_id) WHERE active;
CREATE TABLE contacts (
 id bigserial PRIMARY KEY, tenant_id bigint NOT NULL REFERENCES tenants, phone text NOT NULL, name text NOT NULL,
 group_name text, created_at timestamptz DEFAULT now(), UNIQUE(tenant_id,phone), UNIQUE(tenant_id,id)
);
CREATE TABLE consents (
 id bigserial PRIMARY KEY, tenant_id bigint NOT NULL, contact_id bigint NOT NULL,
 source text NOT NULL, granted boolean NOT NULL, created_at timestamptz DEFAULT now(),
 FOREIGN KEY(tenant_id,contact_id) REFERENCES contacts(tenant_id,id)
);
CREATE INDEX consent_history ON consents(tenant_id,contact_id,id DESC);
CREATE TABLE suppressions (
 id bigserial PRIMARY KEY,tenant_id bigint NOT NULL REFERENCES tenants, phone text NOT NULL,
 reason text NOT NULL,created_at timestamptz DEFAULT now(),UNIQUE(tenant_id,phone)
);
CREATE TABLE templates (id bigserial PRIMARY KEY,tenant_id bigint NOT NULL REFERENCES tenants,name text NOT NULL,body text NOT NULL);
CREATE TABLE campaigns (
 id bigserial PRIMARY KEY, tenant_id bigint NOT NULL REFERENCES tenants, name text NOT NULL, body text NOT NULL,
 assignment_id bigint NOT NULL, status text NOT NULL DEFAULT 'draft', scheduled_at timestamptz NOT NULL,
 request_key text NOT NULL, fingerprint text NOT NULL,created_at timestamptz DEFAULT now(),
 UNIQUE(tenant_id,id), UNIQUE(tenant_id,request_key),
 FOREIGN KEY(tenant_id,assignment_id) REFERENCES assignments(tenant_id,id)
);
CREATE TABLE messages (
 id bigserial PRIMARY KEY,tenant_id bigint NOT NULL,campaign_id bigint NOT NULL,contact_id bigint NOT NULL,
 body text NOT NULL,encoding text NOT NULL,segments int NOT NULL CHECK(segments>0),status text NOT NULL,
 created_at timestamptz DEFAULT now(),updated_at timestamptz DEFAULT now(),
 UNIQUE(tenant_id,id), UNIQUE(campaign_id,contact_id),
 FOREIGN KEY(tenant_id,campaign_id) REFERENCES campaigns(tenant_id,id),
 FOREIGN KEY(tenant_id,contact_id) REFERENCES contacts(tenant_id,id)
);
CREATE INDEX message_queue ON messages(tenant_id,status,id);
CREATE TABLE attempts (
 id uuid PRIMARY KEY,tenant_id bigint NOT NULL,message_id bigint NOT NULL,sim_id bigint NOT NULL REFERENCES sims,
 state text NOT NULL, segments int NOT NULL,created_at timestamptz DEFAULT now(),updated_at timestamptz DEFAULT now(),
 UNIQUE(tenant_id,id), FOREIGN KEY(tenant_id,message_id) REFERENCES messages(tenant_id,id)
);
CREATE INDEX sim_usage ON attempts(sim_id,created_at);
CREATE INDEX tenant_usage ON attempts(tenant_id,created_at);
CREATE TABLE receipts (
 id bigserial PRIMARY KEY,tenant_id bigint NOT NULL,attempt_id uuid NOT NULL,state text NOT NULL,created_at timestamptz DEFAULT now(),
 FOREIGN KEY(tenant_id,attempt_id) REFERENCES attempts(tenant_id,id), UNIQUE(attempt_id,state)
);
CREATE TABLE ledger (
 id bigserial PRIMARY KEY,tenant_id bigint NOT NULL REFERENCES tenants, amount bigint NOT NULL, balance bigint NOT NULL,
 reason text NOT NULL,request_key text NOT NULL,segments int NOT NULL DEFAULT 0, created_at timestamptz DEFAULT now(),
 UNIQUE(tenant_id,request_key)
);
CREATE TABLE audit (
 id bigserial PRIMARY KEY,tenant_id bigint REFERENCES tenants,actor bigint REFERENCES users,action text NOT NULL,subject text,created_at timestamptz DEFAULT now()
);
CREATE INDEX audit_scope ON audit(tenant_id,id);
CREATE OR REPLACE FUNCTION immutable_history() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN RAISE EXCEPTION 'append-only record'; END $$;
CREATE TRIGGER guard_ledger BEFORE UPDATE OR DELETE ON ledger FOR EACH ROW EXECUTE FUNCTION immutable_history();
CREATE TRIGGER guard_audit BEFORE UPDATE OR DELETE ON audit FOR EACH ROW EXECUTE FUNCTION immutable_history();
SQL);
    }

    public function down(): void
    {
        DB::unprepared('DROP TABLE audit,ledger,receipts,attempts,messages,campaigns,templates,suppressions,consents,contacts,assignments,sims,heartbeats,devices,roles;
 ALTER TABLE users DROP tenant_id,DROP role,DROP active;
 DROP TABLE tenants; DROP FUNCTION immutable_history();');
    }
};
