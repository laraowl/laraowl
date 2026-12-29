<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('request_days', function (Blueprint $table) {
            $table->foreignId('project_id')->constrained()->cascadeOnDelete();
            $table->date('day');
            $table->string('scope', 96);
            $table->string('revision', 64)->nullable();
            $table->longText('payload')->nullable();
            $table->primary(['project_id', 'day']);
        });

        if (DB::getDriverName() === 'pgsql') {
            // Catch retention and administrative deletes as well as normal writes.
            DB::unprepared(<<<'SQL'
                CREATE FUNCTION owl_dirty_request_day() RETURNS trigger LANGUAGE plpgsql AS $$
                BEGIN
                    IF TG_OP = 'DELETE' THEN
                        IF OLD.type = 'request' THEN
                            UPDATE request_days SET revision = NULL, payload = NULL
                            WHERE project_id = OLD.project_id AND day = OLD.bucket::date AND revision IS NOT NULL;
                        END IF;
                    ELSIF NEW.type = 'request' THEN
                        UPDATE request_days SET revision = NULL, payload = NULL
                        WHERE project_id = NEW.project_id AND day = NEW.bucket::date AND revision IS NOT NULL;
                    END IF;
                    RETURN NULL;
                END;
                $$
                SQL);
            foreach (['record_rollups', 'record_group_rollups', 'record_user_buckets'] as $table) {
                DB::statement("CREATE TRIGGER owl_dirty_day AFTER INSERT OR UPDATE OR DELETE ON $table
                    FOR EACH ROW EXECUTE FUNCTION owl_dirty_request_day()");
            }
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            foreach (['record_rollups', 'record_group_rollups', 'record_user_buckets'] as $table) {
                DB::statement("DROP TRIGGER IF EXISTS owl_dirty_day ON $table");
            }
            DB::statement('DROP FUNCTION IF EXISTS owl_dirty_request_day()');
        }
        Schema::dropIfExists('request_days');
    }
};
