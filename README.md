# Calm Hustle Co. Backend

Laravel REST API with Sanctum authentication for the Calm Hustle Co. e-commerce app.

## Group

- Group name: Calm Hustle Co.
- Members:
  -Omictin Anthony
  -Narbay Rodjie
  -Dizon Johnex
  -Llave Joey
  -Mundo John Lorence
  -Condes Neil Cedric
  -Zabala Clark Ken
  -Gumba Cashzandra
  -Montecalvo Charm
  -Reveche Marlon Jr.
 

## Related repository

- Frontend: https://github.com/kokekoks/calm-hustle-frontend

## Features

- Register, login and logout with Sanctum bearer tokens
- Role-based access: customer and admin (AdminMiddleware)
- Categories (brands) and products with image gallery (up to 5 images)
- Orders with stock check, cancel with stock restore, and admin status updates
- Product reviews and rating summaries (only for customers who ordered the product)
- Profile update and password change

## Requirements

- PHP 8.2 or newer
- Composer
- MySQL

## Setup

```
composer install
cp .env.example .env
php artisan key:generate
```

Create a MySQL database named ecommerce_db, then set the database values in .env:

```
DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=ecommerce_db
DB_USERNAME=root
DB_PASSWORD=
```

Run the migrations, link the storage folder and seed the admin account:

```
php artisan migrate
php artisan storage:link
php artisan db:seed --class=AdminSeeder
php artisan serve
```

The API runs at http://127.0.0.1:8000/api.

## Admin account

- Email: admin@example.com
- Password: ChangeMe123!

## Endpoints

Public:

- POST /api/register
- POST /api/login
- GET /api/categories
- GET /api/categories/{id}
- GET /api/products
- GET /api/products/{id}
- GET /api/ratings
- GET /api/products/{id}/reviews

Authenticated (Bearer token):

- POST /api/logout
- GET, PUT /api/profile
- PUT /api/profile/password
- GET, POST /api/orders
- PATCH /api/orders/{id}/cancel
- POST /api/products/{id}/reviews
- DELETE /api/reviews/{id}

Admin only:

- POST /api/categories
- POST /api/products
- PUT, PATCH, DELETE /api/products/{id}
- PATCH /api/orders/{id}/status
- GET, POST, PUT, DELETE /api/users
