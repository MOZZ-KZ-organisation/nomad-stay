<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('booking_groups', function (Blueprint $table) {
            $table->id();
            $table->foreignId('hotel_id')->constrained('hotels')->cascadeOnDelete();
            // Зарегистрированный гость; null — гость введён вручную.
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            // Плательщик: одно ФИО на всю группу.
            $table->string('first_name', 100);
            $table->string('last_name', 100);
            $table->string('name')->nullable(); // например «Свадьба Ивановых»
            $table->text('comment')->nullable();
            $table->string('payment_mode', 20)->default('group'); // group | per_booking
            $table->timestamps();
        });

        Schema::table('bookings', function (Blueprint $table) {
            $table->foreignId('group_id')->nullable()->constrained('booking_groups')->nullOnDelete();
            $table->text('residents')->nullable(); // кто живёт в номере
        });

        // Платёж принадлежит либо брони, либо группе (режим общего счёта).
        Schema::table('payments', function (Blueprint $table) {
            $table->unsignedBigInteger('booking_id')->nullable()->change();
            $table->foreignId('booking_group_id')->nullable()->constrained('booking_groups')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->dropConstrainedForeignId('booking_group_id');
        });
        // booking_id остаётся nullable: платежи групп без брони уже могли быть записаны.
        Schema::table('bookings', function (Blueprint $table) {
            $table->dropConstrainedForeignId('group_id');
            $table->dropColumn('residents');
        });
        Schema::dropIfExists('booking_groups');
    }
};
