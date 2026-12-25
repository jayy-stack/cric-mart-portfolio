# Cric-Mart – Cricket Equipment E-Commerce Website

A PHP and MySQL-based e-commerce web application developed as a portfolio project to demonstrate web development and database management skills.

## Project Overview

Cric-Mart is an online cricket equipment shopping platform where users can browse cricket products, manage their shopping experience, and place orders.

## Technologies Used

- PHP
- MySQL
- HTML
- CSS
- JavaScript
- Git and GitHub

## Features

- Cricket equipment product catalogue
- User registration and login
- Shopping cart
- Order placement and management
- Admin dashboard
- Product management
- Order status updates
- Razorpay test-mode integration

## Database

MySQL database for managing products, users, orders, and related application information.

## Project Purpose

Built to gain practical experience in PHP development, SQL database management, and e-commerce application development.

## Important Note

This is a demonstration project. No real customer payments are processed.

## Source Code

[View the GitHub Repository](https://github.com/jayy-stack/cric-mart-portfolio)

## Website Screenshots

### Homepage
![Cric-Mart Homepage](screenshots/Homepage.png)

### Products
![Cric-Mart Products](screenshots/products.png)

### Shopping Cart
![Cric-Mart Cart](screenshots/Cart.png)


## Installation and Setup

1. Clone this repository:
   ```bash
   git clone https://github.com/jayy-stack/cric-mart-portfolio.git
   ```

2. Set up a PHP and MySQL environment.

3. Create a MySQL database.

4. Import `database.sql` into your database.

5. Configure your local database connection in `config.php`.

6. Configure Razorpay credentials in `razorpay.local.php` if testing payment functionality.

7. Start the PHP application using your local server.

**Note:** Configuration files containing database credentials and API keys are not included in this public repository. Create them locally before running the application.


## Project Structure

```text
cric-mart-portfolio/
│
├── assets/
│   ├── products/
│   │   ├── batting-gloves.webp
│   │   ├── batting-pads.webp
│   │   ├── cricket-bat.webp
│   │   ├── cricket-helmet.webp
│   │   ├── kit-bag.webp
│   │   └── leather-ball.webp
│   │
│   └── style.css
│
├── screenshots/
│   ├── Homepage.png
│   ├── products.png
│   └── Cart.png
│
├── database.sql
├── index.php
├── README.md
└── .gitignore
```
