<?php

use App\Phones\Login;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Tables for the simple sender. Earlier tables (campaigns, messages, ledger…) are
 * left in place untouched so no history is lost. The application no longer uses them.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
-- One phone login per tenant. Every phone connected with it belongs to that tenant.
ALTER TABLE tenants ADD phone_username text UNIQUE, ADD phone_password text;

ALTER TABLE devices ADD install char(64), ADD model text, ADD connected_at timestamptz;
-- A physical phone can only be connected to one tenant at a time.
CREATE UNIQUE INDEX one_tenant_per_phone ON devices(install) WHERE NOT revoked;

ALTER TABLE sims DROP CONSTRAINT IF EXISTS sims_phone_key;
ALTER TABLE sims ADD network text NOT NULL DEFAULT 'other', ADD enabled boolean NOT NULL DEFAULT true,
 ADD ready boolean NOT NULL DEFAULT true, ADD signal int, ADD rate int NOT NULL DEFAULT 20, ADD max_rate int NOT NULL DEFAULT 60,
 ADD streak int NOT NULL DEFAULT 0, ADD rests int NOT NULL DEFAULT 0,
 ADD resting_until timestamptz, ADD problem text;

CREATE TABLE groups (
 id bigserial PRIMARY KEY, tenant_id bigint NOT NULL REFERENCES tenants, name text NOT NULL,
 created_at timestamptz NOT NULL DEFAULT now(), UNIQUE(tenant_id,name)
);
CREATE TABLE group_numbers (
 group_id bigint NOT NULL REFERENCES groups ON DELETE CASCADE, phone text NOT NULL, PRIMARY KEY(group_id,phone)
);

CREATE TABLE sends (
 id bigserial PRIMARY KEY, tenant_id bigint NOT NULL REFERENCES tenants, user_id bigint REFERENCES users,
 body text NOT NULL, segments int NOT NULL, status text NOT NULL, audience text NOT NULL,
 total int NOT NULL DEFAULT 0, blocked int NOT NULL DEFAULT 0, request_key uuid NOT NULL,
 starts_at timestamptz NOT NULL DEFAULT now(), finished_at timestamptz, created_at timestamptz NOT NULL DEFAULT now(),
 UNIQUE(tenant_id,request_key)
);
CREATE INDEX open_sends ON sends(tenant_id,starts_at) WHERE status='sending';
CREATE TABLE send_sims (
 send_id bigint NOT NULL REFERENCES sends ON DELETE CASCADE, sim_id bigint NOT NULL REFERENCES sims, PRIMARY KEY(send_id,sim_id)
);

-- status: queued, sending (held by one phone), sent, failed, unconfirmed, blocked, cancelled
CREATE TABLE texts (
 id bigserial PRIMARY KEY, send_id bigint NOT NULL REFERENCES sends ON DELETE CASCADE, tenant_id bigint NOT NULL,
 phone text NOT NULL, network text NOT NULL, status text NOT NULL DEFAULT 'queued', tries int NOT NULL DEFAULT 0,
 sim_id bigint REFERENCES sims, lease uuid, lease_ends timestamptz, next_try timestamptz NOT NULL DEFAULT now(),
 error text, updated_at timestamptz NOT NULL DEFAULT now(), UNIQUE(send_id,phone)
);
CREATE INDEX texts_waiting ON texts(send_id,network,id) WHERE status='queued';
CREATE INDEX texts_held ON texts(sim_id) WHERE status='sending';
CREATE INDEX texts_overdue ON texts(tenant_id,lease_ends) WHERE status='sending';
CREATE INDEX texts_by_status ON texts(send_id,status);
CREATE INDEX texts_by_number ON texts(tenant_id,phone);
CREATE INDEX texts_sent_by_sim ON texts(sim_id,updated_at) WHERE status='sent';
CREATE INDEX texts_recent ON texts(tenant_id,updated_at);

-- Bring existing contact groups across as plain number lists.
INSERT INTO groups(tenant_id,name)
 SELECT DISTINCT tenant_id, coalesce(nullif(trim(group_name),''),'Earlier contacts') FROM contacts;
INSERT INTO group_numbers(group_id,phone)
 SELECT g.id,c.phone FROM contacts c JOIN groups g ON g.tenant_id=c.tenant_id
  AND g.name=coalesce(nullif(trim(c.group_name),''),'Earlier contacts') ON CONFLICT DO NOTHING;
SQL);
        foreach (DB::table('tenants')->get() as $tenant) {
            DB::table('tenants')->where('id', $tenant->id)->update(Login::fresh($tenant->name));
        }
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
DROP TABLE texts,send_sims,sends,group_numbers,groups;
ALTER TABLE sims DROP network,DROP enabled,DROP ready,DROP signal,DROP rate,DROP max_rate,DROP streak,DROP rests,DROP resting_until,DROP problem;
DROP INDEX one_tenant_per_phone; ALTER TABLE devices DROP install,DROP model,DROP connected_at;
ALTER TABLE tenants DROP phone_username,DROP phone_password;
SQL);
    }
};
