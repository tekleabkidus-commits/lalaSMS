<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared("CREATE TABLE replies(
            id bigserial PRIMARY KEY, tenant_id bigint NOT NULL, attempt_id uuid NOT NULL,
            external_id uuid NOT NULL, body text NOT NULL, status text NOT NULL DEFAULT 'open',
            created_at timestamptz DEFAULT now(), UNIQUE(attempt_id,external_id),
            FOREIGN KEY(tenant_id,attempt_id) REFERENCES attempts(tenant_id,id)
        )");
    }

    public function down(): void
    {
        DB::statement('DROP TABLE replies');
    }
};
