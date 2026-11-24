# HelpDesk — Ticket Management System

A PHP and MySQL web application for managing support tickets, user requests, and administrative workflows.

> **Project status:** Portfolio documentation. This repository contains application code, but a clean installation and security audit have not been independently verified.

## Overview

HelpDesk is designed to organize support requests through separate views for end users and administrative/support staff. The codebase includes ticket creation, ticket management, task workflows, reporting, and service-level agreement (SLA) evaluation.

## Features visible in the codebase

- User sign-in and role-aware redirects to user or administrative views.
- Ticket creation, editing, status management, and history tracking.
- Task-related endpoints and a Kanban-oriented workflow.
- Reporting interfaces and CSV/PDF export scripts.
- SLA evaluation script for response and resolution targets.
- Optional email configuration.

Feature presence in the source code does not imply that every workflow has been tested in a production deployment.

## Technology stack

| Area | Technologies |
| --- | --- |
| Backend | PHP |
| Database | MySQL, PDO |
| Dependencies | Composer |
| Email | PHPMailer |
| PDF generation | mPDF |
| Configuration | PHP dotenv |
| Input sanitization | HTMLPurifier |

## Architecture overview

The diagram below is a **simplified code-level view** based on the PHP entry point, role-specific screens, database connection, and scheduled SLA script. It is not a verified deployment topology.

```mermaid
flowchart TD
    A[Browser] --> B[PHP application entry point]
    B --> C{Authenticated session and role}
    C -->|Customer| D[My Tickets pages]
    C -->|Support or admin| E[Administration dashboard]
    D --> F[Shared PHP application and PDO]
    E --> F
    F --> G[(MySQL database)]
    H[SLA evaluation CLI script] --> G
    I[Reporting and export scripts] --> F
```

**Source references:** [`index.php`](index.php), [`conexion.php`](conexion.php), [`panel_admin.php`](panel_admin.php), [`cron_evaluar_sla.php`](cron_evaluar_sla.php). This is a conceptual diagram of the code paths; no external infrastructure is implied.

## Local setup (development)

**Prerequisites:** A local PHP web environment with MySQL, Composer, and the PHP extensions required by the dependencies in `composer.json`.

1. Clone the repository into your local web server's document root (for example, `htdocs/helpdesk` in XAMPP).
2. Run `composer install` to install the dependencies declared in `composer.json`.
3. Create a local configuration file from `.env.example` and set your MySQL connection details and `BASE_URL`.
4. Review `database.sql` and any scripts under `sql/` before importing them into a **new, disposable development database**. Confirm the correct migration order for your revision.
5. Start Apache and MySQL, then navigate to the configured application URL.

**Important:** The repository has not been independently installed or tested as part of this documentation update. Database initialization, migration order, and first-user creation should be verified locally before treating these steps as a complete setup guide.

## Project structure

```text
admin/                  Administrative application pages
assets/                 Frontend resources
helpers/                Supporting PHP helpers
includes/               Shared configuration and application code
sql/                    Additional database scripts
storage/                Storage-related paths
crear_ticket.php        Ticket creation
mis_tickets.php         End-user ticket view
panel_admin.php         Admin dashboard
reportes.php            Reports
cron_evaluar_sla.php    SLA evaluation job
composer.json           PHP dependencies
.env.example            Example configuration (no real secrets)
```

## SLA automation

The file `cron_evaluar_sla.php` contains a script for evaluating ticket response and resolution SLA deadlines. Its source comments describe a five-minute scheduling interval:

```bash
php cron_evaluar_sla.php
```

Use the command only after verifying the database schema and configuration in your local environment.

## Security and portfolio notes

- Never commit your populated `.env`, real database dumps, user data, credentials, or uploads containing personal information.
- Review tracked files under `logs/`, `uploads/`, `storage/`, and `vendor/` before sharing this repository as a portfolio piece.
- Check the current `.gitignore` for accidental or malformed entries and confirm that sensitive files are excluded from future commits.
- This project should **not** be deployed publicly without a dedicated security review.

## Future improvements

- Verified installation and migration documentation
- Screenshots with synthetic example data
- Automated tests and CI checks
- Deployment guide with a documented security baseline

---

**Author:** [Rubén Casares](https://github.com/RubenCasaresR)
