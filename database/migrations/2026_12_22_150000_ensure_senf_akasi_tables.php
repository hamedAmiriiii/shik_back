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
        // جداول صنف در صورت نیاز دستی حذف می‌شوند؛ داده‌های موجود نباید با rollback پاک شوند.
    }
};
