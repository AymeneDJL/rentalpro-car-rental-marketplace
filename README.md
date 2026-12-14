# RentalPro: Car Rental Agencies Marketplace

A web marketplace where car rental agencies register, list their fleet and manage rentals, while clients browse and book cars. Built with **plain PHP (PDO), MySQL/MariaDB, HTML, CSS and JavaScript**, with **no frameworks**.

## Features

- **Agency onboarding:** agencies submit a multi-step registration and wait for approval (`pending`, `active` or `rejected`) by the platform admin.
- **Role-based access** with five roles:
  - `admin`: platform owner, approves or rejects agencies and manages everything.
  - `agency_admin`: manages their agency's staff, cars and clients.
  - `agent`: approves or declines rental requests and handles car returns.
  - `mechanic`: logs maintenance and repairs.
  - `client`: browses the showroom, books cars, cancels bookings and leaves reviews.
- **Full CRUD** on agencies, cars, staff and clients.
- **Rental workflow:** booking request, agent decision, ongoing rental, return.
- **Payments, maintenance log and reviews** (rating and comment per completed rental).
- **Showroom filters** by brand and price.
- **Light and dark theme**, responsive layout.
- **Security basics:** PDO prepared statements, `password_hash` / `password_verify`, session-based auth, server-side role checks on every action.
- **Database triggers:** a car's status switches automatically to `rented` when a rental starts and back to `available` when it is completed.

## Tech stack

| Layer    | Technology                        |
|----------|-----------------------------------|
| Backend  | PHP 8 (PDO), no framework         |
| Database | MySQL / MariaDB                   |
| Frontend | HTML, CSS, vanilla JavaScript     |

## Run it locally

1. Install [XAMPP](https://www.apachefriends.org/) (or any Apache + PHP + MariaDB stack) and start **Apache** and **MySQL**.
2. Copy this folder into `htdocs/` (for example `htdocs/rentalpro/`).
3. Open `http://localhost/rentalpro/` in your browser.

On first launch the app **creates the database and all tables itself and seeds demo data**, so there is no SQL import. Default connection settings (`root`, empty password, database `djelata_aymene`) are at the top of `index.php`; change them if your setup differs.

## Demo accounts

All demo accounts use the password `pass123`. The login page also has one-click buttons to fill them in.

| Role          | Email                   |
|---------------|-------------------------|
| Admin         | admin@agency.com        |
| Agency admin  | owner@mainagency.com    |
| Agent         | agent@agency.com        |
| Mechanic      | mech@agency.com         |
| Client        | alice@test.com          |

> These credentials are for local demo only. Change them (and the database settings) before any real deployment.

## Project structure

Everything lives in a single file, `index.php`, split into three parts: configuration, the `CarRentalSystem` class (database setup, controller and queries) and the HTML/CSS/JS views.

## Author

**Aymene Djelata**, telecommunications and IP networks engineering student at ENSTTIC, Oran.
[LinkedIn](https://linkedin.com/in/aymene-djelata)
