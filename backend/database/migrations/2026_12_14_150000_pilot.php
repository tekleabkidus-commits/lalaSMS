<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared('ALTER TABLE messages ADD COLUMN pilot boolean NOT NULL DEFAULT false;
        ALTER TABLE attempts ADD COLUMN pilot boolean NOT NULL DEFAULT false;
        CREATE TABLE segment_results (
            id bigserial PRIMARY KEY, tenant_id bigint NOT NULL, attempt_id uuid NOT NULL,
            part int NOT NULL CHECK (part>=0), sent int, modem int, delivery int,
            touched_at timestamptz NOT NULL DEFAULT now(), UNIQUE(attempt_id,part),
            FOREIGN KEY(tenant_id,attempt_id) REFERENCES attempts(tenant_id,id)
        )');
    }

    public function down(): void
    {
        DB::unprepared('DROP TABLE segment_results; ALTER TABLE attempts DROP COLUMN pilot; ALTER TABLE messages DROP COLUMN pilot');
    }
};
