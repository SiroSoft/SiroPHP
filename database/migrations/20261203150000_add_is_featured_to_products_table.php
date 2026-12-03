<?php

declare(strict_types=1);

use Siro\Core\Schema;
use Siro\Core\DB\Blueprint;

// P0-1 parity follow-up: ProductController explicitly accepts
// is_featured (store + update) and ProductResource renders it, but the
// column never existed and the model did not list it in $fillable, so
// POST /api/products with is_featured raised a fillable-discard warning
// that the HTTP runtime turns into a 500. The in-process test suite was
// false-green on this until tests/TestCase::dispatch gained the same
// warning-to-500 parity as public/index.php.
return new class {
    public function up(): void
    {
        Schema::table('products', function (Blueprint $t) {
            $t->boolean('is_featured')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $t) {
            $t->dropColumn('is_featured');
        });
    }
};
