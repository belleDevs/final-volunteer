# VolunteerHub - JCI Surigao Wensie Volunteer Management System

VolunteerHub is a web-based platform tailored for **JCI Surigao Wensie** to manage community volunteers, organize events, dispatch skills-matched tasks, track engagement metrics, and facilitate organization-volunteer coordination.

---

## 🛠️ System Requirements

Before running the application on a new machine, ensure you have installed:

- **PHP**: `^8.2` or higher (with `pdo`, `pdo_sqlite` or `pdo_mysql`, `mbstring`, `openssl`, `curl` extensions enabled)
- **Composer**: `v2.x`
- **Node.js**: `v18.x` or `v20.x` (LTS recommended) & **npm**
- **Git**
- *(Optional)* **SQLite** or **MySQL / MariaDB** database server

---

## 🚀 Quick Setup & Installation Guide

Follow these step-by-step instructions to clone, set up, and run the project locally on Windows, macOS, or Linux.

### 1. Clone the Repository

Open your terminal or command prompt and run:

```bash
git clone https://github.com/leanDevs/VolunteerHub.git
cd VolunteerHub
```

### 2. Install PHP Dependencies

```bash
composer install
```

### 3. Install Node.js Dependencies

```bash
npm install
```

### 4. Environment Configuration

Copy the example environment file to create your local `.env` configuration file:

**On Windows (Command Prompt / PowerShell):**
```powershell
copy .env.example .env
```

**On macOS / Linux / Git Bash:**
```bash
cp .env.example .env
```

### 5. Setup Database

By default, the application is configured to use **SQLite** for zero-config local development.

1. **Create the SQLite database file:**
   - **Windows PowerShell:** `New-Item -ItemType File -Path database/database.sqlite -Force`
   - **Windows Command Prompt:** `type NUL > database\database.sqlite`
   - **Linux / macOS / Git Bash:** `touch database/database.sqlite`

2. *(Alternative - MySQL)*: If you prefer using MySQL, open `.env` and configure your database parameters:
   ```env
   DB_CONNECTION=mysql
   DB_HOST=127.0.0.1
   DB_PORT=3306
   DB_DATABASE=volunteerhub
   DB_USERNAME=root
   DB_PASSWORD=
   ```

### 6. Generate Application Key

```bash
php artisan key:generate
```

### 7. Create Storage Link

Create a symbolic link from `public/storage` to `storage/app/public` for file and avatar uploads:

```bash
php artisan storage:link
```

### 8. Run Migrations & Seed Database

Run additive database migrations and populate initial demo data (skills, events, users, and tasks):

```bash
php artisan migrate --seed
```

For an existing database, use `php artisan migrate` to apply schema changes without deleting records. Do not use `migrate:fresh` on a database with data you need to keep.

### SMS notifications

Volunteer SMS consent is off by default. SMS is restricted to recruitment, activity call-outs, urgent event cancellations/schedule changes, time-sensitive task assignments, and important volunteer announcements. The IPROG SMS integration is selected with `SMS_PROVIDER=iprog`; keep the account token server-side in `IPROG_SMS_API_TOKEN` (for example, as a Railway variable). If the provider or token is not configured, no SMS is sent.

To configure IPROG SMS:

1. Register at [iprogsms.com/register](https://www.iprogsms.com/register), complete any required account verification and SMS template approval, then copy the token from [iprogsms.com/account/token](https://www.iprogsms.com/account/token).
2. Set Railway variables `SMS_PROVIDER=iprog` and `IPROG_SMS_API_TOKEN=<your account token>`. Do not commit the token or put it in a frontend setting.
3. After reviewing and approving the additive SMS status-tracking migration, run `php artisan migrate` on the deployment and ensure Laravel's scheduler is running (`php artisan schedule:run` every minute). The scheduler checks IPROG status every five minutes.
4. Configure `QUEUE_CONNECTION=database` and run a persistent Railway worker with `php artisan queue:work database --queue=sms --tries=1 --timeout=25`. SMS requests are queued so provider calls do not hold the organization web request open; the UI reports queued or provider-accepted status, never confirmed delivery until IPROG reports `delivered`.
5. A volunteer must have a valid Philippine mobile number and explicitly enable SMS. Select opted-in volunteers in Organization → Notifications and use only an approved SMS purpose.

IPROG accepts messages into its processing queue; that response is not proof of delivery. The app records the raw API/status responses and only counts a message as delivered if the status endpoint explicitly returns `delivered`. A provider `completed` status remains unconfirmed. Failed or ambiguous send outcomes are not automatically retried; use the recorded status before attempting another send.

The integration follows IPROG's [API documentation](https://www.iprogsms.com/api/v1/documentation) and [authentication guidance](https://www.iprogsms.com/auth.md). Gmail API email and in-app notices remain separate channels.

---

## 💻 Running the Application

To run the application locally, start both the PHP backend server and Vite frontend asset builder.

### Running in Two Terminal Windows

**Terminal 1 (Laravel Dev Server):**
```bash
php artisan serve
```
> Server will start at `http://127.0.0.1:8000`

**Terminal 2 (Vite Hot Reload):**
```bash
npm run dev
```

Now open your browser and navigate to `http://127.0.0.1:8000`.

### Railway uploaded-file storage

Railway's container filesystem is temporary. To keep profile photos, event photos, officer photos, and completion evidence between deployments:

1. In the Railway service, add a Volume mounted at `/app/storage/app/public`.
2. Deploy the application. The startup command recreates Laravel's `public/storage` link to that mounted directory.
3. If previously uploaded files are missing, restore them from a backup or upload them again; the volume cannot recover files already removed from a previous container.

The public filesystem disk uses Railway's `RAILWAY_VOLUME_MOUNT_PATH` when available. `PUBLIC_STORAGE_PATH` can override it for a different mount location.

---

## 🔑 Default Test User Credentials

After seeding a new/demo database with `php artisan migrate --seed`, you can log in using any of the seeded accounts (Password for all test accounts is `password`):

| Role | Email | Password | Description |
| :--- | :--- | :--- | :--- |
| **System Admin** | `admin@volunteerhub.ph` | `password` | Full system administration and verification |
| **Organization** | `org@volunteerhub.ph` | `password` | JCI Surigao Wensie event & task management |
| **Volunteer** | `juan@volunteerhub.ph` | `password` | Volunteer user profile & task response |

---

## 🛠️ Common Useful Commands

- **Clear Cache:** `php artisan cache:clear && php artisan config:clear && php artisan route:clear`
- **Production Build:** `npm run build`

---

## 📄 License

This project is maintained for JCI Surigao Wensie.
