<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
ALTER TABLE sims ADD pool text;
ALTER TABLE tenants ADD timezone text NOT NULL DEFAULT 'Africa/Addis_Ababa', ADD quiet_start int, ADD quiet_end int;
CREATE TABLE releases (
 id bigserial PRIMARY KEY, version text UNIQUE NOT NULL, sha256 char(64) NOT NULL,
 notes text NOT NULL, created_at timestamptz DEFAULT now()
);
CREATE INDEX contacts_by_group ON contacts(tenant_id,group_name);
CREATE INDEX messages_by_period ON messages(tenant_id,created_at);
CREATE INDEX devices_by_activity ON devices(last_seen);
SQL);
    }

    public function down(): void
    {
        DB::unprepared('DROP TABLE releases; ALTER TABLE sims DROP pool; ALTER TABLE tenants DROP timezone,DROP quiet_start,DROP quiet_end; DROP INDEX contacts_by_group,messages_by_period,devices_by_activity;');
    }
};
