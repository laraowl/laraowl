<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const TABLES = ['record_rollups', 'record_group_rollups', 'record_user_buckets'];

    public function up(): void
    {
        Schema::create('request_slices', function (Blueprint $table) {
            $table->foreignId('project_id')->constrained()->cascadeOnDelete();
            $table->timestamp('bucket');
            $table->string('scope', 96);
            $table->string('revision', 64)->nullable();
            $table->longText('payload')->nullable();
            $table->bigInteger('first_ms')->nullable();
            $table->bigInteger('last_ms')->nullable();
            $table->primary(['project_id', 'bucket']);
        });
        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared(<<<'SQL'
                CREATE FUNCTION owl_dirty_slice() RETURNS trigger LANGUAGE plpgsql AS $$
                BEGIN
                    IF TG_OP <> 'INSERT' AND OLD.type = 'request' THEN
                        UPDATE request_slices SET revision = NULL, payload = NULL
                        WHERE project_id = OLD.project_id AND revision IS NOT NULL
                        AND bucket = date_trunc('hour', OLD.bucket) + (extract(minute from OLD.bucket)::int / 10) * interval '10 minutes';
                    END IF;
                    IF TG_OP <> 'DELETE' AND NEW.type = 'request' THEN
                        UPDATE request_slices SET revision = NULL, payload = NULL
                        WHERE project_id = NEW.project_id AND revision IS NOT NULL
                        AND bucket = date_trunc('hour', NEW.bucket) + (extract(minute from NEW.bucket)::int / 10) * interval '10 minutes';
                    END IF;
                    RETURN NULL;
                END;
                $$
                SQL);
            foreach (self::TABLES as $table) {
                DB::statement("CREATE TRIGGER owl_dirty_slice AFTER INSERT OR UPDATE OR DELETE ON $table FOR EACH ROW EXECUTE FUNCTION owl_dirty_slice()");
            }
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            foreach (self::TABLES as $table) {
                DB::statement("DROP TRIGGER IF EXISTS owl_dirty_slice ON $table");
            }
            DB::statement('DROP FUNCTION IF EXISTS owl_dirty_slice()');
        }
        Schema::dropIfExists('request_slices');
    }
};
