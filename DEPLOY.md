# Deploying Dink City

Dink City is a demo WordPress + Elementor site for a made-up pickleball venue, at
https://dinkcity.warrenlegacy.app, on a small VPS shared with other apps.

What runs where:

- **WordPress** (Apache + PHP 8.3) in one container, `dinkcity-wordpress`, listening on `127.0.0.1:8095` only.
- **The database** is a separate database and user inside Warren Legacy's MySQL (`warren-legacy-mysql-prod`),
  so the 2 GB server doesn't run a second MySQL.
- **nginx** on the server serves it at `dinkcity.warrenlegacy.app`, with HTTPS from certbot.
- WordPress files, themes, plugins and uploads live in the Docker volume `dinkcity_wp_data`; posts, pages and
  settings live in the `dinkcity` database. This folder only holds the setup.

Run every command below on the server as root, unless it says "on your Mac".

## 1. DNS

The A record `dinkcity` → your server's IP (Namecheap). Check:

```bash
dig +short dinkcity.warrenlegacy.app
```

It must print your server's IP before step 7 (certbot).

## 2. Find Warren Legacy's MySQL network, and check the port is free

```bash
docker inspect warren-legacy-mysql-prod --format '{{range $name, $net := .NetworkSettings.Networks}}{{$name}}{{"\n"}}{{end}}'
```

That prints the network name (something like `warren-legacy_default`); it goes in `.env` as `DB_NETWORK`.

```bash
ss -ltn | grep ':8095 ' || echo "8095 is free"
```

If 8095 is taken, pick another port and use it in `.env` (`WP_PORT`) and in `nginx.conf`.

## 3. Create the database and its user

Make a strong password for the new database user and keep it for `.env`:

```bash
openssl rand -hex 20
```

Open MySQL as root (it asks for Warren Legacy's MySQL root password, from Warren Legacy's own env file):

```bash
docker exec -it warren-legacy-mysql-prod mysql -uroot -p
```

Then, at the `mysql>` prompt, paste this with your password in place of `PASTE_PASSWORD_HERE`:

```sql
CREATE DATABASE dinkcity CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER 'dinkcity'@'%' IDENTIFIED BY 'PASTE_PASSWORD_HERE';
GRANT ALL PRIVILEGES ON dinkcity.* TO 'dinkcity'@'%';
FLUSH PRIVILEGES;
EXIT;
```

The `dinkcity` user can only touch the `dinkcity` database, never Warren Legacy's.

## 4. Copy this folder to the server

On your Mac:

```bash
scp -r ~/Documents/dink-city root@YOUR_SERVER_IP:/var/www/
```

## 5. Fill in `.env`

```bash
cd /var/www/dink-city && cp .env.example .env && nano .env
```

Set `DB_NETWORK` (step 2) and `DB_PASSWORD` (step 3). The others can stay as they are.

## 6. Start WordPress

```bash
cd /var/www/dink-city && docker-compose -p dinkcity --env-file .env up -d
```

Check it's running and can reach the database:

```bash
docker logs --tail 20 dinkcity-wordpress
```

```bash
curl -sI http://127.0.0.1:8095 | head -1
```

A `302` or `200` means WordPress is up. "Error establishing a database connection" means `.env` doesn't match
step 3 (or `DB_NETWORK` is wrong).

## 7. nginx and HTTPS

```bash
cp /var/www/dink-city/nginx.conf /etc/nginx/sites-available/dinkcity
```

```bash
ln -s /etc/nginx/sites-available/dinkcity /etc/nginx/sites-enabled/dinkcity
```

```bash
nginx -t && systemctl reload nginx
```

```bash
certbot --nginx -d dinkcity.warrenlegacy.app
```

Certbot adds the HTTPS part to the nginx site and renews the certificate by itself.

## 8. Install WordPress

Open https://dinkcity.warrenlegacy.app and follow the installer:

- **Site title:** Dink City
- **Username:** not `admin` (bots try that first)
- **Password:** a strong one, kept in your password manager
- **Email:** your own

Then in the dashboard:

1. **Settings → General:** both addresses `https://dinkcity.warrenlegacy.app`, time zone of the venue's city.
2. **Settings → Permalinks:** "Post name".
3. **Plugins → Add New:** Elementor. Then zip `plugins/dinkcity-booking` and upload it (**Upload Plugin**).
4. **Court bookings → Settings:** the venue email, the n8n webhook URL, and the My account page. Copy the n8n key
   shown there into n8n (see `n8n/README.md`).
5. **Settings → Reading:** tick "Discourage search engines" while the site is being built, and untick it at launch.

## Memory check

After it's running:

```bash
free -h && docker stats --no-stream --format "table {{.Name}}\t{{.MemUsage}}"
```

WordPress should sit around 100–250 MB (it's capped at 450 MB).

## Looking at the data

The database is `dinkcity`, and every table starts with `dc_`. The plugin's own tables are
`dc_dcb_bookings` and `dc_dcb_reviews`; the rest are WordPress's (`dc_users`, `dc_posts`,
`dc_options` and so on). Player names and emails are in there, so keep what you see to yourself.

### In the terminal (quickest)

On the server, in `/var/www/dink-city`, show the password from `.env`, then open MySQL with it:

```bash
grep DB_PASSWORD .env
```

```bash
docker exec -it warren-legacy-mysql-prod mysql -h 127.0.0.1 -u dinkcity -p dinkcity
```

Some queries to start with (type `exit` to leave):

```sql
SHOW TABLES;
SELECT id, court, start_at, name, email, price, status FROM dc_dcb_bookings ORDER BY start_at DESC LIMIT 20;
SELECT id, booking_id, rating, name, status, LEFT(text, 60) AS review FROM dc_dcb_reviews;
SELECT ID, user_login, user_email, user_registered FROM dc_users;
SELECT ID, post_title, post_status FROM dc_posts WHERE post_type = 'page';
```

### In an app such as TablePlus or DBeaver

MySQL isn't open to the internet, so the app goes through SSH. First find MySQL's address inside Docker (on the
server):

```bash
docker inspect -f '{{range .NetworkSettings.Networks}}{{.IPAddress}} {{end}}' warren-legacy-mysql-prod
```

Then make a new MySQL connection with **Over SSH** turned on:

- **SSH:** your server's IP, user `root`, your SSH key or password.
- **MySQL host:** the address printed above (for example `172.18.0.2`), port `3306`.
- **User:** `dinkcity`, the password from `.env`, database `dinkcity`.

The address can change when the MySQL container is recreated; run the `docker inspect` line again if the app can't
connect. Be careful with edits there: they change the live site at once. Take a backup first (below).

## Backups

The database:

```bash
docker exec warren-legacy-mysql-prod sh -c 'mysqldump -uroot -p"$MYSQL_ROOT_PASSWORD" dinkcity' > /root/dinkcity-$(date +%F).sql
```

(If Warren Legacy's MySQL sets its root password differently, use `-p` and type it.)

The files (themes, plugins, uploads):

```bash
docker run --rm -v dinkcity_wp_data:/data -v /root:/backup alpine tar czf /backup/dinkcity-files-$(date +%F).tgz -C /data .
```

## Updating WordPress

Update WordPress, plugins and themes from the dashboard. To move to a newer PHP or Apache image:

```bash
cd /var/www/dink-city && docker-compose -p dinkcity --env-file .env pull && docker-compose -p dinkcity --env-file .env up -d
```
