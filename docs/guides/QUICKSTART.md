---
title: Quick Start
description: Build and ship a SiroPHP API in five minutes
sidebar_position: 11
sidebar_label: Quick Start
---

# SiroPHP Quick Start Guide

**Build a production-ready API in 5 minutes**

---

## 🚀 Installation (30 seconds)

### Option 1: Create New Project (Recommended)

**Windows:**
```powershell
iwr https://sirophp.com/downloads/install.ps1 -UseBasicParsing | iex
```

**Linux/macOS:**
```bash
curl -sS https://sirophp.com/downloads/install.sh | bash
```

Visit: http://localhost:8080

### Option 2: Add to Existing Project

```bash
composer require sirosoft/core
```
> **New in v0.35.0**: Packages auto-register CLI commands and service providers.
> Just `composer require vendor/package` — no manual configuration needed.

---

## 🧩 Package Ecosystem

SiroPHP **v0.35.0+** auto-discovers CLI commands and service providers from any installed Composer package.

### How Package Registration Works

When you run `composer require vendor/package`, if that package has an `extra.siro` section in its `composer.json`:

**Commands** — automatically appear in `php siro list`:
```json
{
    "extra": {
        "siro": {
            "commands": {
                "my:command": {
                    "handler": "Vendor\\Package\\MyCommand",
                    "desc": "Description"
                }
            }
        }
    }
}
```

**Service providers** — automatically registered at boot time:
```json
{
    "extra": {
        "siro": {
            "providers": [
                "Vendor\\Package\\ServiceProvider"
            ]
        }
    }
}
```

### Example: Install a Package, Use Instantly

```bash
composer require vendor/siro-package
php siro list               # New commands appear immediately
php siro my:command          # Run package command
```

No files to edit, no cache to clear. Just `composer require` and go.

---

## 📋 5-Minute Tutorial

### Step 1: Setup Database (1 minute)

```bash
# Edit .env file
DB_CONNECTION=sqlite
# or
DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_DATABASE=myapp
DB_USERNAME=root
DB_PASSWORD=secret

# Run migrations
php siro migrate
```

### Step 2: Generate Authentication (1 minute)

```bash
php siro make:auth
php siro migrate
```

**Generated endpoints:**
- `POST /api/auth/register` - User registration
- `POST /api/auth/login` - Login and get JWT tokens
- `POST /api/auth/refresh` - Refresh access token
- `POST /api/auth/logout` - Logout
- `GET /api/auth/me` - Get current user profile

> If auth is already installed (a `siro new` project ships it),
> `make:auth` prints `Auth already exists, skipped.` and exits 0 —
> it never prompts and never overwrites anything.

### Step 3: Create Your First Resource (1 minute)

> The template already ships a `products` resource (model, controller
> and auth-protected routes) — you do not need to generate it, and
> `make:crud` refuses to shadow a resource that already has routes.
> Generate a resource of your own instead:

```bash
php siro make:crud widgets
php siro migrate
```

**Generated files:**
- ✅ `app/Models/Widget.php` - Model with fillable fields
- ✅ `database/migrations/*_create_widgets_table.php` - Migration
- ✅ `app/Controllers/WidgetController.php` - Full CRUD controller
- ✅ `app/Resources/WidgetResource.php` - Resource transformer
- ✅ Routes auto-injected in `routes/api.php`
- ✅ `tests/feature/WidgetsTest.php` - Integration tests (run them with
  `vendor/bin/phpunit --testsuite=Feature --filter=WidgetsTest`)
- ✅ `phpunit.xml` - Generated when the project has none, so
  `vendor/bin/phpunit --testsuite=Feature`, `php siro test` and
  `composer test` work out of the box

**Routes are protected by default.** Generated routes carry
`['auth', 'throttle:60,1']` (plus `JsonMiddleware` on mutations) —
the same middleware as the template's `products` resource — so every
call needs a Bearer token (Step 4). The generated test logs in by
itself before calling the API. Options:

```bash
php siro make:crud gadgets --with-rbac  # mutations need the admin role (auth:admin);
                                        # reads stay open to any logged-in user.
                                        # The users table has a `role` column and the
                                        # first registered user is an admin; promote
                                        # another with: UPDATE users SET role='admin' ...
php siro make:crud gadgets --public     # fully public routes (no auth, no throttle);
                                        # prints a warning — only for public data
```

### Step 4: Test Your API (1 minute)

```bash
# Register a user
php siro api:test POST /api/auth/register \
  name="John Doe" \
  email="john@example.com" \
  password="secret123" \
  password_confirmation="secret123"

# Login and save token
php siro api:test POST /api/auth/login \
  email="john@example.com" \
  password="secret123" \
  --as=user

# Create a widget (auto uses saved token)
php siro api:test POST /api/widgets \
  name="Laptop" \
  --as=user

# List widgets
php siro api:test GET /api/widgets --as=user
```

### Step 5: Generate API Documentation (1 minute)

```bash
php siro make:openapi --with-swagger
```

Visit Swagger UI: http://localhost:8080/docs.html

**Done!** You now have a production-ready API with:
- ✅ JWT authentication
- ✅ Full CRUD for your widgets resource (plus the shipped `products` resource)
- ✅ API documentation
- ✅ Tests
- ✅ Validation
- ✅ Error handling

