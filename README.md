# Mini Product Search

A monolithic Laravel and Vue.js implementation for the technical test.

## Features

- Search products in real time.
- Display product cards with image/initials, name, price, category, brand, and availability.
- Open a product detail view by clicking a card.
- Fetch products through a Laravel backend proxy from the EURAS feed.
- Show sample fallback products when the external feed is unavailable.

## Data Source

The application is configured to fetch:

```text
https://shop.euras.com/admin/Dok/feed-doku-eng.php
```

If that endpoint times out or cannot be reached, Laravel returns sample products so the UI remains testable.

## Setup

```bash
composer install
npm install
cp .env.example .env
php artisan key:generate
npm run build
php artisan serve
```

Open:

```text
http://127.0.0.1:8000
```

For development with hot reload, run these in separate terminals:

```bash
php artisan serve
npm run dev
```

Then open the Laravel URL, usually `http://127.0.0.1:8000`.

## Tests

```bash
php artisan test
./vendor/bin/pint --test
npm audit
```
