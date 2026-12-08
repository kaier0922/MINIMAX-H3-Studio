# Deployment notes

1. Use PHP-FPM with MySQL and point the web server document root at `public/`.
2. Keep `.env`, `config/production.php`, sessions, uploads, generated outputs, and logs outside the public document root and out of Git.
3. Import `database/schema.sql` into a new empty database. It contains structure only, not production records.
4. Create an administrator with `php bin/create-admin.php`; there is no default login.
5. Configure the ComfyUI URL, local input/output directories, and optional integration paths in the private deployment environment.
6. If using `public/v2queue.php`, configure the separate H3 scheduler directory and its Python interpreter. The scheduler itself is not bundled here.
7. Run under HTTPS when the site is reachable beyond a trusted local network. Keep ComfyUI and other local service ports private.

Set restrictive ownership on runtime storage so only the PHP service account can read and write it. Back up the database and media separately; never add production backups to this repository.
