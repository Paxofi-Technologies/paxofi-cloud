# PaxofiCloud Nginx image for staging/production (deploy threat model P-9).
# Serves the customer-portal web build as static files and routes the API to
# the PHP front controller. TLS terminates at Cloudflare and traffic arrives
# through the outbound-only Cloudflare Tunnel.

# Stage 1: build the web app. Nothing from this stage ships except dist/.
FROM node:22-alpine@sha256:83d923b3c7447fd998cbada9d918d67f64efc7375a104f4ce681f0e8cd496400 AS web
WORKDIR /web
COPY frontend/package.json frontend/package-lock.json ./
RUN npm ci --no-audit --no-fund --ignore-scripts
COPY frontend/ ./
RUN npm run build

# Stage 2: runtime.
FROM nginx:1.30-alpine@sha256:83cc137be6094da4a311e2882a048eb15d463ff06250f4c05dd611d27468bdce

RUN rm -f /etc/nginx/conf.d/*.conf
COPY docker/production/nginx.conf /etc/nginx/conf.d/paxoficloud.conf
COPY docker/production/web-security-headers.conf /etc/nginx/snippets/web-security-headers.conf
COPY docker/production/admin-security-headers.conf /etc/nginx/snippets/admin-security-headers.conf
COPY --chmod=755 docker/production/trusted-proxy.sh /docker-entrypoint.d/10-trusted-proxy.sh
COPY public/ /app/public/
COPY --from=web /web/dist/ /app/web/

ARG APP_REVISION=unknown
LABEL org.opencontainers.image.title="paxoficloud-nginx" \
      org.opencontainers.image.revision="${APP_REVISION}" \
      org.opencontainers.image.source="https://github.com/Paxofi-Technologies/paxofi-cloud"

EXPOSE 8080
