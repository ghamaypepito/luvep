<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $tableName = 'accommodation_agreement_emails';
        if (! Schema::hasTable($tableName)) {
            Schema::create($tableName, function (Blueprint $table) {
                $table->id();
                $table->foreignId('accommodation_agreement_id');
                $table->string('kind', 24);
                $table->string('status', 12)->default('queued');
                $table->timestamp('sent_at')->nullable();
                $table->timestamps();
            });
        }

        // MySQL can commit the table before a separate foreign-key statement fails.
        $hasAgreementKey = collect(Schema::getForeignKeys($tableName))->contains(fn (array $key) =>
            $key['columns'] === ['accommodation_agreement_id']
            && $key['foreign_table'] === 'accommodation_agreements'
            && $key['foreign_columns'] === ['id']
            && $key['on_delete'] === 'cascade'
        );

        if (! $hasAgreementKey) {
            Schema::table($tableName, function (Blueprint $table) {
                $table->foreign('accommodation_agreement_id', 'accom_agreement_email_fk')
                    ->references('id')->on('accommodation_agreements')->cascadeOnDelete();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('accommodation_agreement_emails');
    }
};
