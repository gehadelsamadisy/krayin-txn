# Krayin CRM with the TXN edits.
#
# Official Krayin image (version pinned in ../KRAYIN_VERSION, passed in by
# scripts/deploy.sh) + the TXN files in overlay/ copied on top.
# Build from the repo root:
#   docker build --build-arg KRAYIN_BASE="$(cat KRAYIN_VERSION)" -f docker/Dockerfile .

ARG KRAYIN_BASE=webkul/krayin:2.2.0@sha256:5a5e6e86bdede8ecd72db7805c4a471c9111513efae95de3e8c80a7bb0e517b9
FROM ${KRAYIN_BASE}

# The stock image can run MySQL inside the container; here MySQL is its own
# container (krayin-mysql), so the internal one never starts.
ENV MYSQL_AUTOSTART=false \
    TZ=UTC

COPY --chown=www-data:www-data overlay/ /var/www/laravel-crm/
COPY --chown=www-data:www-data storage-seed/ /opt/txn/storage-seed/
COPY docker/entrypoint.sh /usr/local/bin/txn-entrypoint.sh

# - .env is mounted at runtime (never baked in; the stock one has a shared APP_KEY)
# - leftovers that must not ship: backup copies and a saved page in public/
# - no cached config/routes from the stock build
RUN chmod 0755 /usr/local/bin/txn-entrypoint.sh \
 && cd /var/www/laravel-crm \
 && rm -f .env public/zz-ask.html bootstrap/cache/config.php bootstrap/cache/routes-v7.php \
 && find app config packages routes resources public -type f -name '*.bak*' -delete

# Files on a lead (any type, Support\Portal\LeadFiles): PHP's stock limits are
# 2 MB a file / 8 MB a form, too small for phone photos and PDFs. The app caps
# each file with its own setting (Settings > TXN Settings > Automation).
# nginx gets a body limit only if the stock config doesn't set one already
# (a second client_max_body_size at the same level would stop nginx).
RUN for d in /usr/local/etc/php/conf.d /etc/php/*/fpm/conf.d /etc/php/*/cli/conf.d /etc/php/*/apache2/conf.d; do \
      if [ -d "$d" ]; then printf 'upload_max_filesize = 100M\npost_max_size = 512M\nmax_file_uploads = 50\n' > "$d/zz-txn-uploads.ini"; fi; \
    done \
 && if [ -d /etc/nginx/conf.d ] && ! grep -rqs client_max_body_size /etc/nginx; then \
      echo 'client_max_body_size 512m;' > /etc/nginx/conf.d/zz-txn-uploads.conf; \
    fi \
 && (php -r 'echo "PHP uploads: ", ini_get("upload_max_filesize"), " a file, ", ini_get("post_max_size"), " a form\n";' || true) \
 && (grep -rhs client_max_body_size /etc/nginx || echo 'nginx: no client_max_body_size (1m default)')

# nginx in the stock image answers /health with "OK".
# start-period covers the entrypoint's wait for MySQL (up to 90 s).
HEALTHCHECK --interval=15s --timeout=5s --start-period=180s --retries=3 \
  CMD curl -fsS http://127.0.0.1/health >/dev/null || exit 1

ENTRYPOINT ["/usr/local/bin/txn-entrypoint.sh"]
CMD ["/usr/bin/supervisord", "-n", "-c", "/etc/supervisor/supervisord.conf"]
