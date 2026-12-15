# BrgyHoops — Alangalang Leyte Basketball Tournaments

*Where Communities Compete, Teams Unite.*

BrgyHoops is a web-based tournament management system for basketball tournaments
in Alangalang, Leyte, including inter-barangay, inter-zone and inter-town events.
It covers tournament setup, team registration, player rosters, entry-fee payments,
brackets, schedules, results, standings and announcements.

Built with Laravel 12 (PHP 8.2+) and MariaDB/MySQL.

---

## Contents

1. [Features](#features)
2. [Roles](#roles)
3. [Local development (Windows + XAMPP)](#local-development-windows--xampp)
4. [Running the tests](#running-the-tests)
5. [Deploying to an Azure VM](#deploying-to-an-azure-vm)
6. [Updating the server](#updating-the-server)
7. [Backups](#backups)
8. [Post-deployment checklist](#post-deployment-checklist)
9. [Troubleshooting](#troubleshooting)

---

## Features

- **Tournaments:** type, format (single round robin, single elimination, combination
  with groups and qualifiers), finals format (single game or best-of-3), age
  category and range, entry fee, prize pool, rules, and a primary venue chosen from
  the barangays of Alangalang.
- **Manager applications:** a manager creates a team, applies to an open
  tournament and waits for admin approval. A rejected manager may fix the issue
  and apply again; earlier applications are kept as history.
- **Rosters:** players request to join teams (5–12 players per team). Age
  eligibility is checked on the tournament start date.
- **Payments:** managers upload an image proof of payment (JPG, PNG or WebP, up to
  5 MB). Admins preview and verify it before approving the team. Proofs are stored
  privately and are never publicly accessible.
- **Player review:** admins can reject individual players with a reason and set a
  replacement deadline (Philippine time).
- **Brackets:** randomized, saved brackets with byes, automatic advancement from
  game results, and a reveal animation.
- **Schedules, results and standings**, plus a public tournament page.
- **Announcements:** admins publish updates for everyone or for one tournament.

## Roles

| Role | How the account is created | Main pages |
|---|---|---|
| Administrator | Command line only (see [Create an admin](#5-create-an-administrator-if-needed)) | Tournaments, team and manager applications, schedule, standings, brackets, announcements |
| Team manager | Self-registration | Open tournaments, teams, player requests, payments |
| Player | Self-registration (birthdate required) | My team, schedule, profile |
| Public visitor | No account | Tournament pages, brackets, announcements |

Users who forget their password reset it themselves: **Forgot password?** on the login
page emails a reset link that expires after 60 minutes. The page never says whether
an email address has an account.

---

## Local development (Windows + XAMPP)

Requirements: XAMPP with PHP 8.2+ and MariaDB, Composer, Git.

```powershell
git clone https://github.com/RalphJerardBalbuena/brgyhoops.git lmssite
cd lmssite
composer install
copy .env.example .env
php artisan key:generate
```

Edit `.env` for MariaDB:

```
APP_NAME=BrgyHoops
DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=lmssite
DB_USERNAME=root
DB_PASSWORD=
```

Create the `lmssite` database in phpMyAdmin, then:

```powershell
php artisan migrate
php artisan serve
```

Open http://127.0.0.1:8000. No `npm` build is needed: CSS and JavaScript are
plain files in `public/css` and `public/js`.

Optional `.env` settings:

| Setting | Purpose |
|---|---|
| `GOOGLE_MAPS_EMBED_API_KEY` | Embedded venue maps. Without it, pages show the address and a directions link. |
| `MAIL_*`, `RESEND_API_KEY` | Email notifications and password-reset links. Production uses Gmail SMTP (see step 4); `MAIL_MAILER=log` writes emails to `storage/logs/laravel.log` instead of sending them (only visible when `LOG_LEVEL=debug`). Mail failures are logged and never break an action. |
| `ROSTER_MIN_PLAYERS` / `ROSTER_MAX_PLAYERS` | Roster limits (default 5 and 12). |

## Running the tests

```powershell
php artisan test
```

Tests use an **in-memory SQLite** database (configured in `phpunit.xml`), so they
never touch your MariaDB data. Do not change `phpunit.xml` to point at MariaDB.

---

## Deploying to an Azure VM

This setup runs the app, nginx and MariaDB on one Ubuntu VM.

> **Cost note:** an Azure free account includes credit for the first 30 days and
> some services free for 12 months (including a small B1s Linux VM). Check the
> current terms on Azure's free-account page, and create a budget alert in
> **Cost Management → Budgets** before you start.

### 1. Create the VM

In the Azure Portal, go to **Virtual machines → Create**:

| Setting | Value |
|---|---|
| Region | East Asia (Hong Kong) |
| Image | Ubuntu Server 24.04 LTS |
| Size | B1s (free tier; add swap in step 2). B2s is faster but uses credit. |
| Authentication | SSH public key (keep the `.pem` file safe) |
| Inbound ports | 22, 80, 443 |

After it is created:

- **Networking:** restrict port 22 to your own IP address.
- **Public IP address → Configuration:** set the assignment to **Static** and add
  a DNS name label, for example `brgyhoops`. Your site address becomes
  `brgyhoops.eastasia.cloudapp.azure.com`.

Connect:

```bash
ssh -i brgyhoops.pem azureuser@brgyhoops.eastasia.cloudapp.azure.com
```

In the commands below, replace `brgyhoops.eastasia.cloudapp.azure.com` with
your own address.

### 2. Install server software

```bash
sudo apt update && sudo apt upgrade -y
sudo timedatectl set-timezone UTC   # the app stores UTC and displays Philippine time itself

# 2 GB swap (needed on B1s, which has 1 GB of RAM)
sudo fallocate -l 2G /swapfile && sudo chmod 600 /swapfile
sudo mkswap /swapfile && sudo swapon /swapfile
echo '/swapfile none swap sw 0 0' | sudo tee -a /etc/fstab

# PHP 8.2, nginx, MariaDB, HTTPS tools
sudo add-apt-repository ppa:ondrej/php -y && sudo apt update
sudo apt install -y nginx mariadb-server git unzip certbot python3-certbot-nginx \
  php8.2-fpm php8.2-cli php8.2-mysql php8.2-mbstring php8.2-xml php8.2-curl \
  php8.2-zip php8.2-bcmath php8.2-intl php8.2-common

php -m | grep -i fileinfo   # must print "fileinfo" (payment uploads need it)

# Composer
curl -sS https://getcomposer.org/installer | php
sudo mv composer.phar /usr/local/bin/composer
```

Allow 5 MB payment uploads (PHP's default limit is too small):

```bash
sudo sed -i 's/^upload_max_filesize.*/upload_max_filesize = 10M/; s/^post_max_size.*/post_max_size = 12M/' /etc/php/8.2/fpm/php.ini
sudo systemctl restart php8.2-fpm
```

### 3. Set up the database

```bash
sudo mysql_secure_installation
sudo mysql -e "CREATE DATABASE lmssite CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
  CREATE USER 'brgyhoops'@'localhost' IDENTIFIED BY 'CHOOSE-A-LONG-PASSWORD';
  GRANT ALL PRIVILEGES ON lmssite.* TO 'brgyhoops'@'localhost';
  FLUSH PRIVILEGES;"
```

MariaDB listens only on the VM itself. Do not open port 3306 in Azure.

**To bring over existing data,** dump the local database on your PC:

```powershell
C:\xampp\mysql\bin\mysqldump.exe -u root --single-transaction --routines --triggers --databases lmssite --result-file=lmssite.sql
scp -i brgyhoops.pem lmssite.sql azureuser@brgyhoops.eastasia.cloudapp.azure.com:~
```

Then import it on the VM:

```bash
sudo mysql lmssite < ~/lmssite.sql
```

Skip the import to start with an empty database.

### 4. Install the application

```bash
sudo mkdir -p /var/www && sudo chown azureuser:www-data /var/www
cd /var/www
git clone https://github.com/RalphJerardBalbuena/brgyhoops.git brgyhoops
cd brgyhoops
composer install --no-dev --optimize-autoloader
cp .env.example .env
php artisan key:generate
nano .env
```

Production `.env` values (`.env.example` uses SQLite, so change every line below):

```
APP_NAME=BrgyHoops
APP_ENV=production
APP_DEBUG=false
APP_URL=https://brgyhoops.eastasia.cloudapp.azure.com

DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=lmssite
DB_USERNAME=brgyhoops
DB_PASSWORD=CHOOSE-A-LONG-PASSWORD

SESSION_DRIVER=database
SESSION_SECURE_COOKIE=true
CACHE_STORE=database
FILESYSTEM_DISK=local

MAIL_MAILER=smtp
MAIL_HOST=smtp.gmail.com
MAIL_PORT=587
MAIL_SCHEME=smtp
MAIL_USERNAME=your-address@gmail.com
MAIL_PASSWORD=YOUR-16-LETTER-APP-PASSWORD
MAIL_FROM_ADDRESS=your-address@gmail.com
MAIL_FROM_NAME="BrgyHoops"
RESEND_API_KEY=

GOOGLE_MAPS_EMBED_API_KEY=
```

Email is sent through **Gmail SMTP** on port 587 with TLS (Azure blocks outbound
port 25, but 587 works):

1. On the Gmail account, turn on 2-Step Verification, then create an
   **App Password** (Google Account → Security → App passwords). Your normal
   Gmail password will not work.
2. Put the 16 letters (no spaces) in `MAIL_PASSWORD`. Never commit it.
3. Use the same Gmail address for `MAIL_USERNAME` and `MAIL_FROM_ADDRESS`.
   `MAIL_SCHEME=smtp` is correct for port 587: TLS is negotiated automatically
   (STARTTLS). Do not use `tls`, and use `smtps` only with port 465.

Gmail limits a personal account to a few hundred emails a day.

**Planned upgrade: Resend.** Once you own a domain:

1. In [Resend](https://resend.com), add and verify the domain (add the DNS records it
   shows; `cloudapp.azure.com` cannot be verified) and create an API key.
2. In `.env`, set `MAIL_MAILER=resend`, `RESEND_API_KEY=<the key>` and
   `MAIL_FROM_ADDRESS=no-reply@<your-domain>` (the `MAIL_HOST`..`MAIL_PASSWORD`
   lines are then ignored).
3. Run `php artisan optimize:clear && php artisan optimize`, reload PHP-FPM, and
   check with `php artisan mail:test`.

`APP_URL` must be the exact public `https://` address: in production every link,
including password-reset links in emails, is built from it.

Finish the install:

```bash
php artisan migrate --force
php artisan storage:link
sudo chown -R azureuser:www-data storage bootstrap/cache
sudo chmod -R 775 storage bootstrap/cache
php artisan optimize
```

Check that email works (prints the full error if it does not, never a password or key):

```bash
php artisan mail:test you@your-domain.org
```

**If you imported data,** also copy any payment proofs from your PC:

```powershell
scp -i brgyhoops.pem -r storage\app\private\payment-proofs azureuser@brgyhoops.eastasia.cloudapp.azure.com:/var/www/brgyhoops/storage/app/private/
```

Then fix their ownership on the VM:

```bash
sudo chown -R azureuser:www-data /var/www/brgyhoops/storage/app/private
```

### 5. Create an administrator (if needed)

Registration only creates team managers and players. If you started with an
empty database, create the first admin:

```bash
php artisan tinker --execute="App\Models\User::create(['name' => 'Administrator', 'email' => 'admin@example.com', 'password' => 'CHANGE-THIS-PASSWORD', 'role' => 'admin']);"
```

Log in and change the password afterwards.

### 6. Configure nginx and HTTPS

Create `/etc/nginx/sites-available/brgyhoops`:

```nginx
server {
    listen 80;
    server_name brgyhoops.eastasia.cloudapp.azure.com;
    root /var/www/brgyhoops/public;
    index index.php;

    # Payment proofs can be up to 5 MB (nginx's default is 1 MB).
    client_max_body_size 12M;

    add_header X-Frame-Options "SAMEORIGIN";
    add_header X-Content-Type-Options "nosniff";

    location / {
        try_files $uri $uri/ /index.php?$query_string;
    }

    location ~ \.php$ {
        include snippets/fastcgi-php.conf;
        fastcgi_pass unix:/run/php/php8.2-fpm.sock;
        fastcgi_param SCRIPT_FILENAME $realpath_root$fastcgi_script_name;
    }

    location ~ /\.(?!well-known) {
        deny all;
    }
}
```

Enable it and add a free HTTPS certificate:

```bash
sudo ln -s /etc/nginx/sites-available/brgyhoops /etc/nginx/sites-enabled/
sudo rm /etc/nginx/sites-enabled/default
sudo nginx -t && sudo systemctl reload nginx
sudo certbot --nginx -d brgyhoops.eastasia.cloudapp.azure.com
```

The site is now live at `https://brgyhoops.eastasia.cloudapp.azure.com`.

No queue worker or cron job is needed: notifications are sent during the request,
and the app has no scheduled tasks.

---

## Updating the server

Back up first (see [Backups](#backups)), then:

```bash
cd /var/www/brgyhoops
php artisan down
git pull
composer install --no-dev --optimize-autoloader
php artisan migrate --force
php artisan optimize:clear && php artisan optimize
sudo systemctl reload php8.2-fpm
php artisan up
```

The PHP-FPM reload makes OPcache pick up the new code.

Configuration is cached: after any `.env` change, run
`php artisan optimize:clear && php artisan optimize` again.

## Backups

Nightly database and payment-proof backups, kept in `~/backups`:

```bash
mkdir -p ~/backups
crontab -e
```

Add this line:

```
0 2 * * * mysqldump -u brgyhoops -p'CHOOSE-A-LONG-PASSWORD' --single-transaction lmssite | gzip > ~/backups/lmssite-$(date +\%F).sql.gz && tar czf ~/backups/proofs-$(date +\%F).tgz -C /var/www/brgyhoops/storage/app private
```

Download the backups regularly with `scp`. You can also take a disk snapshot in the
Azure Portal before major changes.

**To restore:**

```bash
gunzip < ~/backups/lmssite-YYYY-MM-DD.sql.gz | sudo mysql lmssite
tar xzf ~/backups/proofs-YYYY-MM-DD.tgz -C /var/www/brgyhoops/storage/app
```

---

## Post-deployment checklist

Check each item on the live site, including on a phone:

- [ ] Homepage shows "Alangalang Leyte Basketball Tournaments" and loads over HTTPS.
- [ ] Register a player (birthdate required) and a team manager; log in as each.
- [ ] Six wrong passwords in a row shows "Too many login attempts".
- [ ] The admin creates a tournament. Leaving a required dropdown empty scrolls to
      it and highlights it.
- [ ] The manager creates a team, applies, and uploads a proof of payment close to
      5 MB. A "413" error means the nginx or PHP upload limit was not raised.
- [ ] The admin sees the proof preview on Manager Applications, enlarges it, and
      verifies the payment.
- [ ] The admin rejects an application, and the manager can **Apply again**.
- [ ] Players join a team. The admin rejects one player and sets a replacement
      deadline, shown in Philippine time.
- [ ] Generate a bracket (watch the reveal animation), refresh (no reshuffle),
      schedule a fixture's game, enter a score, and confirm the winner advances.
- [ ] Standings and results appear on the public tournament page.
- [ ] A published announcement appears publicly; a draft does not.
- [ ] `php artisan mail:test you@your-domain.org` succeeds and the email arrives.
- [ ] An email notification arrives (for example after an application decision).
- [ ] **Forgot password?** emails a reset link that starts with the public `https://`
      address (not `localhost`); the link resets the password and you can log in.
- [ ] Forgot password with an unregistered email shows the same message and sends nothing.
- [ ] Opening a `/payments/{id}/proof` link while logged out redirects to login.

## Troubleshooting

| Problem | Fix |
|---|---|
| "Server Error" page | Read `storage/logs/laravel.log`. Never enable `APP_DEBUG` in production. |
| 500 error right after deploying | `storage/` or `bootstrap/cache` is not writable: rerun the `chown`/`chmod` commands. |
| "413 Request Entity Too Large" on upload | Raise `client_max_body_size` in nginx and the PHP upload limits (steps 2 and 6). |
| `.env` changes have no effect | Run `php artisan optimize:clear && php artisan optimize`. |
| Site is very slow or MariaDB stops | Swap is missing: check with `free -h` (step 2). |
| No emails arrive | Run `php artisan mail:test you@your-domain.org` and read the error. Gmail: "535 Username and Password not accepted" means `MAIL_PASSWORD` is not a valid App Password (2-Step Verification must be on); a timeout means outbound port 587 is blocked. Resend: check `RESEND_API_KEY` and that `MAIL_FROM_ADDRESS` is on a verified domain. Failures are also logged in `storage/logs/laravel.log`. |
| Reset links point to the wrong address | Set `APP_URL` to the exact public `https://` address, then run `php artisan optimize:clear && php artisan optimize`. |
| Maps show only a link | Set `GOOGLE_MAPS_EMBED_API_KEY`, then run `php artisan optimize`. |
