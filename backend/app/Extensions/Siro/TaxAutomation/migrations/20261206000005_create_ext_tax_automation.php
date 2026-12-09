<?php

declare(strict_types=1);

use Siro\Core\DB\Blueprint;
use Siro\Core\Schema;

return new class {
    public function up(): void
    {
        Schema::create('ext_tax_automation_settings', function (Blueprint $t) {
            $t->string('id', 26);
            $t->string('store_id', 64);
            $t->string('channel_id', 64);
            $t->boolean('enabled')->default(false);
            $t->string('provider', 16)->default('eu_vat');
            $t->string('mode', 16)->default('sandbox');
            $t->string('account_id', 128)->default('');
            $t->string('api_key', 512)->default('');
            $t->string('api_secret', 512)->default('');
            $t->string('origin_country', 2)->default('');
            $t->boolean('oss_enabled')->default(false);
            $t->bigint('oss_threshold_minor')->default(1000000);
            $t->string('oss_currency', 3)->default('EUR');
            $t->boolean('prices_include_tax')->default(false);
            $t->datetime('created_at')->nullable();
            $t->datetime('updated_at')->nullable();
            $t->primary('id');
            $t->unique(['store_id', 'channel_id']);
        });

        Schema::create('ext_tax_automation_rates', function (Blueprint $t) {
            $t->string('id', 26);
            $t->string('store_id', 64);
            $t->string('channel_id', 64);
            $t->string('country', 2);
            $t->string('tax_class', 16)->default('standard');
            $t->integer('rate_basis_points')->default(0);
            $t->string('label', 128)->default('');
            $t->string('source_note', 255)->default('');
            $t->datetime('created_at')->nullable();
            $t->datetime('updated_at')->nullable();
            $t->primary('id');
            $t->unique(['store_id', 'channel_id', 'country', 'tax_class'], 'uq_ext_tax_rates_scope_country_class');
            $t->index(['store_id', 'channel_id', 'tax_class']);
        });

        Schema::create('ext_tax_automation_ledger', function (Blueprint $t) {
            $t->string('id', 26);
            $t->string('store_id', 64);
            $t->string('channel_id', 64);
            $t->string('destination_country', 2);
            $t->bigint('amount_minor')->default(0);
            $t->string('currency', 3)->default('EUR');
            $t->string('period', 4);
            $t->string('kind', 16)->default('sale');
            $t->datetime('created_at')->nullable();
            $t->datetime('updated_at')->nullable();
            $t->primary('id');
            $t->index(['store_id', 'channel_id', 'period', 'currency'], 'idx_ext_tax_ledger_scope_period_currency');
        });
    }

    public function down(): void
    {
        Schema::drop('ext_tax_automation_ledger');
        Schema::drop('ext_tax_automation_rates');
        Schema::drop('ext_tax_automation_settings');
    }
};
