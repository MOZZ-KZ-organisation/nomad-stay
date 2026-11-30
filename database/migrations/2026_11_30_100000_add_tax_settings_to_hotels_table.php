<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('hotels', function (Blueprint $table) {
            // Налог на проживание: выключен, пока отель сам его не включит.
            $table->boolean('tax_enabled')->default(false);
            $table->decimal('tax_rate', 5, 2)->default(0); // проценты: 12 = 12%
        });

        // Прежняя общая ставка из BOOKING_TAX_RATE (доля) — как стартовое значение,
        // чтобы при включении налога не вводить её заново. Сам налог остаётся выключен.
        $rate = round((float) config('booking.tax_rate') * 100, 2);
        if ($rate > 0 && $rate <= 100) {
            DB::table('hotels')->update(['tax_rate' => $rate]);
        }
    }

    public function down(): void
    {
        Schema::table('hotels', function (Blueprint $table) {
            $table->dropColumn(['tax_enabled', 'tax_rate']);
        });
    }
};
