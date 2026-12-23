<?php

use App\Support\SenfSchema;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        SenfSchema::ensure();
    }

    public function down(): void
    {
        // سهمیه پیامک ادمین شهری در صورت نیاز دستی حذف می‌شود.
    }
};
