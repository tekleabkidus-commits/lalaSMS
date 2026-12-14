<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
ALTER TABLE users ADD mfa_secret text, ADD mfa_step bigint DEFAULT 0;
CREATE TABLE hooks (
 id bigserial PRIMARY KEY,tenant_id bigint NOT NULL REFERENCES tenants,url text NOT NULL,
 secret text NOT NULL,active boolean DEFAULT true, UNIQUE(tenant_id,id)
);
CREATE UNIQUE INDEX unique_hook ON hooks(tenant_id,url) WHERE active;
CREATE TABLE deliveries (
 id bigserial PRIMARY KEY,tenant_id bigint NOT NULL,hook_id bigint NOT NULL,message_id bigint NOT NULL,
 state text NOT NULL,tries int DEFAULT 0,next_try timestamptz DEFAULT now(),sent_at timestamptz,
 last_code int,created_at timestamptz DEFAULT now(),
 FOREIGN KEY(tenant_id,hook_id) REFERENCES hooks(tenant_id,id),
 FOREIGN KEY(tenant_id,message_id) REFERENCES messages(tenant_id,id),
 UNIQUE(hook_id,message_id,state)
);
CREATE INDEX pending_hooks ON deliveries(next_try) WHERE sent_at IS NULL AND tries<6;
CREATE INDEX campaign_status ON messages(campaign_id,status);
CREATE INDEX stale_attempts ON attempts(updated_at) WHERE state='dispatching';
CREATE INDEX ledger_month ON ledger(tenant_id,created_at);
SQL);
    }

    public function down(): void
    {
        DB::unprepared('DROP TABLE deliveries,hooks; DROP INDEX campaign_status,stale_attempts,ledger_month; ALTER TABLE users DROP mfa_secret,DROP mfa_step;');
    }
};
