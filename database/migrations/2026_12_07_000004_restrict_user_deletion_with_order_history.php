<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const TABLES = ['transactions', 'orders', 'products'];

    public function up(): void
    {
        $this->replaceUserForeignKeys(fn (Blueprint $table) => $table->foreign('user_id')->references('id')->on('users')->restrictOnDelete());
    }

    public function down(): void
    {
        $this->replaceUserForeignKeys(fn (Blueprint $table) => $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete());
    }

    private function replaceUserForeignKeys(callable $define): void
    {
        foreach (self::TABLES as $name) {
            Schema::table($name, fn (Blueprint $table) => $table->dropForeign(['user_id']));
            Schema::table($name, $define);
        }
    }
};
