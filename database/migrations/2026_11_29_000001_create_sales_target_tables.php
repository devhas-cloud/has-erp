<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Sales Target: satu rencana (plan) per tahun, dibuat & diubah oleh user yang
 * punya akses modul (form biasa, tanpa status/approval). Baris target per
 * metrik, per kuartal:
 *  - visit                : jumlah visit per salesperson     (subject_type user)
 *  - division_achievement : nilai achievement per divisi     (subject_type division, dipilih user)
 *  - sales_achievement    : nilai achievement per salesperson divisi Sales (subject_type user)
 * total = q1 + q2 + q3 + q4.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sales_target_plans', function (Blueprint $table) {
            $table->id();
            $table->unsignedSmallInteger('year')->unique();
            $table->string('note', 500)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('sales_target_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('sales_target_plan_id')->constrained('sales_target_plans')->cascadeOnDelete();
            $table->string('metric', 30);
            $table->string('subject_type', 10);
            $table->unsignedBigInteger('subject_id');
            $table->decimal('q1', 18, 2)->default(0);
            $table->decimal('q2', 18, 2)->default(0);
            $table->decimal('q3', 18, 2)->default(0);
            $table->decimal('q4', 18, 2)->default(0);
            $table->decimal('total', 18, 2)->default(0);
            $table->string('note', 255)->nullable();
            $table->timestamps();

            $table->unique(['sales_target_plan_id', 'metric', 'subject_id'], 'sales_target_lines_subject_unique');
            $table->index(['metric', 'subject_type', 'subject_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sales_target_lines');
        Schema::dropIfExists('sales_target_plans');
    }
};
