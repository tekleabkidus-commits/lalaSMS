<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared('ALTER TABLE receipts ADD journaled_at timestamptz;
 CREATE INDEX unacknowledged ON receipts(id,attempt_id) WHERE journaled_at IS NULL;');
    }

    public function down(): void
    {
        DB::unprepared('DROP INDEX unacknowledged; ALTER TABLE receipts DROP journaled_at;');
    }
};
