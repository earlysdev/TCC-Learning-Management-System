<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('quizzes')) {
            return;
        }

        Schema::table('quizzes', function (Blueprint $table): void {
            if (! Schema::hasColumn('quizzes', 'due_at')) {
                $table->timestamp('due_at')->nullable()->after('shuffle_questions')->index();
            }
            if (! Schema::hasColumn('quizzes', 'deleted_at')) {
                $table->softDeletes();
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('quizzes')) {
            return;
        }

        Schema::table('quizzes', function (Blueprint $table): void {
            if (Schema::hasColumn('quizzes', 'due_at')) {
                $table->dropIndex(['due_at']);
                $table->dropColumn('due_at');
            }
            if (Schema::hasColumn('quizzes', 'deleted_at')) {
                $table->dropSoftDeletes();
            }
        });
    }
};
