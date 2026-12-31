<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Settings of the whole platform, and which contact groups every text belonged to when it was sent. */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
CREATE TABLE settings (key text PRIMARY KEY, value text NOT NULL);
CREATE TABLE send_groups (
 send_id bigint NOT NULL REFERENCES sends ON DELETE CASCADE, group_id bigint NOT NULL REFERENCES groups ON DELETE CASCADE, PRIMARY KEY(group_id,send_id)
);
ALTER TABLE texts ADD groups bigint[];
CREATE INDEX sends_by_time ON sends(tenant_id,created_at);
SQL);
    }

    public function down(): void
    {
        DB::unprepared('DROP INDEX sends_by_time; ALTER TABLE texts DROP groups; DROP TABLE send_groups,settings');
    }
};
