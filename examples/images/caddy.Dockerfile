FROM caddy AS base
ARG SERVICE
COPY services/$SERVICE /app/services/$SERVICE
COPY index.php /app/index.php
COPY images/Caddyfile /etc/caddy/Caddyfile
