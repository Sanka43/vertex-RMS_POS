# Build context is the repository root (see .dockerignore).
FROM node:24.24.0-trixie-slim@sha256:fc3d17e5f2086c620cceb5410af6a7b1e44e6e3079865fbd991101784c896fe6 AS build
WORKDIR /app
COPY frontend/package.json frontend/package-lock.json ./
RUN npm ci --no-audit --no-fund
COPY frontend/ ./
# Fixed at build time. VITE_REVERB_HOST stays unset on purpose: the app then uses the address in the browser.
ARG VITE_REVERB_APP_KEY
ENV VITE_REVERB_APP_KEY=$VITE_REVERB_APP_KEY VITE_REVERB_PORT=443 VITE_REVERB_SCHEME=https
RUN test -n "$VITE_REVERB_APP_KEY" && npm run build

FROM nginxinc/nginx-unprivileged:1.30.6-alpine@sha256:f5116ed4606f3eb015dd4a8e28cb9b351476dc0ad4bc6e9f93b19cec130cdf03
# Only PUBLIC_HOST is replaced in the template; Nginx variables stay as they are.
ENV NGINX_ENVSUBST_FILTER=PUBLIC_HOST
COPY deploy/web/nginx.conf.template /etc/nginx/templates/default.conf.template
COPY --chmod=0755 deploy/web/platform-allow.sh /docker-entrypoint.d/15-platform-allow.sh
COPY --from=build /app/dist /usr/share/nginx/rms
