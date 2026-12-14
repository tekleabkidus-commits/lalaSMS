<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        // Existing devices can serve several tenants. Never infer ownership from a SIM.
        DB::unprepared(<<<'SQL'
ALTER TABLE devices ADD tenant_id bigint REFERENCES tenants;
CREATE INDEX devices_by_tenant ON devices(tenant_id,id);

-- Keep the existing campaign IDs as independent sends for the scheduler, Android
-- queue, API v1, message receipts and retries. A series is the named campaign.
CREATE TABLE campaign_series (
 id bigserial PRIMARY KEY, tenant_id bigint NOT NULL REFERENCES tenants,
 name text NOT NULL, request_key uuid, created_at timestamptz NOT NULL DEFAULT now(),
 UNIQUE(tenant_id,id), UNIQUE(tenant_id,request_key)
);
ALTER TABLE campaigns ADD series_id bigint, ADD group_name text;
INSERT INTO campaign_series(id,tenant_id,name,created_at)
 SELECT id,tenant_id,name,coalesce(created_at,now()) FROM campaigns;
SELECT setval('campaign_series_id_seq',coalesce(max(id),0)+1,false) FROM campaign_series;
UPDATE campaigns SET series_id=id;
ALTER TABLE campaigns ALTER COLUMN series_id SET NOT NULL,
 ADD FOREIGN KEY(tenant_id,series_id) REFERENCES campaign_series(tenant_id,id);
CREATE INDEX sends_by_series ON campaigns(series_id,id);

-- Standalone submissions (including older clients during rollout) need their own
-- named campaign. Never combine two submissions just because their names match.
CREATE OR REPLACE FUNCTION standalone_campaign() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
 INSERT INTO campaign_series(tenant_id,name) VALUES (NEW.tenant_id,NEW.name)
 RETURNING id INTO NEW.series_id;
 RETURN NEW;
END $$;
CREATE TRIGGER group_standalone_send BEFORE INSERT ON campaigns
 FOR EACH ROW WHEN (NEW.series_id IS NULL) EXECUTE FUNCTION standalone_campaign();
SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
DROP TRIGGER group_standalone_send ON campaigns;
DROP FUNCTION standalone_campaign();
ALTER TABLE campaigns DROP COLUMN series_id, DROP COLUMN group_name;
DROP TABLE campaign_series;
ALTER TABLE devices DROP COLUMN tenant_id;
SQL);
    }
};
