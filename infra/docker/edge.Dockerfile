# EventOS edge – Caddy with the built Organizer Portal and Platform Admin (docs/OPERATIONS.md §1).
# Build from the repository root:  docker build -f infra/docker/edge.Dockerfile -t eventos-edge .

FROM node:25-alpine AS spa
WORKDIR /src
RUN corepack enable
COPY package.json pnpm-lock.yaml pnpm-workspace.yaml tsconfig.base.json ./
COPY packages/ packages/
COPY apps/organizer-portal/ apps/organizer-portal/
COPY apps/platform-admin/ apps/platform-admin/
COPY e2e/package.json e2e/package.json
RUN pnpm install --frozen-lockfile --filter @eventos/organizer-portal... --filter @eventos/platform-admin... \
 && pnpm --filter @eventos/organizer-portal build \
 && pnpm --filter @eventos/platform-admin build

FROM caddy:2.11-alpine
COPY infra/caddy/Caddyfile /etc/caddy/Caddyfile
COPY --from=spa /src/apps/organizer-portal/dist /srv/organizer-portal
COPY --from=spa /src/apps/platform-admin/dist /srv/platform-admin
