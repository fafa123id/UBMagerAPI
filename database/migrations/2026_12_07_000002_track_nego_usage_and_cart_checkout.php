<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->foreignId('nego_id')->nullable()->after('product_id')->constrained('negos')->nullOnDelete();
        });

        Schema::table('transactions', function (Blueprint $table) {
            $table->boolean('from_cart')->default(false)->after('status');
        });

        $this->setNegoStatuses(['pending', 'accepted', 'rejected', 'cancelled', 'used']);
    }

    public function down(): void
    {
        DB::table('negos')->where('status', 'used')->update(['status' => 'accepted']);
        $this->setNegoStatuses(['pending', 'accepted', 'rejected', 'cancelled']);

        Schema::table('transactions', function (Blueprint $table) {
            $table->dropColumn('from_cart');
        });

        Schema::table('orders', function (Blueprint $table) {
            $table->dropConstrainedForeignId('nego_id');
        });
    }

    private function setNegoStatuses(array $statuses): void
    {
        $list = "'" . implode("','", $statuses) . "'";

        $driver = DB::getDriverName();

        if ($driver === 'pgsql') {
            DB::statement('ALTER TABLE negos DROP CONSTRAINT IF EXISTS negos_status_check');
            DB::statement("ALTER TABLE negos ADD CONSTRAINT negos_status_check CHECK (status::text IN ({$list}))");
        } elseif (in_array($driver, ['mysql', 'mariadb'], true)) {
            DB::statement("ALTER TABLE negos MODIFY status ENUM({$list}) NOT NULL DEFAULT 'pending'");
        }
    }
};