---

## 🎯 Next Steps

### Add Relationships

```php
// app/Models/Product.php
public function category(): BelongsTo
{
    return $this->belongsTo(Category::class);
}

public function reviews(): HasMany
{
    return $this->hasMany(Review::class);
}

// Usage with eager loading
$products = Product::with('category', 'reviews')->paginate(20);
```

### Add Custom Validation

```php
// app/Controllers/ProductController.php
public function store(Request $request)
{
    $validated = $request->validate([
        'name' => 'required|string|max:255',
        'price' => 'required|numeric|min:0',
        'category_id' => 'required|exists:categories,id',
        'sku' => 'required|unique:products,sku',
    ]);
    
    $product = Product::create($validated);
    
    return Response::created(new ProductResource($product));
}
```

### Add Middleware

```php
// routes/api.php
Route::post('/products', [ProductController::class, 'store'])
    ->middleware(['auth:user,admin'])  // Require authentication
    ->throttle(10, 1);  // Rate limit: 10 requests per minute
```

### Queue Heavy Operations

```php
// Instead of sending email synchronously
Mail::to($user)->subject('Order Created')->html($html)->queue();

// Process queue
php siro queue:work
```

---

### Development

```bash
php siro serve              # Start dev server
php siro live               # Dev server with auto-reload
php siro route:list         # List all routes
php siro test               # Run all tests
```

### Code Generation

```bash
php siro make:model User
php siro make:controller UserController
php siro make:migration create_users_table
php siro make:resource UserResource
php siro make:test UserApi
php siro make:factory User
php siro make:job SendEmail
php siro make:mail WelcomeMail
php siro make:event UserCreated
```

### Database

```bash
php siro migrate            # Run migrations
php siro migrate:rollback   # Rollback last migration
php siro db:seed            # Run seeders
php siro db:show users      # Inspect table
```

### Debugging

```bash
php siro log:trace <id>     # View trace details
php siro log:replay <id>    # Replay request
php siro slow               # Show slow requests
php siro api:test GET /api/users  # Test endpoint
```

### Performance

```bash
php siro benchmark          # Run benchmarks
php siro config:cache       # Cache configuration
php siro optimize           # Optimize for production
php siro env:check          # Validate environment
```

### Deployment

```bash
php siro deploy             # Deploy application
php siro down               # Enable maintenance mode
php siro up                 # Disable maintenance mode
php siro storage:link       # Create storage symlink
```

---

## 🔍 Common Tasks

### Add File Upload

```php
// Controller
$file = $request->file('avatar');
$path = $file->store('avatars');

return Response::json([
    'url' => Storage::url($path),
]);
```

### Add Pagination

```php
// Controller
$products = Product::paginate(20, $page);

return Response::json([
    'data' => ProductResource::collection($products['data']),
    'meta' => $products['meta'],
]);
```

### Add Search/Filter

```php
// Controller
$query = Product::query();

if ($request->has('category_id')) {
    $query->where('category_id', $request->int('category_id'));
}

if ($request->has('search')) {
    $query->where('name', 'LIKE', '%' . $request->string('search') . '%');
}

$products = $query->paginate(20);
```

### Add Soft Deletes

```php
// Model
use Siro\Core\DB\SoftDeletes;

class Product extends Model
{
    use SoftDeletes;
}

// Controller
Product::withTrashed()->get();  // Include deleted
Product::onlyTrashed()->get();  // Only deleted
$product->restore();             // Restore deleted
```

---

## 🛠️ Troubleshooting

### Problem: "Class not found"

**Solution:**
```bash
composer dump-autoload
```

### Problem: "Migration failed"

**Solution:**
```bash
php siro migrate:rollback
# Fix migration file
php siro migrate
```

### Problem: "Token expired"

**Solution:**
```bash
# Refresh token
php siro api:test POST /api/auth/refresh --as=user
```

### Problem: "Route not found"

**Solution:**
```bash
# Check routes
php siro route:list

# Clear cache
rm storage/cache/routes.php
```

---

## 📖 Learn More

- **[Queue Guide](QUEUE.md)** - Background jobs with DB & Redis drivers
- **[Mercure/WebSocket Guide](MERCURE.md)** - Real-time Server-Sent Events
- **[Architecture Guide](../ARCHITECTURE.md)** - Understand design decisions
- **[Security Guide](../SECURITY.md)** - Security best practices
- **[Performance Guide](../PERFORMANCE.md)** - Optimization tips
- **[API Reference](../api/)** - Detailed API documentation
- **[Examples](../examples/)** - Real-world code samples

---

## 💡 Pro Tips

1. **Use `make:crud` for rapid development** - Generates full CRUD in 2 seconds
2. **Enable config caching in production** - `php siro config:cache`
3. **Use eager loading to prevent N+1 queries** - `Model::with('relation')`
4. **Queue heavy operations** - Don't block HTTP requests
5. **Monitor slow requests** - `php siro slow`
6. **Write tests early** - `php siro make:test ProductApi`
7. **Generate API docs automatically** - `php siro make:openapi`
8. **Use trace IDs for debugging** - Every response includes `X-Siro-Trace-Id`

---

**Happy coding! 🚀**

For questions, visit: https://github.com/SiroSoft/SiroPHP/discussions
