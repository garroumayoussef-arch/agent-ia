#!/usr/bin/env bash
set -euo pipefail

# The source, installation, Composer and build products stay in this runner's temp.
[[ ${RUNNER_OS:-} == Linux && ${GITHUB_ACTIONS:-} == true && ${RUNNER_ENVIRONMENT:-} == github-hosted ]]
[[ -n ${RUNNER_TEMP:-} && -n ${GITHUB_PATH:-} && -n ${GITHUB_ENV:-} ]]
[[ ${CHECKPOINT_COMPOSER_VERSION:-} == 2.10.2 ]]
work="${RUNNER_TEMP}/checkpoint-php-8.5.8"
[[ ! -e "$work" ]]
mkdir -p "$work"
curl --fail --location --silent --show-error --retry 3 https://www.php.net/distributions/php-8.5.8.tar.xz --output "$work/php.tar.xz"
printf '%s  %s\n' '58910198d19e873048fe87cdfe16bc790025417ede3d1651bfa1c4b533d573f2' "$work/php.tar.xz" | sha256sum --check --status

sudo -n apt-get update
sudo -n env DEBIAN_FRONTEND=noninteractive apt-get install -y --no-install-recommends \
  build-essential pkg-config libxml2-dev libsqlite3-dev libpq-dev libonig-dev \
  libicu-dev libcurl4-openssl-dev libzip-dev libssl-dev zlib1g-dev libsodium-dev
tar -xJf "$work/php.tar.xz" -C "$work"
cd "$work/php-8.5.8"
./configure --prefix="$work/install" --disable-cgi --enable-cli --enable-mbstring \
  --enable-intl --enable-bcmath --enable-pcntl --with-curl --with-openssl \
  --with-pdo-pgsql --with-pgsql --with-zip --with-zlib --with-sodium
make -j2
make install
php="$work/install/bin/php"
"$php" -r 'if (PHP_VERSION !== "8.5.8") { exit(1); } foreach (["pdo_sqlite","sqlite3","pdo_pgsql","mbstring","intl","dom","xml","curl","zip"] as $e) { if (!extension_loaded($e)) { fwrite(STDERR, "Missing extension: $e\n"); exit(1); } }'

curl --fail --location --silent --show-error --retry 3 --compressed https://getcomposer.org/download/2.10.2/composer.phar --output "$work/install/bin/composer"
printf '%s  %s\n' '5ee7125f8a30a34d246cefdc0bc85b8a783b28f2aec968994118512350d28027' "$work/install/bin/composer" | sha256sum --check --status
chmod 0755 "$work/install/bin/composer"
composer_version=$("$php" "$work/install/bin/composer" --version --no-ansi)
[[ "$composer_version" =~ ^Composer\ version\ 2\.10\.2([[:space:]]|$) ]]
printf '%s\n' "$work/install/bin" >> "$GITHUB_PATH"
printf 'CHECKPOINT_CI_PHP=%s\n' "$php" >> "$GITHUB_ENV"
echo 'Verified PHP 8.5.8, required extensions and Composer 2.10.2.'
