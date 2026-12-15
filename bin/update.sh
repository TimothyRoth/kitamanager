#!/usr/bin/env bash
# Puts freshly pulled code into service: run it right after "git pull".
# Usage, as root from anywhere:  bin/update.sh [php-binary]
set -euo pipefail
cd "$(dirname "$0")/.."

APP_USER=www-data
PHP=${1:-php}

if [[ $EUID -ne 0 ]]; then
    echo "Run as root: sudo bin/update.sh" >&2
    exit 1
fi

as_app_user() {
    sudo -H -u "$APP_USER" -- "$@"
}

backup_databases() {
    local target database
    target="var/backup/$(date +%Y%m%d-%H%M%S)"

    for database in var/data_*.db; do
        [[ -e $database ]] || continue
        mkdir -p "$target"
        cp "$database" "$target/"
        echo "Backed up $database to $target/"
    done
}

# Prints "set" or "missing". Fails when the configuration cannot be read, so
# that an unreadable file is never taken for a missing secret.
app_secret_state() {
    as_app_user "$PHP" -r '
        require "vendor/autoload.php";
        (new Symfony\Component\Dotenv\Dotenv())->bootEnv(".env");
        echo "" === ($_SERVER["APP_SECRET"] ?? "") ? "missing" : "set";
    '
}

# The login needs a secret and the repository ships none. A machine without
# one gets its own, once, in .env.local (which git ignores).
ensure_app_secret() {
    local state
    state=$(app_secret_state)

    if [[ $state != missing ]]; then
        return
    fi

    printf 'APP_SECRET=%s\n' "$("$PHP" -r 'echo bin2hex(random_bytes(32));')" >> .env.local
    chown "$APP_USER:$APP_USER" .env.local
    chmod 640 .env.local
    echo "Created an APP_SECRET in .env.local."
}

# Uploaded PDF and Word files are turned into pictures by LibreOffice and
# poppler. A machine without them gets the packages, with the fonts that
# stand in for the Word standard fonts, once. The app works without them
# (it then accepts pictures only), so a failed installation does not stop
# the update.
install_document_converters() {
    DEBIAN_FRONTEND=noninteractive apt-get update \
        && DEBIAN_FRONTEND=noninteractive apt-get install --yes --no-install-recommends \
            libreoffice-writer-nogui poppler-utils \
            fonts-crosextra-carlito fonts-crosextra-caladea
}

ensure_document_converters() {
    if command -v soffice >/dev/null && command -v pdftoppm >/dev/null; then
        return
    fi

    if install_document_converters; then
        echo "Installed the document converters."
    else
        echo "WARNING: The document converters could not be installed. PDF and Word uploads stay switched off." >&2
    fi
}

# Articles saved before their images got renditions show the stored files
# on the TV until they have them, so a failure here only warns.
make_article_renditions() {
    if ! as_app_user "$PHP" bin/console app:make-article-renditions --no-interaction; then
        echo "WARNING: Some articles keep showing their stored images on the TVs (see above)." >&2
    fi
}

backup_databases
chown -R "$APP_USER:$APP_USER" .
ensure_document_converters

as_app_user "$PHP" "$(command -v composer)" install --no-interaction
ensure_app_secret
as_app_user "$PHP" bin/console doctrine:migrations:migrate --no-interaction
as_app_user "$PHP" bin/console cache:clear
make_article_renditions
as_app_user "$PHP" bin/health-check.php

echo "Update finished."
