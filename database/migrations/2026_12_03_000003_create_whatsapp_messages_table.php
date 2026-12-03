<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Outbox WhatsApp: setiap pesan dicatat dulu di sini (dalam transaksi aksi),
 * lalu dikirim berurutan oleh worker antrian (SendWhatsAppMessage).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('whatsapp_messages', function (Blueprint $table) {
            $table->id();
            $table->string('channel', 10); // personal | group
            $table->string('target', 100); // nomor 62xxx atau JID grup
            $table->foreignId('recipient_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('recipient_name', 150)->nullable();
            $table->text('message');
            $table->char('content_hash', 40);
            $table->string('module', 50);
            $table->string('event', 80);
            $table->nullableMorphs('reference');
            $table->string('priority', 10)->default('high'); // high | low
            $table->string('status', 15);
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->unsignedSmallInteger('http_status')->nullable();
            $table->text('last_error')->nullable();
            $table->string('wa_message_id', 100)->nullable();
            $table->timestamp('available_at')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('sending_at')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['status', 'created_at']);
            $table->index(['target', 'content_hash', 'created_at']);
            $table->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('whatsapp_messages');
    }
};
